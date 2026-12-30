<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\EinvoiceInbound\Contracts\Imap;
use Modules\EinvoiceInbound\Contracts\ImapServer;
use Modules\ServiceDesk\Domain\InboundMail;
use Modules\ServiceDesk\Domain\MailIntake;
use Modules\ServiceDesk\Domain\MailThread;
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
        $part = substr($this->out, 0, $count);
        $this->out = substr($this->out, $count);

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
    mbArrive(mbFiles(['small.png' => mbPng(), 'huge.png' => $picture(6_000, 5_000), 'a.png' => $picture(3_000, 1_000)]));

    expect(ServiceRequest::query()->count())->toBe(1);
    $message = ServiceRequest::query()->sole()->messages()->sole();
    expect($message->files()->pluck('original_name')->all())->toBe(['small.png', 'a.png'])->and($message->held_back)->toEqual([['name' => 'huge.png', 'why' => 'pixels']]);
});
