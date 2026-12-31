<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Models\StoredFile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Company;
use Modules\ServiceDesk\Domain\BlockedSender;
use Modules\ServiceDesk\Domain\InboundMail;
use Modules\ServiceDesk\Domain\PortalAccount;
use Modules\ServiceDesk\Domain\ServiceMessage;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\Work\Domain\Issue;

require_once __DIR__.'/desk.php';
require_once __DIR__.'/mailbox.php';

/* S-1982 for mails: what somebody without an account wrote by mail, and what waits, is handed out and erased by the address. */

beforeEach(function () {
    // The made-up names and addresses are always the same: by chance one holds a word these tests look for.
    fake()->seed(35);
    $this->travelTo('2027-02-15 09:00:00');
    Storage::fake('local');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    $this->selma = deskUser('service_agent', 'Selma Service');
    $this->demo = deskCustomer('Demo d.o.o.');
    [$this->project, $package] = deskProject($this->demo, 'Support Demo', $this->selma);
    deskPlace($this->demo, $this->project->id, $package->id);
    mbBox();
    $this->post = fn (string $action, string $email = 'lena@example.com') => $this->actingAs($this->amra)->withSession(['auth.password_confirmed_at' => now()->timestamp])->post("/admin/outside-people/{$action}", ['email' => $email]);
    $this->data = function (string $email = 'lena@example.com'): array {
        $path = (string) tempnam(sys_get_temp_dir(), 'desk');
        file_put_contents($path, (string) ($this->post)('data', $email)->assertOk()->getContent());
        $archive = new ZipArchive;
        $archive->open($path);
        $content = (string) $archive->getFromName('servicedesk.json');
        $archive->close();
        unlink($path);

        return json_decode($content, true, flags: JSON_THROW_ON_ERROR);
    };
    // Every place of the database that still holds the words.
    $this->standing = function (string $pattern): array {
        $found = [];
        foreach (Schema::getTables() as $table) {
            foreach (DB::table($table['name'])->get() as $row) {
                foreach ((array) $row as $column => $value) {
                    is_string($value) && preg_match($pattern, $value) === 1 && $found[] = "{$table['name']}.{$column}";
                }
            }
        }

        return array_values(array_unique($found));
    };
});

it('hands out a mail that waits under "Unknown senders", and erasing removes it with its files', function () {
    mbArrive(mbFiles(['lena-47114711.png' => mbPng()], 'My number is 47114711'), mbMail('Of somebody else', from: 'Mia Synthetic <mia@example.com>'));
    expect(InboundMail::query()->where('status', 'waiting')->count())->toBe(2)->and(StoredFile::query()->count())->toBe(1);

    $data = ($this->data)('Lena@example.com');
    expect($data['incoming_mails'])->toHaveCount(1)
        ->and($data['incoming_mails'][0])->toMatchArray(['status' => 'waiting', 'name' => 'Lena Synthetic', 'subject' => 'Printer does not print'])
        ->and($data['incoming_mails'][0]['text'])->toContain('47114711')
        ->and($data['incoming_mails'][0]['files'][0]['name'])->toBe('lena-47114711.png')
        ->and((string) json_encode($data))->not->toContain('Mia')->not->toContain('mia@');
    $found = ($this->post)('find')->assertOk();
    expect($found->json('warnings'))->toContain(__('servicedesk:privacy.mails_waiting', ['count' => 1]))
        ->and(array_column($found->json('found'), 'count', 'label'))->toBe([__('servicedesk:module_name') => 1]);

    ($this->post)('remove')->assertSessionHasNoErrors();
    expect(($this->standing)('/47114711|lena@|synthetic/i'))->toBe([])
        ->and(StoredFile::query()->exists())->toBeFalse()->and(Storage::disk('local')->allFiles())->toBe([])
        // Encrypted, so the search above cannot see them.
        ->and(InboundMail::query()->where('status', 'gone')->sole()->only(['email', 'sender', 'subject', 'body', 'held_back']))->toBe(['email' => null, 'sender' => null, 'subject' => null, 'body' => null, 'held_back' => null])
        ->and(InboundMail::query()->where('status', 'waiting')->sole()->body)->toContain('Of somebody else')
        ->and(($this->post)('find')->json('found'))->toBe([]);
});

it('does not read an erased mail again', function () {
    $mail = mbMail('My number is 47114711');
    mbArrive($mail);
    ($this->post)('remove')->assertSessionHasNoErrors();
    mbArrive($mail);

    expect(InboundMail::query()->where('status', 'waiting')->exists())->toBeFalse()->and(($this->standing)('/lena@|synthetic/i'))->toBe([]);
});

it('hands out and erases requests and messages by mail of a contact without an account, and leaves that they were there', function () {
    deskContact($this->demo, 'Lena');
    mbArrive(mbFiles(['lena-47114711.png' => mbPng()], "My number is 47114711\r\n\r\nOn Monday Selma wrote:\r\n> earlier 47114711", ['Subject' => 'Printer 47114711']));
    $request = ServiceRequest::query()->sole();
    $data = ($this->data)();
    expect($data['requests_by_mail'][0])->toMatchArray(['number' => 'R-1001', 'subject' => 'Printer 47114711'])
        ->and($data['messages_by_mail'][0]['text'])->toContain('47114711')
        ->and($data['messages_by_mail'][0]['files'][0]['name'])->toBe('lena-47114711.png')
        ->and(implode(' ', ($this->post)('find')->json('warnings')))->toContain(__('servicedesk:privacy.open', ['numbers' => 'R-1001']));

    ($this->post)('remove')->assertSessionHasNoErrors();
    expect(($this->standing)('/47114711|lena@|synthetic/i'))->toBe([])
        ->and(Storage::disk('local')->allFiles())->toBe([])
        ->and($request->refresh()->subject)->toBe('Zahtjev R-1001')
        ->and($request->requester_name)->toBeNull()
        ->and(ServiceMessage::query()->sole()->removed_at)->not->toBeNull()
        ->and(PortalAccount::query()->exists())->toBeFalse()
        ->and(User::query()->where('email', 'lena@example.com')->exists())->toBeFalse()
        ->and(($this->post)('find')->json('found'))->toBe([]);
    // Nobody reads an empty place where a name was.
    $this->actingAs($this->selma)->get("/service-desk/requests/{$request->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.requester', 'Former contact')->where('request.messages.0.author', 'Former contact'));
});

it('takes the words by mail out of a task that was replaced, too', function () {
    deskContact($this->demo, 'Lena');
    mbArrive(mbMail('My number is 47114711', ['Subject' => 'Printer 47114711']));
    $request = ServiceRequest::query()->sole();
    $this->actingAs($this->amra)->delete("/tasks/{$request->issue_id}")->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    $this->post("/service-desk/requests/{$request->id}/place", ['project_id' => $this->project->id])->assertSessionHasNoErrors();
    expect(Issue::query()->withTrashed()->count())->toBe(2);
    ($this->post)('remove')->assertSessionHasNoErrors();
    expect(($this->standing)('/47114711|lena@/i'))->toBe([]);
});

it('erases what came by mail with a prospect whose time is over, also what still waits', function () {
    $prospect = deskCustomer('Interested GmbH');
    deskContact($prospect, 'Vera');
    deskContact($prospect, 'Omar');
    deskContact($this->demo, 'Lena');
    BlockedSender::query()->create(['email' => 'omar@example.com', 'blocked_by' => $this->selma->id]);
    mbArrive(mbMail('Vera asks 47114711', ['Subject' => 'Offer 47114711'], 'Vera Synthetic <vera@example.com>'), "Authentication-Results: mx.example.com; dmarc=fail header.from=example.com\r\n".mbMail('Waits 47114711', from: 'Vera Synthetic <vera@example.com>'), mbMail('Of Lena'), mbMail('Spam 47114711', from: 'Omar Synthetic <omar@example.com>'));
    expect(ServiceRequest::query()->count())->toBe(2)->and(InboundMail::query()->where('status', 'waiting')->count())->toBe(1);
    Company::query()->whereKey($prospect)->firstOrFail()->forceFill(['kind' => 'prospect', 'prospect_activity_on' => '2025-01-01', 'prospect_notified_on' => '2027-01-01'])->save();
    $this->artisan('projektrack:crm:prospects')->assertSuccessful();
    app()->forgetScopedInstances();
    // Whole words: a random token can hold these four letters.
    expect(($this->standing)('/47114711|\b(vera|omar)\b/i'))->toBe([])->and(InboundMail::query()->whereIn('status', ['waiting', 'spam'])->exists())->toBeFalse()
        ->and(BlockedSender::query()->exists())->toBeFalse()
        ->and(ServiceRequest::query()->where('company_id', $this->demo)->sole()->requester_email)->toBe('lena@example.com');
});

it('forgets a block of the address, and keeps the one of another', function () {
    foreach (['lena@example.com', 'mia@example.com'] as $email) {
        BlockedSender::query()->create(['email' => $email, 'blocked_by' => $this->selma->id]);
    }
    expect(($this->data)()['blocked'])->toHaveCount(1)->and(($this->post)('find')->json('found'))->toHaveCount(1);
    ($this->post)('remove')->assertSessionHasNoErrors();

    expect(BlockedSender::query()->get()->pluck('email')->all())->toBe(['mia@example.com']);
});
