<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Models\AuditEntry;
use App\Models\StoredFile;
use App\Models\User;
use App\Modules\TenantModules;
use App\Privacy\ContactData;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\Contact;
use Modules\ServiceDesk\Domain\MailStop;
use Modules\ServiceDesk\Domain\MailStops;
use Modules\ServiceDesk\Domain\PortalAccounts;
use Modules\ServiceDesk\Domain\ServiceMail;
use Modules\ServiceDesk\Domain\ServiceMessage;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timesheets;
use Modules\Work\Domain\CustomField;
use Modules\Work\Domain\CustomFieldValue;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueEvent;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTime;
use Modules\Work\Domain\IssueTypes;

require_once __DIR__.'/desk.php';

/* S-1982: everything about a contact from requests as a file, and erased on demand, by the address or by the account. */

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
    $this->contact = deskContact($this->demo, 'Lena');
    $this->lena = deskPerson($this->contact);
    $this->boss = fn () => $this->actingAs($this->amra)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    $this->solve = function (): void {
        foreach (Issue::query()->pluck('id') as $id) {
            $this->actingAs($this->amra)->post("/tasks/{$id}/move", ['status' => 'doing']);
            $this->post("/tasks/{$id}/move", ['status' => 'done'])->assertSessionHasNoErrors();
        }
    };
    $this->find = fn (string $email = 'lena@example.com') => ($this->boss)()->postJson('/admin/outside-people/find', ['email' => $email])->assertOk();
    $this->erase = fn (string $email = 'lena@example.com') => ($this->boss)()->post('/admin/outside-people/remove', ['email' => $email])->assertSessionHasNoErrors()->assertRedirect('/admin/outside-people');
});

/** @return array<string, mixed> one file of the archive */
function deskRecords(string $zip, string $area = 'servicedesk'): array
{
    $path = (string) tempnam(sys_get_temp_dir(), 'desk');
    file_put_contents($path, $zip);
    $archive = new ZipArchive;
    $archive->open($path);
    $content = (string) $archive->getFromName("{$area}.json");
    $archive->close();
    unlink($path);

    return json_decode($content, true, flags: JSON_THROW_ON_ERROR);
}

/** @return list<string> places of the database that hold the words */
function deskStanding(string $pattern, string ...$but): array
{
    $found = [];
    foreach (Schema::getTables() as $table) {
        foreach (DB::table($table['name'])->get() as $row) {
            foreach ((array) $row as $column => $value) {
                $text = is_string($value) ? (json_validate($value) ? (string) json_encode(json_decode($value), JSON_UNESCAPED_UNICODE) : $value) : '';
                // A hash, an id, a token and a locked text hold no words, but their letters can look like them.
                if (preg_match($pattern, $text) === 1 && preg_match('/\A(?:[0-9a-f]{64}|[0-9a-hjkmnp-tv-z]{26}|\$2y\$.{56}|eyJ[\w+\/=]+|[\w.+\/=-]{80,})\z/i', $text) !== 1) {
                    $found[] = "{$table['name']}.{$column}";
                }
            }
        }
    }

    return array_values(array_diff(array_unique($found), $but));
}

it('hands out requests, messages, files and choices of the person, and no internal note and nobody else', function () {
    $kind = deskKind('Fault', [deskQuestion('text', 'Which room')]);
    $request = deskAsk($this->lena, 'Printer', ['request_type_id' => $kind->id, 'answers' => [$kind->questions[0]['id'] => 'Room 7'], 'files' => [UploadedFile::fake()->image('fault.png', 40, 40)]]);
    $this->actingAs($this->selma)->post("/tasks/{$request->issue_id}/comments", ['body' => 'Internal only'])->assertSessionHasNoErrors();
    deskAsk(deskPerson(deskContact($this->demo, 'Mia')), 'Of Mia', ['request_type_id' => $kind->id]);
    MailStops::stop('lena@example.com', kind: 'receipt');
    $data = deskRecords((string) ($this->boss)()->post('/admin/outside-people/data', ['email' => 'Lena@example.com'])->assertOk()->getContent());

    expect($data['requests'])->toHaveCount(1)
        ->and($data['requests'][0])->toMatchArray(['number' => 'R-1001', 'customer' => 'Demo d.o.o.', 'subject' => 'Printer', 'answers' => [['question' => 'Which room', 'answer' => 'Room 7']]])
        ->and($data['messages'][0])->toMatchArray(['request' => 'R-1001', 'text' => 'It hums and stops.'])
        ->and($data['files'][0])->toMatchArray(['request' => 'R-1001', 'name' => 'fault.png'])
        ->and($data['mails'][0]['kind'])->toBe('receipt')
        ->and($data['unwanted_mails'])->toBe([['kind' => 'receipt', 'request' => null]])
        ->and($data['accounts'][0])->toMatchArray(['customer' => 'Demo d.o.o.', 'name' => $this->lena->name])
        ->and((string) json_encode($data))->not->toContain('Mia')->not->toContain('Internal')->not->toContain($this->demo);
});

it('hands out the sign-ins of the account too, which the same page erases, but none of an account of the company', function () {
    deskAsk($this->lena);
    $file = fn (string $email): string => (string) ($this->boss)()->post('/admin/outside-people/data', ['email' => $email])->assertOk()->getContent();
    $account = deskRecords($file('lena@example.com'), 'account');
    expect($account['account'][0])->toMatchArray(['name' => $this->lena->name, 'email' => 'lena@example.com', 'kind' => 'portal'])
        ->and(array_column($account['log'], 'what'))->toContain('servicedesk.request_arrived');

    $path = (string) tempnam(sys_get_temp_dir(), 'desk');
    file_put_contents($path, $file($this->selma->email));
    $archive = new ZipArchive;
    $archive->open($path);
    expect($archive->locateName('account.json'))->toBeFalse();
    $archive->close();
    unlink($path);
});

it('erases name, address, messages and files, and leaves the requests and their booked minutes', function () {
    foreach (['First 4711', 'Second 4711', 'Third 4711'] as $subject) {
        deskAsk($this->lena, $subject, ['body' => 'My number is 4711', 'files' => [UploadedFile::fake()->image('desk-4711.png', 40, 40)]]);
    }
    $issue = Issue::query()->orderBy('id')->firstOrFail();
    app(TenantModules::class)->enable('timesheets');
    app()->forgetScopedInstances();
    $this->actingAs($this->selma)->post("/tasks/{$issue->id}/time", ['date' => '2027-02-15', 'minutes' => 90, 'note' => 'Checked it'])->assertSessionHasNoErrors();
    // Without a note the subject stands in the timesheet.
    $this->post("/tasks/{$issue->id}/time", ['date' => '2027-02-15', 'minutes' => 30])->assertSessionHasNoErrors();
    deskReply($this->selma, $request = ServiceRequest::query()->orderBy('number')->firstOrFail(), 'We come at 10:00')->assertSessionHasNoErrors();
    ($this->solve)();
    MailStops::stop('lena@example.com');
    ($this->erase)();

    expect(deskStanding('/4711|lena/i'))->toBe([])
        ->and(Storage::disk('local')->allFiles())->toBe([])
        ->and(StoredFile::query()->exists())->toBeFalse()
        ->and((int) IssueTime::query()->sum('minutes'))->toBe(120)->and(TimeEntry::query()->sole()->duration_minutes)->toBe(120)
        ->and(TimeEntry::query()->sole()->description)->toBe('R-1001: Checked it; R-1001');
    $this->actingAs($this->selma)->get("/service-desk/requests/{$request->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
        ->where('request.requester', 'Bivši kontakt 1')->where('request.subject', 'Zahtjev R-1001')->where('request.messages.0.body', null)->where('request.messages.0.files', [])->where('request.messages.1.body', 'We come at 10:00'));
    expect(($this->find)()->json('found'))->toBe([]);
});

it('leaves neither the name nor the words in the notices of staff', function () {
    deskRealNotices();
    ($this->boss)()->post("/service-desk/customers/{$this->demo}/contacts/".deskContact($this->demo, 'Mia')->id, ['sees_all' => false])->assertSessionHasNoErrors();
    $mia = User::query()->where('email', 'mia@example.com')->sole();
    app(PortalAccounts::class)->accepted($mia);
    $request = deskAsk($mia, 'Mia needs 4711');
    $this->actingAs($this->amra)->patch("/tasks/{$request->issue_id}", ['assignee_id' => $this->selma->id])->assertSessionHasNoErrors();
    $this->actingAs($mia)->post("/portal/requests/{$request->number}/messages", ['body' => 'Still 4711'])->assertSessionHasNoErrors();
    expect(deskStanding('/4711|mia/i'))->toContain('notifications.data');
    ($this->erase)('mia@example.com');

    expect(deskStanding('/4711|mia/i'))->toBe([]);
});

it('says what is open and what goes before anything happens', function () {
    deskAsk($this->lena);
    $warnings = implode(' ', ($this->find)()->json('warnings'));

    expect($warnings)->toContain(__('servicedesk:privacy.open', ['numbers' => 'R-1001']))->toContain(__('servicedesk:privacy.goes', ['numbers' => 'R-1001']))
        ->toContain(__('core:privacy.contact.portal_account'))->not->toContain(__('core:privacy.contact.account'))
        // Where the subject and files can stand afterwards, in the words of the page.
        ->toContain('service reports and invoices')->toContain('Copies of files')
        ->and($this->lena->refresh()->anonymized_at)->toBeNull()->and(ServiceMessage::query()->sole()->body)->not->toBeNull();
});

it('closes the account with the data: nobody signs in, and no tie is left open', function () {
    $this->lena->forceFill(['password' => 'A-long-password-of-Lena-7'])->save();
    ($this->erase)();

    expect($this->lena->refresh()->anonymized_at)->not->toBeNull()
        ->and($this->lena->deactivated_at)->not->toBeNull()
        ->and($this->lena->name)->toBe('Bivši kontakt 1')
        ->and(deskTie($this->lena)->closed_at)->not->toBeNull()
        ->and(Contact::query()->whereKey($this->contact->id)->exists())->toBeFalse();
    auth()->logout();
    $this->post('/login', ['email' => 'lena@example.com', 'password' => 'A-long-password-of-Lena-7']);
    $this->assertGuest();
});

it('names the messages of others in which the name stands, also without an account', function () {
    $request = deskAsk($this->lena);
    deskReply($this->selma, $request, 'Dear Lena, we come at 10:00')->assertSessionHasNoErrors();
    $mia = deskPerson(deskContact($this->demo, 'Mia'), seesAll: true);
    $second = deskAsk($mia, 'Of Mia', ['body' => 'Ask Tarik']);
    deskContact($this->demo, 'Tarik');

    expect(implode(' ', ($this->find)()->json('warnings')))->toContain(__('servicedesk:privacy.quoted', ['numbers' => 'R-1001']))
        ->and(($this->find)('tarik@example.com')->json('warnings'))->toContain(__('servicedesk:privacy.quoted', ['numbers' => $second->label()]))
        ->and(($this->find)('mia@example.com')->json('warnings'))->not->toContain(__('servicedesk:privacy.quoted', ['numbers' => 'R-1001']));
});

it('erases the address on mails and stops of a contact without an account, and only of this one', function () {
    $request = deskAsk($this->lena);
    $tarik = deskContact($this->demo, 'Tarik');
    $request->update(['contact_id' => $tarik->id]);
    deskReply($this->selma, $request, 'For Tarik')->assertSessionHasNoErrors();
    MailStops::stop('tarik@example.com', $request->id);
    MailStops::stop('lena@example.com', kind: 'receipt');
    expect(array_column(($this->find)('tarik@example.com')->json('found'), 'count', 'label'))->toHaveKey(__('servicedesk:module_name'), 2);
    ($this->erase)('tarik@example.com');

    expect(ServiceMail::query()->orderBy('id')->pluck('recipient')->all())->toBe(['lena@example.com', ''])
        ->and(MailStop::query()->pluck('recipient')->all())->toBe(['lena@example.com'])
        ->and(ServiceMessage::query()->whereNull('body')->exists())->toBeFalse()
        ->and($this->lena->refresh()->anonymized_at)->toBeNull();
});

it('takes the words back out of the task, and leaves what staff wrote there', function () {
    ($this->boss)()->post('/tasks/fields', ['name' => 'Room', 'kind' => 'text', 'required' => false, 'active' => true])->assertSessionHasNoErrors();
    $field = CustomField::query()->sole();
    $kind = deskKind('Fault', [[...deskQuestion('text', 'Which room'), 'field_id' => $field->id]]);
    $ask = fn (string $subject, string $room) => deskAsk($this->lena, $subject, ['request_type_id' => $kind->id, 'answers' => [$kind->questions[0]['id'] => $room]]);
    $one = $ask('Subject 4711', 'Room 4711');
    $two = $ask('Subject 4712', 'Room 4712');
    $this->actingAs($this->selma)->patch("/tasks/{$two->issue_id}", ['title' => 'Toner', 'fields' => [$field->id => 'Cellar']])->assertSessionHasNoErrors();
    ($this->erase)();

    expect(Issue::query()->findOrFail($one->issue_id)->title)->toBe('Zahtjev R-1001')
        ->and(Issue::query()->findOrFail($two->issue_id)->title)->toBe('Toner')
        ->and(CustomFieldValue::query()->sole()->value_string)->toBe('Cellar')
        ->and(IssueEvent::query()->where('issue_id', $two->issue_id)->where('field', 'title')->sole()->only(['old_value', 'new_value']))->toBe(['old_value' => null, 'new_value' => 'Toner'])
        ->and(deskStanding('/471[12]/'))->toBe([]);
});

it('names an earlier account of the same contact, whose address is another one', function () {
    $this->contact->update(['email_normalized' => 'lena.new@example.com']);
    expect(($this->find)('lena.new@example.com')->json('warnings'))->toContain(__('servicedesk:privacy.other_account', ['email' => 'lena@example.com']))
        ->and(implode(' ', ($this->find)()->json('warnings')))->not->toContain('lena.new');
});

it('erases the same from the page of the account, with a reason while something is open', function () {
    deskAsk($this->lena, 'Subject 4711');
    ($this->boss)()->post("/admin/users/{$this->lena->id}/deactivate")->assertSessionHasNoErrors();
    ($this->boss)()->get("/admin/users/{$this->lena->id}/data")->assertInertia(fn (AssertableInertia $p) => $p
        ->where('state', 'ready')->where('keptUntil', null)->where('left', [__('servicedesk:privacy.open', ['numbers' => 'R-1001'])])
        ->where('told', [__('servicedesk:privacy.goes', ['numbers' => 'R-1001']), __('servicedesk:privacy.contact_stays')]));
    $remove = fn (array $more = []) => ($this->boss)()->post("/admin/users/{$this->lena->id}/anonymize", ['name' => $this->lena->name, ...$more]);
    $remove()->assertSessionHasErrors('reason');
    expect(ServiceMessage::query()->sole()->body)->not->toBeNull();
    $remove(['reason' => 'Asked for it'])->assertSessionHasNoErrors();

    // The contact is a record of the customer: the page says that it stays, and by the address it goes as well.
    expect(deskStanding('/4711|lena/i'))->toBe(['contacts.first_name', 'contacts.email_normalized'])->and(ServiceMessage::query()->sole()->body)->toBeNull();
    ($this->erase)();
    expect(deskStanding('/4711|lena/i'))->toBe([]);
});

it('needs no reason for a contact who left nothing open, and says all the same what goes', function () {
    deskAsk($this->lena);
    ($this->solve)();
    ($this->boss)()->post("/admin/users/{$this->lena->id}/deactivate")->assertSessionHasNoErrors();
    ($this->boss)()->get("/admin/users/{$this->lena->id}/data")->assertInertia(fn (AssertableInertia $p) => $p->where('left', [])->has('told', 2));
    ($this->boss)()->post("/admin/users/{$this->lena->id}/anonymize", ['name' => $this->lena->name])->assertSessionHasNoErrors();
    expect($this->lena->refresh()->anonymized_at)->not->toBeNull();
});

it('keeps the wish for no mails while the address stays with a contact', function () {
    MailStops::stop('lena@example.com', kind: 'answer');
    deskContact(deskCustomer('Muster GmbH'), 'Lena');
    ($this->boss)()->post("/admin/users/{$this->lena->id}/deactivate")->assertSessionHasNoErrors();
    ($this->boss)()->post("/admin/users/{$this->lena->id}/anonymize", ['name' => $this->lena->name])->assertSessionHasNoErrors();
    expect(MailStop::query()->pluck('recipient')->all())->toBe(['lena@example.com']);
    ($this->erase)();
    expect(MailStop::query()->exists())->toBeFalse();
});

it('takes the words out of a task that was deleted and replaced, too', function () {
    $request = deskAsk($this->lena, 'Subject 4711');
    $first = $request->issue_id;
    $this->actingAs($this->amra)->delete("/tasks/{$first}")->assertSessionHasNoErrors();
    $this->post("/service-desk/requests/{$request->id}/place", ['project_id' => $this->project->id])->assertSessionHasNoErrors();
    expect($request->refresh()->issue_id)->not->toBe($first)->and(Issue::query()->withTrashed()->findOrFail($first)->title)->toBe('Subject 4711');
    ($this->erase)();
    expect(Issue::query()->withTrashed()->findOrFail($first)->title)->toBe('Zahtjev R-1001')->and(deskStanding('/4711/'))->toBe([]);
});

it('leaves the subject in time that was handed in, and none in time that is taken back later', function () {
    app(TenantModules::class)->enable('timesheets');
    app()->forgetScopedInstances();
    $one = deskAsk($this->lena, 'Subject 4711');
    $two = deskAsk($this->lena, 'Subject 4712');
    $this->actingAs($this->selma)->post("/tasks/{$one->issue_id}/time", ['date' => '2027-02-08', 'minutes' => 30])->assertSessionHasNoErrors();
    app(Timesheets::class)->submitWeek($this->selma, '2027-02-08');
    foreach ([$one, $two] as $request) {
        $this->post("/tasks/{$request->issue_id}/time", ['date' => '2027-02-15', 'minutes' => 30])->assertSessionHasNoErrors();
    }
    // The timer writes the title and the note as two texts.
    $this->post("/tasks/{$one->issue_id}/time", ['date' => '2027-02-16', 'minutes' => 30, 'note' => 'Own note'])->assertSessionHasNoErrors();
    TimeEntry::query()->whereDate('work_date', '2027-02-16')->sole()->update(['description' => 'R-1001: Subject 4711; Own note']);
    ($this->solve)();
    ($this->erase)();
    expect(deskStanding('/471[12]/'))->toBe(['time_entries.description'])
        ->and(TimeEntry::query()->whereDate('work_date', '2027-02-16')->sole()->description)->toBe('R-1001; Own note')
        ->and(TimeEntry::query()->whereDate('work_date', '2027-02-15')->sole()->description)->not->toContain('471')
        ->and(TimeEntry::query()->where('status', '!=', 'draft')->sole()->description)->toContain('Subject 4711');

    $time = IssueTime::query()->where('issue_id', $one->issue_id)->whereDate('work_date', '2027-02-15')->sole();
    $this->actingAs($this->selma)->delete("/tasks/{$one->issue_id}/time/{$time->id}")->assertSessionHasNoErrors();
    expect(TimeEntry::query()->whereDate('work_date', '2027-02-15')->sole()->description)->not->toContain('R-1001')->toContain('R-1002');
});

it('takes the subject out of time on a part of the task as well', function () {
    app(TenantModules::class)->enable('timesheets');
    app()->forgetScopedInstances();
    $request = deskAsk($this->lena, 'Subject 4711');
    $part = app(Issues::class)->create($this->project->id, ['title' => 'Order a drum', 'issue_type_id' => collect(app(IssueTypes::class)->all())->first(fn ($t): bool => $t->level === -1)->id, 'parent_id' => $request->issue_id], [], $this->amra);
    $this->actingAs($this->selma)->post("/tasks/{$part->id}/time", ['date' => '2027-02-15', 'minutes' => 30])->assertSessionHasNoErrors();
    expect(TimeEntry::query()->sole()->description)->toBe('R-1001: Subject 4711');
    ($this->solve)();
    ($this->erase)();
    expect(TimeEntry::query()->sole()->description)->toBe('R-1001')->and(deskStanding('/4711/'))->toBe([]);
});

it('erases requests, words and accounts with a prospect whose time is over, also while the module is off', function () {
    $prospect = deskCustomer('Interested GmbH');
    $vera = deskPerson(deskContact($prospect, 'Vera'));
    deskPerson(deskContact($prospect, 'Lena'));
    deskAsk($vera, 'Vera asks 4711', ['files' => [UploadedFile::fake()->image('plan-4711.png', 40, 40)]]);
    deskAsk($this->lena, 'Lena asks 4711', ['company_id' => $prospect]);
    $kept = deskAsk($this->lena, 'At Demo', ['company_id' => $this->demo]);
    // Written to by mail only.
    $called = ServiceRequest::query()->create(['number' => 4000, 'company_id' => $prospect, 'contact_id' => deskContact($prospect, 'Omar')->id, 'requester_name' => 'Omar', 'subject' => 'Omar called 4711', 'channel' => 'phone', 'public_status' => 'received', 'arrived_at' => now()]);
    ServiceMessage::query()->create(['service_request_id' => $called->id, 'side' => 'customer', 'author_name' => 'Omar', 'body' => '4711', 'written_at' => now()]);
    deskReply($this->amra, $called, 'We call back')->assertSessionHasNoErrors();
    MailStops::stop('omar@example.com');
    MailStops::stop('lena@example.com', kind: 'receipt');
    Company::query()->whereKey($prospect)->firstOrFail()->forceFill(['kind' => 'prospect', 'prospect_activity_on' => '2025-01-01', 'prospect_notified_on' => '2027-01-01'])->save();
    app(TenantModules::class)->disable('servicedesk');
    app()->forgetScopedInstances();
    $this->artisan('projektrack:crm:prospects')->assertSuccessful();

    expect(Company::query()->whereKey($prospect)->firstOrFail()->prospect_erased_on)->not->toBeNull()
        ->and(deskStanding('/4711|vera|omar/i'))->toBe([])
        ->and(Storage::disk('local')->allFiles())->toBe([])
        ->and($vera->refresh()->anonymized_at)->not->toBeNull()
        ->and(deskTie($vera)->closed_at)->not->toBeNull()
        // Lena goes on at the other customer, with her request there and her wish for no receipts.
        ->and($this->lena->refresh()->anonymized_at)->toBeNull()->and($this->lena->deactivated_at)->toBeNull()
        ->and(deskTie($this->lena, $prospect)->closed_at)->not->toBeNull()->and(deskTie($this->lena, $this->demo)->closed_at)->toBeNull()
        ->and($kept->refresh()->subject)->toBe('At Demo')
        ->and(MailStop::query()->pluck('recipient')->all())->toBe(['lena@example.com'])
        ->and(ServiceMail::query()->where('service_request_id', $kept->id)->pluck('recipient')->unique()->all())->toBe(['lena@example.com'])
        ->and(ServiceMail::query()->where('service_request_id', '!=', $kept->id)->where('recipient', '!=', '')->exists())->toBeFalse();
});

it('answers 403 without the right to personal data, and logs what was done without a name', function () {
    foreach (['find', 'data', 'remove'] as $action) {
        $this->actingAs($this->selma)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->postJson("/admin/outside-people/{$action}", ['email' => 'lena@example.com'])->assertForbidden();
    }
    expect(User::query()->where('email', 'lena@example.com')->exists())->toBeTrue();
    ($this->boss)()->post('/admin/outside-people/data', ['email' => 'lena@example.com'])->assertOk();
    app(ContactData::class)->forget('lena@example.com', $this->amra);
    $log = AuditEntry::query()->whereIn('action', ['privacy.contact_exported', 'privacy.contact_removed', 'privacy.anonymized'])->get();
    expect($log)->toHaveCount(3)->and((string) json_encode($log->pluck('context')->all()))->not->toContain('lena')->not->toContain('Lena');
});
