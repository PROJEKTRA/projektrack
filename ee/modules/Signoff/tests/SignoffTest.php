<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Authorization\RoleManager;
use App\Licensing\InstanceId;
use App\Licensing\InstanceLicense;
use App\Licensing\LicenseToken;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\SharedLink;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Privacy\ContactData;
use App\Settings\Settings;
use App\SharedLinks\ExternalSharing;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Contact;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackage;
use Modules\ServiceReports\Domain\Reports;
use Modules\ServiceReports\Domain\ServiceReport;
use Modules\Signoff\Domain\AnswerNotice;
use Modules\Signoff\Domain\ContactSignoffs;
use Modules\Signoff\Domain\PersonalSignoffs;
use Modules\Signoff\Domain\RequestMail;
use Modules\Signoff\Domain\SendRequest;
use Modules\Signoff\Domain\SignoffDelivery;
use Modules\Signoff\Domain\SignoffEvent;
use Modules\Signoff\Domain\SignoffRequest;
use Modules\Signoff\Domain\Signoffs;
use Modules\Timesheets\Domain\Timesheets;

/*
 * PRD-REP-10: customers approve service reports behind a link.
 */

beforeEach(function () {
    // E-mails go out at once, also where the environment has a queue.
    config(['queue.default' => 'sync']);
    $this->travelTo('2026-11-05 09:00:00');
    $this->tenant->update(['base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    foreach (['rates', 'service_reports'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    $this->file = sys_get_temp_dir().'/instance-id-'.bin2hex(random_bytes(6));
    app()->bind(InstanceId::class, fn () => new InstanceId($this->file));
    $pair = sodium_crypto_sign_keypair();
    config(['license-keys.keys' => [['kid' => 'k', 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)), 'valid_from' => '2026-09-01T00:00:00Z', 'valid_until' => '2027-12-31T00:00:00Z', 'status' => 'active']]]);
    app()->forgetScopedInstances();
    app(InstanceLicense::class)->install(LicenseToken::encode([
        'addons' => [], 'features' => [], 'binding' => ['domains' => ['localhost'], 'instance_id' => app(InstanceId::class)->get()], 'customer' => ['id' => 'lc_1', 'name' => 'Primjer d.o.o.'],
        'edition' => 'business', 'plan' => 'founding_customer_business', 'issued_at' => '2026-09-02T09:00:00Z', 'not_before' => '2026-09-02T00:00:00Z', 'expires_at' => '2027-09-01T00:00:00Z',
        'grace' => ['expiry_days' => 14], 'iss' => 'projektra-licensing', 'kid' => 'k', 'license_id' => 'lic_01JD8QA2H6W4C8E0G2J4L6N8Q0', 'seats' => ['full' => 12, 'light' => 5], 'serial' => 3, 'status' => 'active', 'v' => 1,
    ], sodium_crypto_sign_secretkey($pair)));
    app()->forgetScopedInstances();
    app(TenantModules::class)->enable('signoff');
    app()->forgetScopedInstances();
    $this->controller = sgUser('controller');
    $company = app(Companies::class)->create([
        'company' => ['name' => 'Synthetic Client GmbH', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '10000', 'country_code' => 'DE'],
    ], $this->controller);
    Contact::query()->create(['company_id' => $company->id, 'first_name' => 'Bea', 'last_name' => 'Buyer', 'email_normalized' => 'bea@customer.test']);
    [$this->project, $this->package] = sgProject($company->id, 'P-00001');
    $this->employee = sgUser('employee');
    sgJoin($this->employee, $this->project, 'project_member');
    $this->report = sgReport($this->project, $this->package);
    $this->actingAs($this->controller);
});

afterEach(fn () => @unlink($this->file));

function sgUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

function sgJoin(User $user, Project $project, string $role): void
{
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', $role)->firstOrFail()->id]);
    app()->forgetScopedInstances();
}

/** @return array{0: Project, 1: WorkPackage} */
function sgProject(string $companyId, string $number): array
{
    $project = Project::query()->create(['number' => $number, 'name' => "Project {$number}", 'company_id' => $companyId, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);

    return [$project, app(WorkBreakdown::class)->add($project, ['name' => 'Consulting', 'billable' => true], null)];
}

/** An approved report of one booking in October. */
function sgReport(Project $project, WorkPackage $package): ServiceReport
{
    sgBook($package->id, '2026-10-05', 450, 'Workshop');
    $reports = app(Reports::class);

    return $reports->approve($reports->generate($project->id, '2026-10-01', '2026-10-31', false, test()->controller), test()->controller);
}

function sgBook(string $packageId, string $date, int $minutes, string $text): void
{
    $entry = app(Timesheets::class)->book(test()->employee, $packageId, $date, $minutes, $text);
    app(Timesheets::class)->submitWeek(test()->employee, $date);
    app(Timesheets::class)->approve(test()->controller, [(string) $entry?->id]);
}

/** The path of a fresh link, with nobody signed in any more. */
function sgLink(): string
{
    test()->post('/signoffs/'.test()->report->id.'/link')->assertSessionHasNoErrors();
    $url = session('signoff_link');
    auth()->logout();

    return (string) parse_url(is_string($url) ? $url : '', PHP_URL_PATH);
}

it('shows the customer the report behind the link and keeps the approval as evidence, once', function () {
    Notification::fake();
    $path = sgLink();

    $this->get($path)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('Signoff::Shared', false)->where('open', true)->where('buyer', 'Synthetic Client GmbH')->has('rows', 1)->where('rows.0.3', 'Workshop')->where('rows.0.4', '7:30')->has('columns', 5));
    expect($this->get("{$path}/pdf")->assertOk()->getContent())->toStartWith('%PDF');

    // Nothing without a name, no comment without words.
    $this->post("{$path}/approve")->assertSessionHasErrors('name');
    $this->post("{$path}/comment", ['name' => 'Bea Buyer'])->assertSessionHasErrors('comment');
    $this->post("{$path}/comment", ['name' => 'Bea Buyer', 'comment' => 'What was the workshop about?'])->assertSessionHasNoErrors()->assertRedirect($path);
    $request = SignoffRequest::query()->sole();
    expect($request->status)->toBe('open');
    $this->get($path)->assertInertia(fn (AssertableInertia $p) => $p->where('open', true)->where('comments.0.comment', 'What was the workshop about?'));

    $this->post("{$path}/approve", ['name' => 'Bea Buyer'])->assertSessionHasNoErrors()->assertRedirect($path);
    $approval = SignoffEvent::query()->where('kind', 'approved')->sole();
    expect($request->refresh()->status)->toBe('approved')
        ->and($approval->name)->toBe('Bea Buyer')->and($approval->ip_address)->toBe('127.0.0.1')->and($approval->content_hash)->toBe($this->report->content_hash)
        ->and($approval->shared_link_id)->toBe(SharedLink::query()->sole()->id)->and($approval->occurred_at->toDateTimeString())->toBe('2026-11-05 09:00:00')
        // Encrypted at rest.
        ->and(DB::table('signoff_events')->where('id', $approval->id)->value('ip_address'))->not->toContain('127.0.0.1');
    Notification::assertSentToTimes($this->controller, AnswerNotice::class, 2);

    $this->post("{$path}/approve", ['name' => 'Somebody Else'])->assertSessionHasErrors('request');
    expect(SignoffEvent::query()->where('kind', 'approved')->count())->toBe(1);
    $this->get($path)->assertInertia(fn (AssertableInertia $p) => $p->where('open', false)->where('state', fn (string $s): bool => str_contains($s, 'Bea Buyer')));
    expect(fn () => $approval->update(['name' => 'X']))->toThrow(LogicException::class)
        ->and(fn () => $request->update(['status' => 'open']))->toThrow(LogicException::class)
        ->and(AuditEntry::query()->get()->toJson())->toContain('signoff.approved')->not->toContain('shl_');
});

it('refuses the approval of a report that no longer holds', function () {
    $path = sgLink();
    $this->actingAs($this->controller);
    sgBook($this->package->id, '2026-10-06', 60, 'Late booking');
    auth()->logout();

    $this->post("{$path}/approve", ['name' => 'Bea Buyer'])->assertSessionHasErrors('request');
    $this->get($path)->assertInertia(fn (AssertableInertia $p) => $p->where('open', false));
    expect(SignoffRequest::query()->sole()->status)->toBe('open');
    $this->actingAs($this->controller)->post("/signoffs/{$this->report->id}/link")->assertSessionHasErrors('report');
});

it('mails a link only to contacts of the customer', function () {
    Notification::fake();
    $this->post("/signoffs/{$this->report->id}/send", ['recipients' => ['stranger@other.test']])->assertSessionHasErrors('recipients.0');
    expect(SignoffRequest::query()->count())->toBe(0);

    $this->post("/signoffs/{$this->report->id}/send", ['recipients' => ['bea@customer.test']])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    Notification::assertSentOnDemand(RequestMail::class, fn (RequestMail $mail, array $channels, object $to): bool => preg_match('~/s/shl_[A-Za-z0-9_-]{43}$~', (string) $mail->toMail($to)->actionUrl) === 1);
    expect(SignoffDelivery::query()->sole()->status)->toBe('sent')
        ->and(AuditEntry::query()->get()->toJson())->not->toContain('bea@customer.test');
    // What was said through the link belongs to the data of that person (S-1783).
    $url = null;
    Notification::assertSentOnDemand(RequestMail::class, function (RequestMail $mail, array $channels, object $to) use (&$url): bool {
        $url = (string) parse_url((string) $mail->toMail($to)->actionUrl, PHP_URL_PATH);

        return true;
    });
    auth()->logout();
    $this->post("{$url}/approve", ['name' => 'Bea Buyer'])->assertSessionHasNoErrors();
    $data = app(ContactSignoffs::class)->export('bea@customer.test');
    expect($data['requests'])->toHaveCount(1)->and($data['answers'][0])->toMatchArray(['what' => 'approved', 'name' => 'Bea Buyer'])
        ->and(json_encode(app(PersonalSignoffs::class)->export($this->controller)))->not->toContain('Bea Buyer');
});

it('ends every link when the request is withdrawn, and can ask again', function () {
    $path = sgLink();
    $this->actingAs($this->controller)->delete("/signoffs/{$this->report->id}")->assertSessionHasNoErrors();
    auth()->logout();
    $this->get($path)->assertNotFound();
    $this->post("{$path}/approve", ['name' => 'Bea Buyer'])->assertNotFound();

    $this->actingAs($this->controller);
    $again = sgLink();
    $this->get($again)->assertOk();
    $this->get($path)->assertNotFound();
    expect(SignoffEvent::query()->orderBy('id')->pluck('kind')->all())->toBe(['requested', 'withdrawn', 'requested']);
    // The person finds the own steps in the file of their data (S-1765).
    $person = User::query()->findOrFail(SignoffEvent::query()->whereNotNull('user_id')->firstOrFail()->user_id);
    expect(array_column(app(PersonalSignoffs::class)->export($person)['approvals'], 'what'))->toBe(['requested', 'withdrawn', 'requested']);
});

it('lets project leads ask only for their projects, without the address of the customer', function () {
    $lead = sgUser('project_lead');
    sgJoin($lead, $this->project, 'project_lead');
    [$other, $package] = sgProject($this->project->company_id, 'P-00002');
    sgJoin($this->employee, $other, 'project_member');
    $hidden = sgReport($other, $package);
    $path = sgLink();
    $this->post("{$path}/approve", ['name' => 'Bea Buyer']);

    $this->actingAs($this->controller)->get('/signoffs')->assertInertia(fn (AssertableInertia $p) => $p->has('reports', 2));
    $this->actingAs($lead)->get('/signoffs')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->has('reports', 1)->where('reports.0.status', 'approved')->where('reports.0.events.1.name', 'Bea Buyer')->where('reports.0.events.1.ip', null)->where('reports.0.events.1.hash', null));
    $this->post("/signoffs/{$hidden->id}/link")->assertNotFound();
    $this->delete("/signoffs/{$hidden->id}")->assertNotFound();

    $this->actingAs(sgUser('employee'))->get('/signoffs')->assertForbidden();
    $this->post("/signoffs/{$this->report->id}/link")->assertNotFound();
});

it('keeps requests of one company from another', function () {
    $path = sgLink();
    $request = SignoffRequest::query()->sole();
    $foreign = Tenant::factory()->create();
    app(TenantContext::class)->run($foreign, function () use ($request): void {
        expect(SignoffRequest::query()->find($request->id))->toBeNull()->and(SignoffEvent::query()->count())->toBe(0);
    });
    $this->get($path)->assertOk();
});

it('does not mail a link of a request that was withdrawn, also when somebody else is asked after', function () {
    Notification::fake();
    Queue::fake();
    $this->post("/signoffs/{$this->report->id}/send", ['recipients' => ['bea@customer.test']])->assertSessionHasNoErrors();
    $this->delete("/signoffs/{$this->report->id}")->assertSessionHasNoErrors();
    $this->post("/signoffs/{$this->report->id}/link")->assertSessionHasNoErrors();
    $delivery = SignoffDelivery::query()->sole();
    (new SendRequest($this->tenant->id, $delivery->id))->handle(app(TenantContext::class));
    app(TenantContext::class)->set($this->tenant);
    Notification::assertNothingSentTo([$this->controller]);
    expect($delivery->refresh()->status)->toBe('failed')->and(SharedLink::query()->count())->toBe(1);
    // A link made for a request that ended a moment ago.
    $request = SignoffRequest::query()->sole();
    DB::table('signoff_requests')->update(['status' => 'withdrawn']);
    expect(fn () => app(Signoffs::class)->link($request, $this->controller))->toThrow(ValidationException::class);
});

it('says how the link of an answer was given, and lets nobody approve who is signed in', function () {
    Notification::fake();
    $path = sgLink();
    $other = sgUser('controller');
    SignoffRequest::query()->update(['requested_by' => $other->id]);
    $this->actingAs($this->controller)->post("{$path}/approve", ['name' => 'Bea Buyer'])->assertSessionHasErrors('request');
    expect(SignoffEvent::query()->where('kind', 'approved')->count())->toBe(0);
    auth()->logout();
    $this->post("{$path}/approve", ['name' => 'Bea Buyer', 'comment' => 'All fine'])->assertSessionHasNoErrors();
    // Who asked and who made the link are both told.
    Notification::assertSentTo([$other, $this->controller], AnswerNotice::class);
    expect(DB::table('signoff_events')->where('kind', 'approved')->value('comment'))->not->toContain('fine');
    $this->actingAs($this->controller)->get('/signoffs')->assertInertia(fn (AssertableInertia $p) => $p->where('reports.0.events.1.handed_by', $this->controller->name)->where('reports.0.events.1.mailed_to', null)->where('reports.0.events.1.comment', 'All fine'));
});

/*
 * BL-061: the tenant's policy for external sharing.
 */

/** Allows mails to people outside only for these domains, as Admin > Settings does. */
function sgAllowDomains(string $domains): void
{
    $settings = app(Settings::class);
    $settings->save('core', [...$settings->values('core'), 'external_share_domains' => $domains], test()->controller);
}

it('refuses a request to an address outside the allowed domains before it is opened, and audits it (BL-061)', function () {
    Notification::fake();
    sgAllowDomains('partner.example');

    $this->post("/signoffs/{$this->report->id}/send", ['recipients' => ['bea@customer.test']])->assertSessionHasErrors('recipients');
    app(TenantContext::class)->set($this->tenant);

    expect(SignoffRequest::query()->count())->toBe(0)
        ->and(SignoffDelivery::query()->count())->toBe(0)
        ->and(SharedLink::query()->count())->toBe(0)
        ->and(AuditEntry::query()->where('action', 'external_sharing.refused')->sole()->contextData())->toBe(['context' => 'signoff', 'count' => 1, 'domains' => ['customer.test']]);
    Notification::assertNothingSent();

    sgAllowDomains('Customer.test');
    $this->post("/signoffs/{$this->report->id}/send", ['recipients' => ['bea@customer.test']])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    expect(SignoffDelivery::query()->sole()->status)->toBe('sent');
});

it('does not mail a request that waited in the queue when the policy changed meanwhile (BL-061)', function () {
    Notification::fake();
    Queue::fake();
    $this->post("/signoffs/{$this->report->id}/send", ['recipients' => ['bea@customer.test']])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $delivery = SignoffDelivery::query()->sole();

    sgAllowDomains('partner.example');
    (new SendRequest($this->tenant->id, $delivery->id))->handle(app(TenantContext::class));
    app(TenantContext::class)->set($this->tenant);

    expect($delivery->refresh()->status)->toBe('failed')
        ->and(SharedLink::query()->count())->toBe(0)
        ->and(AuditEntry::query()->where('action', 'external_sharing.refused')->sole()->contextData())->toMatchArray(['context' => 'signoff_mail', 'domains' => ['customer.test']]);
    Notification::assertNothingSent();
});

it('lists the link of a request mailed outside a later policy; a copied link is not judged (BL-061)', function () {
    Notification::fake();
    $this->post("/signoffs/{$this->report->id}/send", ['recipients' => ['bea@customer.test']])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $link = SharedLink::query()->sole();
    $this->post("/signoffs/{$this->report->id}/link")->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    sgAllowDomains('partner.example');

    $report = app(ExternalSharing::class)->report();

    expect(array_column($report['links'], 'id'))->toBe([$link->id])
        ->and($report['links'][0])->toMatchArray(['type' => 'report_signoff', 'recipient' => 'bea@customer.test'])
        ->and(app(ExternalSharing::class)->revoke($this->controller))->toBe(1)
        ->and(SharedLink::query()->whereNull('revoked_at')->count())->toBe(1);
});

it('copies no sign-off link without a named address of an allowed domain while the policy is on (S-1724)', function () {
    sgAllowDomains('customer.test');

    $this->post("/signoffs/{$this->report->id}/link")->assertSessionHasErrors('recipient');
    $this->post("/signoffs/{$this->report->id}/link", ['recipient' => 'spy@evil.example'])->assertSessionHasErrors('recipient');
    app(TenantContext::class)->set($this->tenant);
    // A refusal opens no request and makes no link.
    expect(SignoffRequest::query()->count())->toBe(0)
        ->and(SharedLink::query()->count())->toBe(0)
        ->and(AuditEntry::query()->where('action', 'external_sharing.refused')->latest('id')->first()?->contextData())->toMatchArray(['context' => 'signoff_copy', 'domains' => ['evil.example']]);
    expect($this->get('/signoffs')->inertiaProps()['linkNeedsRecipient'])->toBeTrue();

    $this->post("/signoffs/{$this->report->id}/link", ['recipient' => 'bea@customer.test'])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    expect(SharedLink::query()->sole()->recipient)->toBe('bea@customer.test');
});

it('keeps who was asked and signed, and forgets a request that was withdrawn unanswered (S-1783, review)', function () {
    Notification::fake();
    $data = app(ContactData::class);
    $send = function (): void {
        $this->actingAs($this->controller)->post("/signoffs/{$this->report->id}/send", ['recipients' => ['bea@customer.test']])->assertSessionHasNoErrors();
        app(TenantContext::class)->set($this->tenant);
    };
    $send();
    // The mail and its link name the same address; a job that runs again sends nothing (S-1784).
    $delivery = SignoffDelivery::query()->sole();
    $link = SharedLink::query()->sole();
    expect($link->recipient)->toBe('bea@customer.test')->and($delivery->shared_link_id)->toBe($link->id);
    (new SendRequest($this->tenant->id, $delivery->id))->handle(app(TenantContext::class));
    expect(SharedLink::query()->count())->toBe(1);
    Notification::assertCount(1);
    // Open: the customer can still answer through the link.
    $data->forget('bea@customer.test', $this->controller);
    expect(SignoffDelivery::query()->count())->toBe(1)->and($link->fresh()->recipient)->toBe('bea@customer.test')->and($link->fresh()->revoked_at)->toBeNull();
    // Answered through it: proof, also what was said.
    $event = SignoffEvent::query()->create([...SignoffEvent::query()->firstOrFail()->replicate()->only((new SignoffEvent)->getFillable()), 'kind' => 'commented', 'user_id' => null, 'shared_link_id' => $link->id, 'name' => 'Bea Buyer', 'comment' => 'Please split it', 'occurred_at' => now()]);
    $this->actingAs($this->controller)->delete("/signoffs/{$this->report->id}")->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $data->forget('bea@customer.test', $this->controller);
    expect(SignoffDelivery::query()->count())->toBe(1)->and($link->fresh()->recipient)->toBe('bea@customer.test');
    // Withdrawn before anybody answered: nothing is left of it.
    DB::table('signoff_events')->where('id', $event->id)->delete();
    $data->forget('bea@customer.test', $this->controller);
    expect(SignoffDelivery::query()->count())->toBe(0)->and($link->fresh()->recipient)->toBeNull();
});

it('can be withdrawn without a license, on the page and by an app, but not asked for', function () {
    $this->post("/signoffs/{$this->report->id}/link")->assertSessionHasNoErrors();
    DB::table('instance_licenses')->update(['is_active' => false]);
    app()->forgetScopedInstances();
    $this->post("/signoffs/{$this->report->id}/link")->assertForbidden();
    $this->delete("/signoffs/{$this->report->id}")->assertRedirect();
    expect(SharedLink::query()->whereNull('revoked_at')->count())->toBe(0);
    // The same for an app.
    DB::table('instance_licenses')->update(['is_active' => true]);
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->sole(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    $this->post("/signoffs/{$this->report->id}/link")->assertSessionHasNoErrors();
    DB::table('instance_licenses')->update(['is_active' => false]);
    app()->forgetScopedInstances();
    Sanctum::actingAs($this->controller, ['signoff:read', 'signoff:write']);
    $this->postJson("/api/v1/signoffs/{$this->report->id}/link")->assertForbidden();
    $this->deleteJson("/api/v1/signoffs/{$this->report->id}")->assertOk()->assertExactJson(['withdrawn' => true]);
});
