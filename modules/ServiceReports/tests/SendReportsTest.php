<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Audit\CanonicalJson;
use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\PlanLimit;
use App\Tenancy\TenantContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\Contact;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackage;
use Modules\Rates\Domain\Rates;
use Modules\ServiceReports\Domain\QueuedReports;
use Modules\ServiceReports\Domain\ReportDeliveries;
use Modules\ServiceReports\Domain\ReportDelivery;
use Modules\ServiceReports\Domain\ReportMail;
use Modules\ServiceReports\Domain\ReportMails;
use Modules\ServiceReports\Domain\Reports;
use Modules\ServiceReports\Domain\SendReports;
use Modules\ServiceReports\Domain\ServiceReport;
use Modules\ServiceReports\Domain\ServiceReportFile;
use Modules\Timesheets\Domain\Timesheets;

/*
 * S-1837: the approved reports of a period go to the contacts of each
 * customer, one mail for each customer and address.
 */

beforeEach(function () {
    $this->travelTo('2026-07-01 09:00:00');
    $this->tenant->update(['base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    foreach (['rates', 'service_reports'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    Storage::fake('local');
    Notification::fake();
    config(['queue.default' => 'sync']);
    $this->controller = smUser('controller');
    $this->emir = smUser('employee');
    $this->muster = smCompany('Muster GmbH', 'en', ['anna@muster.test' => true, 'bruno@muster.test' => false]);
    $this->else = smCompany('Else d.o.o.', 'bs', ['ema@else.test' => false]);
    app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', $this->controller);
    [$this->one, $this->two, $this->three] = [smProject('P-1', $this->muster), smProject('P-2', $this->muster), smProject('P-3', $this->else)];
    $this->actingAs($this->controller);
});

function smUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

/** @param array<string, bool> $contacts address => gets invoices */
function smCompany(string $name, string $locale, array $contacts): Company
{
    $company = Company::query()->create(['number' => 'C-'.Str::random(5), 'name' => $name, 'kind' => 'customer', 'status' => 'active', 'document_locale' => $locale, 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    foreach ($contacts as $address => $invoices) {
        Contact::query()->create(['company_id' => $company->id, 'first_name' => 'X', 'last_name' => 'Y', 'email' => $address, 'email_normalized' => $address, 'invoice_recipient' => $invoices]);
    }

    return $company;
}

function smProject(string $number, Company $company): Project
{
    $project = Project::query()->create(['number' => $number, 'name' => "Work {$number}", 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    app(WorkBreakdown::class)->add($project, ['name' => 'Consulting', 'billable' => true], null);
    smJoin(test()->emir, $project);

    return $project;
}

function smJoin(User $user, Project $project, string $role = 'project_member'): void
{
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', $role)->firstOrFail()->id]);
    app(Permissions::class)->flush();
    app(RoleManager::class)->refreshUserType($user);
    app()->forgetScopedInstances();
}

/** A report of June with one hour in it, approved unless told otherwise. */
function smReport(Project $project, bool $amounts = false, bool $approve = true): ServiceReport
{
    $entry = app(Timesheets::class)->book(test()->emir, WorkPackage::query()->where('project_id', $project->id)->firstOrFail()->id, '2026-06-0'.(1 + (int) substr($project->number, -1)), 60, 'Work');
    app(Timesheets::class)->submitWeek(test()->emir, '2026-06-02');
    app(Timesheets::class)->approve(test()->controller, [(string) $entry?->id]);
    $report = app(Reports::class)->generate($project->id, '2026-06-01', '2026-06-30', $amounts, test()->controller);
    if ($approve) {
        app(Reports::class)->approve($report, test()->controller);
    }

    return $report->refresh();
}

/** @return array{customers: list<array<string, mixed>>, left_out: list<array<string, string>>} */
function smPlan(?User $as = null): array
{
    app()->forgetScopedInstances();

    return test()->actingAs($as ?? test()->controller)->getJson('/service-reports/mails?period_from=2026-06-01&period_to=2026-06-30')->assertOk()->json();
}

/**
 * @param  list<ServiceReport>  $reports
 * @param  list<string>  $to
 */
function smSend(Company $company, array $reports, array $to, ?User $as = null): TestResponse
{
    app()->forgetScopedInstances();

    return test()->actingAs($as ?? test()->controller)->from('/service-reports')->post('/service-reports/send', ['mails' => [['company_id' => $company->id, 'recipients' => $to, 'report_ids' => array_map(fn (ServiceReport $r): string => $r->id, $reports)]]]);
}

/** @return array<string, MailMessage> by address */
function smMails(): array
{
    $mails = [];
    Notification::assertSentOnDemand(ReportMail::class, function (ReportMail $mail, array $channels, AnonymousNotifiable $to) use (&$mails): bool {
        $mails[$to->routes['mail']] = $mail->toMail($to);

        return true;
    });

    return $mails;
}

it('shows each approved report with its customer and the contacts, and sends nothing', function () {
    [$a, $b] = [smReport($this->one), smReport($this->two, amounts: true)];
    $c = smReport($this->three);

    $plan = smPlan();
    expect(array_column($plan['customers'], 'name'))->toBe(['Else d.o.o.', 'Muster GmbH'])->and($plan['left_out'])->toBe([])
        // The only contact there is, and who gets the invoices.
        ->and($plan['customers'][0]['chosen'])->toBe(['ema@else.test'])->and($plan['customers'][1]['chosen'])->toBe(['anna@muster.test'])
        ->and($plan['customers'][1]['contacts'])->toBe(['anna@muster.test', 'bruno@muster.test'])
        ->and(array_column($plan['customers'][1]['reports'], 'label'))->toBe([$a->number, $b->number])
        ->and(array_column($plan['customers'][1]['reports'], 'with_amounts'))->toBe([false, true])
        ->and(array_column($plan['customers'][1]['reports'], 'chosen'))->toBe([true, true])
        ->and($plan['customers'][0]['reports'][0]['id'])->toBe($c->id);
    Notification::assertNothingSent();
    expect(ReportDelivery::query()->count())->toBe(0);
});

it('sends one mail for each customer with all of its reports, in the language of its documents', function () {
    [$a, $b, $c] = [smReport($this->one), smReport($this->two), smReport($this->three)];
    app()->forgetScopedInstances();
    $this->post('/service-reports/send', ['mails' => [
        ['company_id' => $this->muster->id, 'recipients' => ['Anna@Muster.test', 'bruno@muster.test'], 'report_ids' => [$a->id, $b->id]],
        ['company_id' => $this->else->id, 'recipients' => ['ema@else.test'], 'report_ids' => [$c->id]],
    ]])->assertSessionHasNoErrors()->assertRedirect('/service-reports');

    $mails = smMails();
    expect(array_keys($mails))->toEqualCanonicalizing(['anna@muster.test', 'bruno@muster.test', 'ema@else.test']);
    $anna = $mails['anna@muster.test'];
    expect(array_column($anna->rawAttachments, 'name'))->toBe([$a->fileName('pdf'), $b->fileName('pdf')])
        ->and($anna->rawAttachments[0]['data'])->toBe(Storage::disk('local')->get(ServiceReportFile::query()->where('service_report_id', $a->id)->where('format', 'pdf')->sole()->path))
        ->and($anna->subject)->toContain('service reports')->toContain('01/06/2026')
        ->and(array_column($mails['ema@else.test']->rawAttachments, 'name'))->toBe([$c->fileName('pdf')])
        ->and($mails['ema@else.test']->subject)->toContain('servisni izvještaj');
    app(TenantContext::class)->set($this->tenant);
    expect(ReportDelivery::query()->where('status', 'sent')->count())->toBe(5)->and(ReportDelivery::query()->distinct()->count('mail_id'))->toBe(2);

    // Written down for each report, with counts and never an address.
    $audit = AuditEntry::query()->where('action', 'service_reports.sent')->get();
    expect($audit)->toHaveCount(3)->and($audit->map(fn (AuditEntry $e): mixed => $e->contextData()['recipients'])->all())->toBe([2, 2, 1])->and($audit->toJson())->not->toContain('muster.test');

    // Sent: when and to whom, and not chosen again by itself; next time the same contacts are proposed.
    $muster = smPlan()['customers'][1];
    expect($muster['reports'][0]['chosen'])->toBeFalse()->and(array_column($muster['reports'][0]['sent'], 'to'))->toBe(['anna@muster.test', 'bruno@muster.test'])
        ->and($muster['reports'][0]['sent'][0])->toMatchArray(['status' => 'sent', 'at' => '2026-07-01T09:00:00Z'])
        ->and($muster['chosen'])->toBe(['anna@muster.test', 'bruno@muster.test']);
    $this->get('/service-reports')->assertInertia(fn ($p) => $p->where('maySend', true)->where('reports.0.sent.0.status', 'sent')->etc());
});

it('names what is not sent and why', function () {
    smReport($this->one, approve: false);
    $old = smReport($this->two);
    $old->update(['outdated_at' => now()]);
    $moved = smReport($this->three);
    $inside = app(Reports::class)->across('person', $this->emir->id, '2026-06-01', '2026-06-30', false, $this->controller);
    // The project has another customer now; the report names the one before.
    $this->three->update(['company_id' => $this->muster->id]);
    $reasons = fn (): array => array_column(smPlan()['left_out'], 'reason', 'label');
    expect(array_values($reasons()))->toBe(['draft', 'outdated', 'other_customer', 'inside'])->and(smPlan()['customers'])->toBe([]);
    smSend($this->muster, [$moved], ['anna@muster.test'])->assertSessionHasErrors(['mails' => __('service_reports:errors.send_changed', ['number' => $moved->label()])]);
    smSend($this->muster, [$old], ['anna@muster.test'])->assertSessionHasErrors('mails');
    smSend($this->muster, [$inside], ['anna@muster.test'])->assertSessionHasErrors('mails');

    $this->three->update(['company_id' => $this->else->id]);
    Contact::query()->where('company_id', $this->else->id)->delete();
    expect($reasons()[$moved->number])->toBe('no_contact');
    $this->else->update(['status' => 'archived']);
    expect($reasons()[$moved->number])->toBe('inactive');
    Notification::assertNothingSent();
});

it('never gives a customer the report of another one', function () {
    [$a, $c] = [smReport($this->one), smReport($this->three)];
    smSend($this->else, [$a], ['ema@else.test'])->assertSessionHasErrors('mails');
    smSend($this->muster, [$a, $c], ['anna@muster.test'])->assertSessionHasErrors('mails');
    smSend($this->muster, [$a], ['ema@else.test'])->assertSessionHasErrors(['mails' => __('service_reports:errors.send_recipients')]);
    smSend($this->muster, [$a], ['stranger@example.test'])->assertSessionHasErrors('mails');
    Notification::assertNothingSent();
    expect(ReportDelivery::query()->count())->toBe(0);
});

it('needs the right to send in the project, and the right to amounts for a report with amounts', function () {
    [$a, $b] = [smReport($this->one), smReport($this->two, amounts: true)];
    $lead = smUser('employee');
    smJoin($lead, $this->one, 'project_lead');
    smJoin($lead, $this->two, 'project_lead');
    // A lead does not see amounts by itself, so the report with amounts is not there at all.
    expect(array_column(smPlan($lead)['customers'][0]['reports'], 'label'))->toBe([$a->number])->and(smPlan($lead)['left_out'])->toBe([]);
    smSend($this->muster, [$b], ['anna@muster.test'], $lead)->assertNotFound();
    smSend($this->muster, [$a], ['anna@muster.test'], $lead)->assertSessionHasNoErrors()->assertRedirect();
    expect(array_keys(smMails()))->toBe(['anna@muster.test']);

    app()->forgetScopedInstances();
    $this->actingAs($this->emir)->getJson('/service-reports/mails?period_from=2026-06-01&period_to=2026-06-30')->assertForbidden();
    smSend($this->muster, [$a], ['bruno@muster.test'], $this->emir)->assertForbidden();
    // Seeing reports is not sending them.
    DB::table('project_role_permissions')->where('permission_key', 'service_reports.send')->where('project_role_id', ProjectRole::query()->where('key', 'project_lead')->sole()->id)->delete();
    app()->forgetScopedInstances();
    $this->actingAs($lead)->getJson('/service-reports/mails?period_from=2026-06-01&period_to=2026-06-30')->assertForbidden();
    $this->get('/service-reports')->assertInertia(fn ($p) => $p->where('maySend', false)->where('reports.0.sent', [])->etc());
});

it('sends the others when one mail fails, and this one can be sent again', function () {
    [$a, $c] = [smReport($this->one), smReport($this->three)];
    // The stored file of one report is gone.
    Storage::disk('local')->delete(ServiceReportFile::query()->where('service_report_id', $a->id)->where('format', 'pdf')->sole()->path);
    app()->forgetScopedInstances();
    $this->post('/service-reports/send', ['mails' => [
        ['company_id' => $this->muster->id, 'recipients' => ['anna@muster.test'], 'report_ids' => [$a->id]],
        ['company_id' => $this->else->id, 'recipients' => ['ema@else.test'], 'report_ids' => [$c->id]],
    ]])->assertSessionHasNoErrors()->assertRedirect();
    expect(array_keys(smMails()))->toBe(['ema@else.test']);
    $plan = smPlan()['customers'];
    expect($plan[0]['reports'][0]['chosen'])->toBeFalse()->and($plan[1]['reports'][0])->toMatchArray(['chosen' => true])->and($plan[1]['reports'][0]['sent'][0]['status'])->toBe('failed');
    // At once, without waiting for the time between two sends.
    smSend($this->muster, [$a], ['anna@muster.test'])->assertSessionHasNoErrors();
    smSend($this->else, [$c], ['ema@else.test'])->assertSessionHasErrors('mails');
});

it('keeps to the addresses the company allows', function () {
    $a = smReport($this->one);
    app(Settings::class)->save('core', ['external_share_domains' => 'else.test'], $this->controller, only: true);
    expect(smPlan()['left_out'])->toBe([['label' => $a->number, 'project' => 'P-1 Work P-1', 'reason' => 'not_allowed']]);
    smSend($this->muster, [$a], ['anna@muster.test'])->assertSessionHasErrors('mails');
    expect(AuditEntry::query()->where('action', 'external_sharing.refused')->count())->toBe(1);
    Notification::assertNothingSent();
});

it('checks again when the mail leaves that it still may', function (Closure $change) {
    $a = smReport($this->one);
    Queue::fake();
    smSend($this->muster, [$a], ['anna@muster.test'])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $row = ReportDelivery::query()->sole();
    $change($a);
    app()->forgetScopedInstances();
    (new SendReports($this->tenant->id, [$row->id]))->handle(app(TenantContext::class));
    app(TenantContext::class)->set($this->tenant);
    expect($row->refresh()->status)->toBe('failed');
    Notification::assertNothingSent();
})->with([
    'the contact is gone' => [fn () => Contact::query()->where('email_normalized', 'anna@muster.test')->delete()],
    'the customer is archived' => [fn () => test()->muster->update(['status' => 'archived'])],
    'the time changed' => [fn (ServiceReport $r) => $r->update(['outdated_at' => now()])],
    'the sender is deactivated' => [fn () => test()->controller->forceFill(['deactivated_at' => now()])->save()],
    'the sender lost the right' => [fn () => app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->sole(), ['service_reports.send'])],
    'the policy changed' => [fn () => app(Settings::class)->save('core', ['external_share_domains' => 'else.test'], test()->controller, only: true)],
    'the content was changed behind the model' => [fn (ServiceReport $r) => DB::table('service_reports')->where('id', $r->id)->update(['snapshot' => '{}'])],
    'the contact was erased' => [fn () => app(ReportDeliveries::class)->forget('anna@muster.test')],
    'the mails of the day are used up' => [function (): void {
        app(TenantContext::class)->current()->update(['max_users' => 3]);
        app(PlanLimit::class)->countMail(PlanLimit::MAILS_A_DAY);
    }],
    'it was sent back by a restore' => [fn () => app(QueuedReports::class)->failAfterRestore()],
]);

it('refuses more than a mail holds and more than a person may send in a day', function () {
    $a = smReport($this->one);
    ServiceReportFile::query()->where('service_report_id', $a->id)->where('format', 'pdf')->toBase()->update(['size_bytes' => ReportMails::MAIL_BYTES + 1]);
    smSend($this->muster, [$a], ['anna@muster.test'])->assertSessionHasErrors(['mails' => __('service_reports:errors.send_large', ['customer' => 'Muster GmbH', 'max' => 10])]);
    ServiceReportFile::query()->where('service_report_id', $a->id)->where('format', 'pdf')->toBase()->update(['size_bytes' => 1]);
    RateLimiter::increment("service-report-mail:{$this->tenant->id}:{$this->controller->id}", 86_400, ReportMails::PER_USER_A_DAY - 1);
    smSend($this->muster, [$a], ['anna@muster.test', 'bruno@muster.test'])->assertSessionHasErrors(['mails' => __('service_reports:errors.send_a_day', ['max' => ReportMails::PER_USER_A_DAY])]);
    // What was refused does not count.
    smSend($this->muster, [$a], ['anna@muster.test'])->assertSessionHasNoErrors();
    expect(array_keys(smMails()))->toBe(['anna@muster.test']);
});

it('does not send a report again while its mail still waits, however long', function () {
    $a = smReport($this->one);
    Queue::fake();
    smSend($this->muster, [$a], ['anna@muster.test'])->assertSessionHasNoErrors();
    $this->travel(20)->minutes();
    smSend($this->muster, [$a], ['anna@muster.test'])->assertSessionHasErrors(['mails' => __('service_reports:errors.send_waiting', ['customer' => 'Muster GmbH'])]);
    Queue::assertPushed(SendReports::class, 1);
    app(TenantContext::class)->set($this->tenant);
    ReportDelivery::query()->update(['status' => 'sent']);
    smSend($this->muster, [$a], ['anna@muster.test'])->assertSessionHasNoErrors();
});

it('asks the database for its mails without naming the address', function () {
    $a = smReport($this->one);
    Queue::fake();
    smSend($this->muster, [$a], ['anna@muster.test'])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $job = new SendReports($this->tenant->id, [ReportDelivery::query()->sole()->id]);
    $asked = [];
    DB::listen(function (QueryExecuted $q) use (&$asked): void {
        if (in_array('anna@muster.test', $q->bindings, true)) {
            $asked[] = $q->sql;
        }
    });
    $job->handle(app(TenantContext::class));
    $job->failed(null);
    expect($asked)->toBe([])->and(array_keys(smMails()))->toBe(['anna@muster.test']);
});

it('takes no more reports at once than the list shows, and reads them without their content', function () {
    $mails = array_map(fn (int $n): array => ['company_id' => strtolower((string) Str::ulid()), 'recipients' => ['a@b.test'], 'report_ids' => array_map(fn (): string => strtolower((string) Str::ulid()), range(1, $n))], [50, 50, 50, 50, 50, 50, 1]);
    $this->post('/service-reports/send', ['mails' => $mails])->assertSessionHasErrors(['mails' => __('service_reports:errors.send_too_many', ['max' => ReportMails::REPORTS])]);
    $a = smReport($this->one);
    $large = [];
    DB::listen(function (QueryExecuted $q) use (&$large): void {
        if (str_contains($q->sql, '"service_reports"') && str_starts_with($q->sql, 'select *') && ! str_contains($q->sql, 'limit 1')) {
            $large[] = $q->sql;
        }
    });
    Queue::fake();
    smSend($this->muster, [$a], ['anna@muster.test'])->assertSessionHasNoErrors();
    expect($large)->toBe([]);
});

it('tells two customers with the same name apart', function (bool $sealed) {
    $a = smReport($this->one);
    if (! $sealed) {
        // Approved before the report kept who it is for.
        $content = Arr::except($a->content(), ['company_id']);
        DB::table('service_reports')->where('id', $a->id)->update(['snapshot' => $text = CanonicalJson::encode($content), 'content_hash' => hash('sha256', $text)]);
    } else {
        expect($a->content()['company_id'])->toBe($this->muster->id);
    }
    expect(smPlan()['left_out'])->toBe([]);
    $twin = smCompany('Muster GmbH', 'en', ['twin@muster.test' => true]);
    $this->one->update(['company_id' => $twin->id]);
    expect(smPlan()['customers'])->toBe([])->and(array_column(smPlan()['left_out'], 'reason'))->toBe(['other_customer']);
    smSend($twin, [$a], ['twin@muster.test'])->assertSessionHasErrors('mails');
})->with(['of now' => [true], 'of before' => [false]]);

it('checks what it is given', function (mixed $mails) {
    $this->from('/service-reports')->post('/service-reports/send', ['mails' => $mails])->assertSessionHasErrors();
    Notification::assertNothingSent();
})->with([
    'nothing' => [[]], 'no list' => ['x'], 'no report' => [[['company_id' => '01J00000000000000000000000', 'recipients' => ['a@b.test'], 'report_ids' => []]]],
    'six addresses' => [[['company_id' => '01J00000000000000000000000', 'recipients' => array_map(fn (int $n): string => "a{$n}@b.test", range(1, 6)), 'report_ids' => ['01J00000000000000000000000']]]],
    'no address' => [[['company_id' => '01J00000000000000000000000', 'recipients' => ['nobody'], 'report_ids' => ['01J00000000000000000000000']]]],
    'one customer twice' => [array_fill(0, 2, ['company_id' => '01J00000000000000000000000', 'recipients' => ['a@b.test'], 'report_ids' => ['01J00000000000000000000000']])],
]);

it('does it over the API, with what became of the mails', function () {
    $a = smReport($this->one);
    $token = fn (string ...$scopes): string => app(ApiTokens::class)->create(smUser('admin'), 't', $scopes, 30)['secret'];
    [$read, $write] = [$token('service_reports:read'), $token('service_reports:write')];
    $as = function (string $secret) {
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();

        return $this->withToken($secret);
    };
    $body = ['mails' => [['company_id' => strtoupper($this->muster->id), 'recipients' => ['anna@muster.test'], 'report_ids' => [strtoupper($a->id)]]]];
    $as($read)->getJson('/api/v1/service-reports/mails?period_from=2026-06-01&period_to=2026-06-30')->assertOk()->assertJsonPath('customers.0.reports.0.id', $a->id);
    $as($read)->postJson('/api/v1/service-reports/send', $body)->assertForbidden();
    $as($write)->postJson('/api/v1/service-reports/send', $body)->assertStatus(202)->assertExactJson(['mails' => 1]);
    $as($write)->getJson('/api/v1/service-reports/deliveries')->assertForbidden();
    $as($read)->getJson('/api/v1/service-reports/deliveries')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.number', $a->number)->assertJsonPath('data.0.recipient', 'anna@muster.test')->assertJsonPath('data.0.status', 'sent');
});

it('gives a contact what it got, forgets the address when asked and after a year', function () {
    $a = smReport($this->one);
    smSend($this->muster, [$a], ['anna@muster.test', 'bruno@muster.test'])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $kept = app(ReportDeliveries::class);
    expect($kept->export('anna@muster.test')['sent'])->toBe([['report' => $a->number, 'at' => '2026-07-01T09:00:00Z', 'status' => 'sent']]);
    $kept->forget('anna@muster.test');
    expect($kept->export('anna@muster.test')['sent'])->toBe([])->and($kept->export('bruno@muster.test')['sent'])->toHaveCount(1);
    $this->travelTo('2027-06-30 09:00:00');
    $this->artisan('projektrack:service-reports:prune')->assertSuccessful();
    app(TenantContext::class)->set($this->tenant);
    expect(ReportDelivery::query()->pluck('recipient')->all())->toContain('bruno@muster.test');
    $this->travelTo('2027-07-02 09:00:00');
    $this->artisan('projektrack:service-reports:prune')->assertSuccessful();
    app(TenantContext::class)->set($this->tenant);
    expect(ReportDelivery::query()->distinct()->pluck('recipient')->all())->toBe([ReportDelivery::ERASED])->and(app(ReportMails::class)->sentTo([$a->id])[$a->id][0]['to'])->toBe('');
});

it('reads the list of 60 reports with few queries for each', function () {
    $a = smReport($this->one);
    $row = (array) DB::table('service_reports')->where('id', $a->id)->first();
    DB::table('service_reports')->insert(array_map(fn (int $n): array => [...$row, 'id' => (string) Str::ulid(), 'number' => "SR-X-{$n}"], range(1, 59)));
    smPlan();
    DB::enableQueryLog();
    expect(smPlan()['customers'][0]['reports'])->toHaveCount(60)->and(count(DB::getQueryLog()))->toBeLessThan(110);
});

it('gives the right to send, with the update, only to the built-in roles that approve reports, and once (S-1837)', function () {
    $manager = app(RoleManager::class);
    $role = fn (string $key): Role => Role::query()->where('key', $key)->firstOrFail();
    $lead = ProjectRole::query()->where('key', 'project_lead')->firstOrFail();
    $custom = Role::query()->create(['key' => 'approver', 'name_string' => 'Approver', 'is_system' => false])->refresh();
    $manager->grant($custom, ['service_reports.approve']);
    // As before the update: nobody has it, and the controllers of this company do not approve.
    $manager->revokePermissions($role('admin'), ['service_reports.send']);
    $manager->revokePermissions($role('controller'), ['service_reports.send', 'service_reports.approve']);
    $manager->revokeInProject($lead, ['service_reports.send']);
    DB::table('tenant_upgrades')->delete();
    $has = fn (): array => [
        ...array_map(fn (Role $r): bool => DB::table('role_permissions')->where('role_id', $r->id)->where('permission_key', 'service_reports.send')->exists(), ['admin' => $role('admin'), 'controller' => $role('controller'), 'custom' => $custom]),
        'lead' => DB::table('project_role_permissions')->where('project_role_id', $lead->id)->where('permission_key', 'service_reports.send')->exists(),
    ];
    $upgrade = fn () => (require base_path('modules/ServiceReports/Database/Migrations/2027_01_18_120000_create_service_report_deliveries_table.php'))->up();
    expect($has())->toBe(['admin' => false, 'controller' => false, 'custom' => false, 'lead' => false]);

    $upgrade();
    expect($has())->toBe(['admin' => true, 'controller' => false, 'custom' => false, 'lead' => true])
        ->and(AuditEntry::query()->where('action', 'upgrade.applied')->sole()->contextData())->toMatchArray(['step' => 'service_reports.send', 'granted' => ['admin', 'project:project_lead']]);

    // What an administrator takes away afterwards stays away.
    $manager->revokePermissions($role('admin'), ['service_reports.send']);
    $upgrade();
    expect($has()['admin'])->toBeFalse();
});
