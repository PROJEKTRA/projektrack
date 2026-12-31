<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

declare(strict_types=1);

use App\Models\StoredFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Modules\EinvoiceInbound\Contracts\Imap;
use Modules\EinvoiceInbound\Contracts\ImapServer;
use Modules\ServiceDesk\Domain\BlockedSender;
use Modules\ServiceDesk\Domain\CustomerWords;
use Modules\ServiceDesk\Domain\InboundMail;
use Modules\ServiceDesk\Domain\IncomingMails;
use Modules\ServiceDesk\Domain\Limits;
use Modules\ServiceDesk\Domain\MailIntake;
use Modules\ServiceDesk\Domain\MailThread;
use Modules\ServiceDesk\Domain\MailWords;
use Modules\ServiceDesk\Domain\PortalAccounts;
use Modules\ServiceDesk\Domain\Requests;
use Modules\ServiceDesk\Domain\ServiceMail;
use Modules\ServiceDesk\Domain\ServiceMailbox;
use Modules\ServiceDesk\Domain\ServiceRequest;

/* The repairs of the security review of mails and queues: one test for each finding. */

require_once __DIR__.'/desk.php';
require_once __DIR__.'/mailbox.php';

beforeEach(function () {
    $this->travelTo('2027-02-15 09:00:00');
    Storage::fake('local');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    $this->demo = deskCustomer('Demo d.o.o.');
    [$this->project, $package] = deskProject($this->demo, 'Support Demo', $this->amra);
    deskPlace($this->demo, $this->project->id, $package->id);
    $this->contact = deskContact($this->demo, 'Lena');
    $this->box = mbBox();
});

/** A mail server that listens: it gives the part somebody asks for, of mails that may say another size than they have. */
final class MbListener
{
    /** @var array<int, array{raw: string, size: int}> */
    public static array $mails = [];

    /** @var resource|null */
    public $context;

    private string $out = "* OK ready\r\n";

    private int $at = 0;

    private string $login = '';

    private int $literals = 0;

    public function stream_open(): bool
    {
        return true;
    }

    public function stream_set_option(): bool
    {
        return true;
    }

    public function stream_write(string $line): int
    {
        if (preg_match('/^(A\d+) LOGIN/', $line, $m) === 1 || $this->literals > 0) {
            $this->login = $m[1] ?? $this->login;
            $this->literals = ($this->literals + 1) % 3;
            $this->out .= $this->literals === 0 ? "{$this->login} OK\r\n" : "+ go\r\n";

            return strlen($line);
        }
        [$tag, $asked] = explode(' ', trim($line), 2);
        if (str_starts_with($asked, 'EXAMINE')) {
            $this->out .= "* OK [UIDVALIDITY 7] ok\r\n* OK [UIDNEXT 99] next\r\n";
        } elseif (str_starts_with($asked, 'UID SEARCH')) {
            $this->out .= '* SEARCH '.implode(' ', array_keys(self::$mails))."\r\n";
        } elseif (preg_match('/^UID FETCH (\d+) \((.+)\)$/', $asked, $m) === 1) {
            ['raw' => $raw, 'size' => $size] = self::$mails[(int) $m[1]];
            if ($m[2] === 'INTERNALDATE') {
                $this->out .= '* 1 FETCH (INTERNALDATE "'.now()->format('d-M-Y H:i:s O')."\")\r\n";
            } elseif ($m[2] === 'RFC822.SIZE') {
                $this->out .= "* 1 FETCH (RFC822.SIZE {$size})\r\n";
            } else {
                $part = str_contains($m[2], 'HEADER') ? substr($raw, 0, (int) strpos($raw, "\r\n\r\n") + 4) : $raw;
                $part = preg_match('/<(\d+)\.(\d+)>/', $m[2], $range) === 1 ? substr($part, (int) $range[1], (int) $range[2]) : $part;
                $this->out .= '* 1 FETCH (BODY[]'.($range === [] ? '' : "<{$range[1]}>").' {'.strlen($part)."}\r\n{$part})\r\n";
            }
        }
        $this->out .= "{$tag} OK\r\n";

        return strlen($line);
    }

    public function stream_read(int $count): string
    {
        $part = substr($this->out, $this->at, $count);
        $this->at += strlen($part);

        return $part;
    }

    public function stream_eof(): bool
    {
        return false;
    }
}

/** @param array<int, array{raw: string, size: int}> $mails */
function msListen(array $mails): void
{
    MbListener::$mails = $mails;
    in_array('mblisten', stream_get_wrappers(), true) || stream_wrapper_register('mblisten', MbListener::class);
    app()->instance(ImapServer::class, new class extends ImapServer
    {
        public function open(string $host): Imap
        {
            return new Imap(fopen('mblisten://x', 'r+') ?: throw new RuntimeException('no stream'));
        }
    });
    app()->forgetScopedInstances();
    app(MailIntake::class)->check();
}

/** These mails arrive now. */
function msArrive(string ...$mails): void
{
    $next = (int) ServiceMailbox::query()->max('last_uid') + 1;
    msListen(array_combine(range($next, $next + count($mails) - 1), array_map(fn (string $raw): array => ['raw' => $raw, 'size' => strlen($raw)], $mails)));
}

it('passes over mails that are too large in any way, and reads those behind them (H1)', function () {
    $mail = fn (string $raw, int $size = 0): array => ['raw' => $raw, 'size' => $size ?: strlen($raw)];
    msListen([
        5 => $mail(str_repeat('X-A: '.str_repeat('a', 990)."\r\n", 335).mbMail('Large'), 99_000_000),
        // The server says it is small, and sends more than anybody reads.
        6 => $mail(mbMail(str_repeat('b', 15 * 1024 * 1024 + 100_000)), 1_000),
        7 => $mail(mbMail('Behind them')),
    ]);

    expect(InboundMail::query()->orderBy('uid')->get()->map(fn (InboundMail $m): array => [$m->uid, $m->status, $m->reason])->all())
        ->toBe([[5, 'waiting', 'too_large'], [6, 'waiting', 'too_large'], [7, 'request', 'interrupted']])
        ->and($this->box->refresh()->only(['last_uid', 'error']))->toBe(['last_uid' => 7, 'error' => null]);
});

it('asks for at most 100 keys that a notice of a mail server names (M1)', function () {
    $keys = implode("\n", array_map(fn (int $n): string => 'rk-'.hash('sha256', (string) $n).'@example.com', range(1, 5_000)));
    DB::enableQueryLog();
    expect(MailThread::find([$keys]))->toBe([true, null])->and(count(DB::getQueryLog()))->toBeLessThanOrEqual(100);
});

it('holds back pictures that would take the time and memory of all others, and says why (M1)', function () {
    $picture = function (int $width, int $height): string {
        $image = imagecreate($width, $height) ?: throw new RuntimeException('no image');
        imagecolorallocate($image, 10, 20, 30);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    };
    msArrive(mbFiles(['small.png' => mbPng(), 'huge.png' => $picture(6_000, 5_000), 'a.png' => $picture(3_000, 1_000)]));

    expect(ServiceRequest::query()->count())->toBe(1);
    $message = ServiceRequest::query()->sole()->messages()->sole();
    expect($message->files()->pluck('original_name')->all())->toBe(['small.png', 'a.png'])->and($message->held_back)->toEqual([['name' => 'huge.png', 'why' => 'pixels']]);
});

/** @return list<string> every place of the database that holds these words */
function msStanding(string $pattern): array
{
    $found = [];
    foreach (Schema::getTables() as $table) {
        foreach (DB::table($table['name'])->get() as $row) {
            foreach ((array) $row as $column => $value) {
                is_string($value) && preg_match($pattern, $value) === 1 && $found[] = "{$table['name']}.{$column}";
            }
        }
    }

    return array_values(array_unique($found));
}

it('makes nobody else the author of what a stranger wrote, and erases it by the address of the stranger (M3)', function () {
    $lena = deskPerson($this->contact);
    foreach (['Q4711x', 'Q4712x'] as $n) {
        msArrive(mbMail("My number is {$n}", ['Subject' => "Printer {$n}"], 'Nina Nova <nina@example.com>'));
        $mail = InboundMail::query()->where('status', 'waiting')->sole();
        $this->actingAs($this->amra)->post("/service-desk/mails/{$mail->id}/request", ['company_id' => $this->demo, ...($n === 'Q4711x' ? ['contact_id' => $this->contact->id] : [])])->assertSessionHasNoErrors();
    }
    [$chosen, $later] = ServiceRequest::query()->orderBy('number')->get()->all();
    expect($chosen->requester_id)->toBeNull()->and($chosen->messages()->sole()->only(['author_id', 'author_name']))->toBe(['author_id' => null, 'author_name' => 'Nina Nova'])
        ->and(app(CustomerWords::class)->of($lena)['messages'])->toBe([]);
    // The contact of the other one is set afterwards.
    app(Requests::class)->setContact($later, $this->contact->id, $this->amra);
    $data = app(CustomerWords::class)->mailsTo('nina@example.com');
    expect(array_column($data['requests_by_mail'], 'subject'))->toBe(['Printer Q4711x', 'Printer Q4712x'])->and($data['messages_by_mail'])->toHaveCount(2)
        ->and(implode(' ', app(CustomerWords::class)->goesByMail('nina@example.com')))->toContain($chosen->label())->toContain($later->label())->toContain(__('servicedesk:privacy.mailbox'));

    $this->withSession(['auth.password_confirmed_at' => now()->timestamp])->post('/admin/outside-people/remove', ['email' => 'nina@example.com'])->assertSessionHasNoErrors();
    expect(msStanding('/Q471\dx|nina/i'))->toBe([]);
});

it('hands out what a contact with an account wrote by mail once', function () {
    $lena = deskPerson($this->contact);
    msArrive(mbMail('Of Lena'));
    $words = app(CustomerWords::class);
    expect($words->of($lena)['messages'])->toHaveCount(1)->and($words->mailsTo('lena@example.com')['messages_by_mail'])->toBe([])->and($words->mailsTo('lena@example.com')['requests_by_mail'])->toBe([]);
});

it('gives a private request by mail only to the address that asked, not to who stands in the contact now (M4)', function () {
    $this->box->update(['request_type_id' => deskKind('Matters of staff', [], ['only_requester' => true])->id]);
    msArrive(mbMail('About my wages'));
    $request = ServiceRequest::query()->sole();
    expect(app(PortalAccounts::class)->recipient($request)[0])->toBe('lena@example.com');
    $this->contact->update(['first_name' => 'Mia', 'email_normalized' => 'mia@example.com']);
    app()->forgetScopedInstances();
    expect(app(PortalAccounts::class)->recipient($request)[0])->toBeNull();
    $mia = deskPerson($this->contact);
    app()->forgetScopedInstances();
    $before = ServiceMail::query()->count();
    deskReply($this->amra, $request, 'Your wages')->assertSessionHasNoErrors();
    expect(ServiceMail::query()->count())->toBe($before);
    $this->get("/service-desk/requests/{$request->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.nobody_reads', true));
    app()->forgetScopedInstances();
    $this->flushSession()->actingAs($mia)->get("/portal/requests/{$request->number}")->assertNotFound();
});

it('makes a contact who is set afterwards no owner of what a stranger wrote (M3, M4)', function () {
    $lena = deskPerson($this->contact);
    $this->box->update(['request_type_id' => deskKind('Matters of staff', [], ['only_requester' => true])->id]);
    msArrive(mbMail('Text of Nina', ['Subject' => 'About my wages'], 'Nina Nova <nina@example.com>'));
    $this->actingAs($this->amra)->post('/service-desk/mails/'.InboundMail::query()->sole()->id.'/request', ['company_id' => $this->demo])->assertSessionHasNoErrors();
    $request = ServiceRequest::query()->sole();
    $this->put("/service-desk/requests/{$request->id}/contact", ['contact_id' => $this->contact->id])->assertSessionHasNoErrors();
    expect($request->refresh()->only(['contact_id', 'requester_id', 'requester_name']))->toBe(['contact_id' => $this->contact->id, 'requester_id' => null, 'requester_name' => 'Nina Nova']);

    $before = ServiceMail::query()->count();
    deskReply($this->amra, $request, 'Your wages')->assertSessionHasNoErrors();
    expect(ServiceMail::query()->count())->toBe($before)->and(app(CustomerWords::class)->of($lena)['requests'])->toBe([]);
    app()->forgetScopedInstances();
    $this->flushSession()->actingAs($lena)->get("/portal/requests/{$request->number}")->assertNotFound();
    app()->forgetScopedInstances();
    $this->flushSession()->actingAs($this->amra)->withSession(['auth.password_confirmed_at' => now()->timestamp])->post('/admin/outside-people/remove', ['email' => 'lena@example.com'])->assertSessionHasNoErrors();
    expect($request->refresh()->subject)->toBe('About my wages');
});

it('makes the contact who wrote the mail its owner when it is set afterwards', function () {
    $lena = deskPerson($this->contact);
    msArrive(mbMail('Text', from: 'Nina Nova <nina@example.com>'));
    $this->actingAs($this->amra)->post('/service-desk/mails/'.InboundMail::query()->sole()->id.'/request', ['company_id' => $this->demo])->assertSessionHasNoErrors();
    $request = ServiceRequest::query()->sole();
    $request->update(['requester_email' => 'LENA@example.com']);
    app(Requests::class)->setContact($request, $this->contact->id, $this->amra);
    expect($request->refresh()->requester_id)->toBe($lena->id);
});

it('keeps no request of a contact who is erased while the mail is on its way (L1)', function () {
    StoredFile::creating(function (): void {
        $this->contact->delete();
        app(CustomerWords::class)->forgetMails('lena@example.com');
    });
    msArrive(mbFiles(['one.png' => mbPng()]));
    expect(ServiceRequest::query()->exists())->toBeFalse()->and(InboundMail::query()->sole()->only(['status', 'reason']))->toBe(['status' => 'waiting', 'reason' => 'unknown']);
});

it('shows a mail that breaks before anything of it is known (L2)', function () {
    $word = 'tm-'.str_repeat('a', 64);
    $this->box->update(['test_hash' => hash('sha256', $word), 'test_sent_at' => now()]);
    $once = false;
    ServiceMailbox::updating(function (ServiceMailbox $m) use (&$once): void {
        if (! $once && $m->isDirty('tested_at')) {
            $once = true;
            throw new RuntimeException('broken');
        }
    });
    msArrive(mbMail(headers: ['Subject' => $word]), mbMail('Behind it'));
    expect(InboundMail::query()->orderBy('uid')->pluck('status')->all())->toBe(['unreadable', 'request']);
});

it('blocks one address and not another that only looks like it, and names the contact before one is blocked (L4)', function () {
    BlockedSender::query()->create(['email' => 'léna@example.com', 'blocked_by' => $this->amra->id]);
    msArrive(mbMail(), "Authentication-Results: mx.example.com; dmarc=fail\r\n".mbMail('Forged'));
    expect(ServiceRequest::query()->count())->toBe(1);
    $mail = InboundMail::query()->where('status', 'waiting')->sole();
    $this->actingAs($this->amra)->get("/service-desk/mails/{$mail->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('mail.known', ['Lena Synthetic']));
    $this->post("/service-desk/mails/{$mail->id}/block")->assertSessionHasNoErrors();
    expect(BlockedSender::query()->pluck('email')->sort()->values()->all())->toBe(['lena@example.com', 'léna@example.com']);
});

it('cuts a link that stops mails also when a mail program wrote it anew (L6, F-4)', function (string $link) {
    expect(implode(' ', MailWords::split("Thank you\n\n> No more mails: <{$link}>\n> Bye", true)))->not->toContain('q4711xkey')->toContain('Thank you')->toContain('Bye');
})->with([
    'once' => 'https://links.example.net/?url=https%3A%2F%2Fapp.example.com%2Fservice-desk%2Fmails%2Fq4711xkey%2Fstop&data=1',
    'twice' => 'https://links.example.net/?url=https%253A%252F%252Fapp.example.com%252Fservice-desk%252Fmails%252Fq4711xkey%252Fstop&data=1',
    'in signs of its own' => 'https://links.example.net/v2/url?u=https-3A__app.example.com_service-2Ddesk_mails_q4711xkey_stop&d=1',
]);

it('keeps a very long word of a mail and needs no time for it (F-3)', function (string $jit, string $end, int $left) {
    $before = (string) ini_set('pcre.jit', $jit);
    $word = str_repeat('http://', 142857).$end;
    $start = hrtime(true);
    $words = MailWords::split($word, false);
    $seconds = (hrtime(true) - $start) / 1e9;
    ini_set('pcre.jit', $before);
    expect(strlen(preg_replace('/\s/', '', implode('', $words))))->toBe($left)->and($seconds)->toBeLessThan(1);
})->with(['with the compiler' => '1', 'without it' => '0'])->with(['without our link' => ['s', 1000000], 'with our link' => ['x/service-desk/mails/q4711xkey', 0]]);

it('leaves a mailbox alone that somebody changed while it was read (L7)', function () {
    InboundMail::created(fn () => DB::table('service_mailboxes')->update(['host' => 'other.example.com', 'last_uid' => 2]));
    msArrive(mbMail('One'), mbMail('Two'));
    expect(InboundMail::query()->count())->toBe(1)->and($this->box->refresh()->only(['host', 'last_uid', 'error']))->toBe(['host' => 'other.example.com', 'last_uid' => 2, 'error' => null]);
});

it('reads mails also when cleaning breaks, and says so (L8)', function () {
    Exceptions::fake();
    $this->travel(-40)->days();
    InboundMail::query()->create(['mailbox_id' => $this->box->id, 'uid' => 1, 'status' => 'waiting', 'arrived_at' => now()]);
    $this->travelBack();
    $this->travelTo('2027-02-15 09:00:00');
    InboundMail::updating(fn (InboundMail $m) => $m->status === 'gone' ? throw new RuntimeException('broken') : null);
    msArrive(mbMail());
    expect(ServiceRequest::query()->count())->toBe(1);
    Exceptions::assertReported(RuntimeException::class);
});

it('makes a request of a mail with a hundred files of long names (L9)', function () {
    $names = array_map(fn (int $n): string => str_repeat('д', 150)."{$n}.exe", range(1, 98));
    msArrive(mbMail(implode('', array_map(fn (string $n): string => "--b1\r\nContent-Type: application/octet-stream; name=\"{$n}\"\r\n\r\nx\r\n", $names)).'--b1--', ['Content-Type' => 'multipart/mixed; boundary="b1"']));
    expect(ServiceRequest::query()->sole()->messages()->sole()->held_back)->toHaveCount(98);
});

it('names contacts without their addresses where a mail becomes a request (L10)', function () {
    msArrive(mbMail(from: 'nina@example.com'));
    $mail = InboundMail::query()->sole();
    $page = "/service-desk/mails/{$mail->id}";
    $version = (string) $this->actingAs($this->amra)->get($page)->assertOk()->viewData('page')['version'];
    $this->get("{$page}?company={$this->demo}", ['X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'X-Inertia-Partial-Component' => 'ServiceDesk::Mail', 'X-Inertia-Partial-Data' => 'contacts'])
        ->assertOk()->assertJsonPath('props.contacts', [['id' => $this->contact->id, 'name' => 'Lena Synthetic']]);
});

it('counts the text of mails that wait and the files of blocked senders in the share of customers (L5)', function () {
    $used = fn (): int => app(Limits::class)->storage()['used'];
    BlockedSender::query()->create(['email' => 'nina@example.com', 'blocked_by' => $this->amra->id]);
    expect($used())->toBe(0);
    msArrive(mbFiles(['one.png' => mbPng()], '', from: 'nina@example.com'));
    expect(InboundMail::query()->sole()->status)->toBe('spam')->and($used())->toBe(1);
    msArrive(mbMail(str_repeat('word ', 200_000), from: 'tarik@example.net'));
    expect(InboundMail::query()->orderByDesc('id')->value('text_bytes'))->toBe(999_999)->and($used())->toBe(1);
    msArrive(mbMail(str_repeat('more ', 200_000), from: 'tarik@example.net'));
    expect($used())->toBe(2);
    InboundMail::query()->where('status', 'waiting')->get()->each(app(IncomingMails::class)->empty(...));
    expect($used())->toBe(1);
});
