<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\ApiToken;
use App\Models\AppNotification;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Modules\Absences\Domain\AbsenceRequest;
use Modules\Absences\Domain\Allowance;
use Modules\Absences\Domain\PayStatus;
use Modules\Absences\Domain\TimeAdjustment;
use Modules\Absences\Domain\UserRegion;
use Modules\Absences\Domain\WorkingTime;
use Modules\Ai\Domain\AiRequest;
use Modules\Automation\Domain\Rule;
use Modules\AutomationPro\Domain\Approval;
use Modules\AutomationPro\Domain\Vote;
use Modules\Crm\Domain\Company;
use Modules\Expenses\Domain\Expense;
use Modules\Expenses\Domain\ExpensePayment;
use Modules\Expenses\Domain\PayeeAccount;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkPackage;
use Modules\Rates\Domain\JobRole;
use Modules\Rates\Domain\RateRule;
use Modules\Rates\Domain\UserJobRole;
use Modules\Timesheets\Domain\RecurringBooking;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timer;
use Modules\Work\Domain\IssueComment;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTime;
use Modules\Work\Domain\IssueTypes;
use Modules\Work\Domain\IssueWatcher;
use Modules\Work\Domain\WorkFilter;

/*
 * S-1765: everything about a person as one file. S-1766: a person who left is
 * made anonymous; what the law or the accounts need stays without the name.
 */

beforeEach(function () {
    Notification::fake();
    $this->travelTo('2026-12-28 09:00:00');
    foreach (['projects', 'timesheets', 'work', 'absences', 'expenses'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    $this->admin = User::factory()->withTwoFactor()->create(['name' => 'Emir Admin', 'locale' => 'en']);
    app(RoleManager::class)->assign($this->admin, Role::query()->where('key', 'admin')->firstOrFail());
    $this->amra = User::factory()->withTwoFactor()->create(['name' => 'Amra Hodžić', 'email' => 'amra@example.test', 'locale' => 'bs']);
    app(RoleManager::class)->assign($this->amra, Role::query()->where('key', 'employee')->firstOrFail());

    $company = Company::query()->create(['number' => 'C-1', 'name' => 'Beispiel GmbH', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'BAM', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $project = Project::query()->create(['number' => 'P-1', 'name' => 'Website', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'BAM']);
    $package = WorkPackage::query()->create(['project_id' => $project->id, 'wbs_code' => '1', 'path' => '0001', 'sort_order' => 1, 'name' => 'Design', 'status' => 'open', 'billable' => true]);
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $this->amra->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    $this->entry = TimeEntry::query()->create(['user_id' => $this->amra->id, 'project_id' => $project->id, 'work_package_id' => $package->id, 'work_date' => '2026-12-01', 'duration_minutes' => 90, 'billable_minutes' => 90, 'description' => 'Drafted the start page', 'status' => 'approved', 'approved_by' => $this->admin->id, 'approved_at' => now()]);
    RecurringBooking::query()->create(['user_id' => $this->amra->id, 'work_package_id' => $package->id, 'weekdays' => 1, 'minutes' => 15, 'description' => 'Stand-up', 'valid_from' => '2026-01-01']);
    $this->absence = AbsenceRequest::query()->create(['user_id' => $this->amra->id, 'type' => 'vacation', 'start_date' => '2026-12-14', 'end_date' => '2026-12-14', 'half_start' => false, 'half_end' => false, 'halves' => 2, 'status' => 'approved', 'note' => 'Wedding of my sister', 'decided_by' => $this->admin->id, 'decided_at' => now(), 'decision_note' => 'Enjoy']);
    $this->expense = Expense::query()->create(['user_id' => $this->amra->id, 'project_id' => $project->id, 'type' => 'other', 'spent_on' => '2026-12-02', 'description' => 'Train to Sarajevo', 'amount_minor' => 2340, 'tax_minor' => 340, 'currency' => 'BAM', 'rebillable' => false, 'status' => 'approved', 'approved_at' => now()]);
    ExpensePayment::query()->create(['expense_id' => $this->expense->id, 'paid_back_on' => '2026-12-05', 'paid_by' => $this->admin->id, 'reference' => 'Batch 7']);
    PayeeAccount::query()->create(['user_id' => $this->amra->id, 'holder' => 'Amra Hodžić', 'iban_enc' => Crypt::encryptString('BA391290079401028494')]);
    $type = app(IssueTypes::class)->all()[0];
    $this->issue = app(Issues::class)->create($project->id, ['issue_type_id' => $type->id, 'title' => 'New start page'], [], $this->admin);
    $this->comment = IssueComment::query()->create(['issue_id' => $this->issue->id, 'author_id' => $this->amra->id, 'body' => 'The colours are ready']);
    AppNotification::query()->create(['user_id' => $this->admin->id, 'type' => 'x', 'data' => ['message' => 'core:audit.title', 'args' => ['name' => 'Amra Hodžić']]]);
    app(ApiTokens::class)->create($this->amra, 'My script', ['projects:read'], 30);
});

function peopleAdmin(): void
{
    test()->actingAs(test()->admin)->withSession(['auth.password_confirmed_at' => now()->timestamp]);
}

/** @return array<string, mixed> file name => content */
function personFile(string $bytes): array
{
    $path = (string) tempnam(sys_get_temp_dir(), 'person');
    file_put_contents($path, $bytes);
    $zip = new ZipArchive;
    $zip->open($path);
    $files = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $files[(string) $zip->getNameIndex($i)] = json_decode((string) $zip->getFromIndex($i), true, flags: JSON_THROW_ON_ERROR);
    }
    $zip->close();
    unlink($path);

    return $files;
}

it('gives everything about a person as one file, without secrets and without other people (S-1765)', function () {
    // Data of a module that is switched off is still stored, so it is still in the file.
    app(TenantModules::class)->disable('expenses');
    peopleAdmin();
    $answer = $this->post("/admin/users/{$this->amra->id}/data")->assertOk()->assertHeader('Content-Type', 'application/zip');
    $files = personFile((string) $answer->getContent());

    expect(array_keys($files))->toContain('account.json', 'timesheets.json', 'absences.json', 'expenses.json', 'work.json', 'projects.json')
        ->and($files['account.json']['account'][0])->toMatchArray(['name' => 'Amra Hodžić', 'email' => 'amra@example.test'])
        ->and($files['account.json']['api_tokens'][0]['name'])->toBe('My script')
        ->and($files['timesheets.json']['time'][0])->toMatchArray(['day' => '2026-12-01', 'minutes' => 90, 'project' => 'P-1 Website', 'work_package' => '1 Design', 'text' => 'Drafted the start page'])
        ->and($files['absences.json']['absences'][0])->toMatchArray(['kind' => 'vacation', 'from' => '2026-12-14', 'note' => 'Wedding of my sister', 'answer' => 'Enjoy'])
        ->and($files['expenses.json']['expenses'][0])->toMatchArray(['amount' => '23.40', 'currency' => 'BAM', 'paid_back_on' => '2026-12-05'])
        ->and($files['expenses.json']['bank_account'][0]['iban'])->toBe('BA391290079401028494')
        ->and($files['work.json']['comments'][0]['text'])->toBe('The colours are ready')
        ->and($files['projects.json']['projects'][0]['project'])->toBe('P-1 Website');

    $all = json_encode($files, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    expect($all)->not->toContain('Emir Admin')->not->toContain($this->admin->id)
        ->not->toContain((string) $this->amra->password)->not->toContain((string) $this->amra->two_factor_secret)
        ->not->toContain(ApiToken::query()->firstOrFail()->token);

    $audit = AuditEntry::query()->where('action', 'privacy.exported')->sole();
    expect($audit->actor_id)->toBe($this->admin->id)->and($audit->subject_id)->toBe($this->amra->id)->and($audit->context)->not->toContain('Amra');
});

it('has also the smaller records of a person in the file, and forgets what tells about them (S-1765, S-1766)', function () {
    $id = $this->amra->id;
    foreach ([Allowance::class => ['year' => 2026, 'halves' => 41, 'carried_halves' => 3], WorkingTime::class => ['valid_from' => '2026-01-01', 'minutes' => [480, 480, 480, 480, 480, 0, 0]],
        TimeAdjustment::class => ['day' => '2026-03-01', 'minutes' => 60, 'reason' => 'Care of a parent', 'created_by' => $this->admin->id], UserRegion::class => ['region' => 'BA-BIH'], PayStatus::class => ['valid_from' => '2026-01-01', 'status' => 'exempt', 'rule' => 'x'],
        Timer::class => ['work_package_id' => $this->entry->work_package_id, 'description' => 'Runs', 'started_at' => now()], IssueTime::class => ['issue_id' => $this->issue->id, 'work_date' => '2026-12-03', 'minutes' => 20, 'note' => 'Contrast', 'time_entry_id' => $this->entry->id],
        IssueWatcher::class => ['issue_id' => $this->issue->id, 'watching' => true], UserJobRole::class => ['job_role_id' => JobRole::query()->create(['name' => 'Designer'])->id, 'valid_from' => '2026-01-01'],
        AiRequest::class => ['use_case' => 'x', 'provider' => 'p', 'model' => 'm', 'categories' => ['texts'], 'status' => 'done', 'input_hash' => str_repeat('a', 64), 'tokens_in' => 1, 'tokens_out' => 1, 'cost_micro' => 0]] as $model => $row) {
        $model::query()->create(['user_id' => $id, ...$row]);
    }
    WorkFilter::query()->create(['owner_id' => $id, 'name' => 'Mine', 'query' => '', 'shared' => false]);
    WorkFilter::query()->create(['owner_id' => $id, 'name' => 'Team', 'query' => '', 'shared' => true]);
    RateRule::query()->create(['kind' => 'cost', 'scope' => 'user', 'scope_id' => $id, 'rate' => '20', 'currency' => 'BAM', 'valid_from' => '2026-01-01']);
    Rule::query()->create(['name' => 'Remind me', 'owner_id' => $id, 'enabled' => true, 'trigger' => 'work.issue_created']);
    Vote::query()->create(['user_id' => $id, 'approved' => true, 'comment' => 'Fine', 'decided_at' => now(), 'approval_id' => Approval::query()->create(['subject' => 'Holiday sale', 'asked_by' => $this->admin->id, 'everybody' => false, 'status' => 'approved', 'due_at' => now()])->id]);

    peopleAdmin();
    $files = personFile((string) $this->post("/admin/users/{$id}/data")->assertOk()->getContent());
    expect($files['absences.json']['vacation_per_year'][0])->toEqual(['year' => 2026, 'days' => 20.5, 'days_from_the_year_before' => 1.5])
        ->and($files['absences.json']['changes_of_overtime'][0]['reason'])->toBe('Care of a parent')
        ->and($files['absences.json']['region_of_holidays'][0]['region'])->toBe('BA-BIH')
        ->and($files['absences.json']['pay_status'][0]['status'])->toBe('exempt')
        ->and($files['absences.json']['working_time'][0]['minutes_monday_to_sunday'])->toHaveCount(7)
        ->and($files['timesheets.json']['running_timer'][0])->toMatchArray(['work_package' => '1 Design', 'text' => 'Runs'])
        ->and($files['timesheets.json']['recurring'][0]['text'])->toBe('Stand-up')
        ->and($files['work.json']['time'][0])->toMatchArray(['minutes' => 20, 'text' => 'Contrast'])
        ->and(array_column($files['work.json']['filters'], 'name'))->toBe(['Mine', 'Team'])
        ->and($files['rates.json']['job_roles'][0]['role'])->toBe('Designer')
        ->and($files['rates.json']['rates'][0])->toMatchArray(['kind' => 'cost', 'currency' => 'BAM'])
        ->and($files['ai.json']['calls'][0]['kinds_of_data'])->toBe(['texts'])
        ->and($files['automation.json']['rules'][0]['name'])->toBe('Remind me')
        ->and($files['approvals.json']['answers'][0]['text'])->toBe('Fine')
        ->and($files)->toHaveKey('signoff.json');

    $this->amra->forceFill(['deactivated_at' => now()])->save();
    $this->post("/admin/users/{$id}/anonymize", ['name' => 'Amra Hodžić'])->assertSessionHasNoErrors();
    expect(Timer::query()->count() + PayStatus::query()->count() + UserRegion::query()->count() + IssueWatcher::query()->where('user_id', $id)->count())->toBe(0)
        ->and(TimeAdjustment::query()->sole()->reason)->toBe('-')
        ->and(WorkFilter::query()->pluck('name')->all())->toBe(['Team'])
        // What the accounts rest on stays.
        ->and(Allowance::query()->count() + WorkingTime::query()->count() + RateRule::query()->where('scope', 'user')->count() + UserJobRole::query()->count())->toBe(4);
});

it('gives the data only with the right and never of another company (S-1765)', function () {
    $lead = User::factory()->withTwoFactor()->create();
    app(RoleManager::class)->assign($lead, Role::query()->where('key', 'controller')->firstOrFail());
    $this->actingAs($lead)->withSession(['auth.password_confirmed_at' => now()->timestamp]);
    $this->get("/admin/users/{$this->amra->id}/data")->assertForbidden();
    $this->post("/admin/users/{$this->amra->id}/data")->assertForbidden();
    $this->post("/admin/users/{$this->amra->id}/anonymize", ['name' => 'Amra Hodžić'])->assertForbidden();

    $other = app(TenantContext::class)->run(Tenant::factory()->create(), fn (): string => User::factory()->create()->id);
    peopleAdmin();
    $this->get("/admin/users/{$other}/data")->assertNotFound();
    $this->post("/admin/users/{$other}/data")->assertNotFound();
    $this->post("/admin/users/{$other}/anonymize", ['name' => 'x'])->assertNotFound();
});

it('makes a person who left anonymous and keeps the accounts (S-1766)', function () {
    $this->amra->forceFill(['deactivated_at' => now()])->save();
    peopleAdmin();
    $this->get("/admin/users/{$this->amra->id}/data")->assertInertia(fn (AssertableInertia $p) => $p->component('admin/PersonData')->where('person.name', 'Amra Hodžić')->where('state', 'ready')->where('open', []));
    $this->post("/admin/users/{$this->amra->id}/anonymize", ['name' => 'Somebody else'])->assertSessionHasErrors('name');
    expect($this->amra->refresh()->name)->toBe('Amra Hodžić');

    $this->post("/admin/users/{$this->amra->id}/anonymize", ['name' => 'amra hodžić '])->assertSessionHasNoErrors()->assertRedirect('/admin/users');

    $this->amra->refresh();
    expect($this->amra->name)->toBe('Bivša osoba 1')
        ->and($this->amra->email)->not->toContain('amra')
        ->and($this->amra->two_factor_secret)->toBeNull()
        ->and($this->amra->locale)->toBeNull()
        ->and($this->amra->roles()->count())->toBe(0)
        ->and(ApiToken::query()->count())->toBe(0)
        ->and(PayeeAccount::query()->count())->toBe(0)
        ->and(RecurringBooking::query()->count())->toBe(0)
        ->and($this->absence->refresh()->note)->toBeNull()
        ->and($this->absence->decision_note)->toBeNull()
        // The accounts of the company stay.
        ->and($this->entry->refresh()->duration_minutes)->toBe(90)
        ->and($this->entry->user_id)->toBe($this->amra->id)
        ->and($this->expense->refresh()->amount_minor)->toBe(2340)
        ->and($this->comment->refresh()->body)->toBe('The colours are ready')
        // Nothing that was told to others names the person.
        ->and(AppNotification::query()->get()->toJson(JSON_UNESCAPED_UNICODE))->not->toContain('Amra');

    $entries = AuditEntry::query()->where('action', 'privacy.anonymized')->sole();
    expect($entries->context)->not->toContain('Amra')->not->toContain('amra@');
    auth()->logout();
    $this->post(route('login.store'), ['email' => 'amra@example.test', 'password' => 'password'])->assertSessionHasErrors('email');
    $this->assertGuest();
});

it('cannot be taken back, and nobody can write to an anonymous person any more (S-1766)', function () {
    $this->amra->forceFill(['deactivated_at' => now()])->save();
    peopleAdmin();
    $this->post("/admin/users/{$this->amra->id}/anonymize", ['name' => 'Amra Hodžić'])->assertSessionHasNoErrors();
    $this->post("/admin/users/{$this->amra->id}/reactivate")->assertForbidden();
    $this->put("/admin/users/{$this->amra->id}", ['name' => 'Amra', 'email' => 'amra@example.test', 'roles' => []])->assertForbidden();
    $this->post("/admin/users/{$this->amra->id}/anonymize", ['name' => 'Bivša osoba 1'])->assertForbidden();
    $this->get("/admin/users/{$this->amra->id}/data")->assertInertia(fn (AssertableInertia $p) => $p->where('state', 'anonymous'));
    $this->get('/admin/users')->assertInertia(fn (AssertableInertia $p) => $p->where('users.data', fn ($rows): bool => collect($rows)->firstWhere('id', $this->amra->id)['anonymous'] === true));

    // The next one gets the next number.
    $next = User::factory()->create(['name' => 'Second Person']);
    $next->forceFill(['deactivated_at' => now()])->save();
    $this->post("/admin/users/{$next->id}/anonymize", ['name' => 'Second Person'])->assertSessionHasNoErrors();
    expect($next->refresh()->name)->toBe('Bivša osoba 2');
});

it('refuses while something is open, and for who still works here (S-1766)', function () {
    peopleAdmin();
    $this->get("/admin/users/{$this->amra->id}/data")->assertInertia(fn (AssertableInertia $p) => $p->where('state', 'active'));
    $this->post("/admin/users/{$this->amra->id}/anonymize", ['name' => 'Amra Hodžić'])->assertSessionHasErrors('name');
    // Not oneself, too.
    $this->post("/admin/users/{$this->admin->id}/anonymize", ['name' => 'Emir Admin'])->assertForbidden();

    $this->amra->forceFill(['deactivated_at' => now()])->save();
    // Past the model, which refuses to change approved time.
    TimeEntry::query()->whereKey($this->entry->id)->toBase()->update(['status' => 'submitted']);
    ExpensePayment::query()->delete();
    $this->absence->update(['status' => 'requested']);
    $this->get("/admin/users/{$this->amra->id}/data")->assertInertia(fn (AssertableInertia $p) => $p->where('state', 'open')->has('open', 3));
    $this->post("/admin/users/{$this->amra->id}/anonymize", ['name' => 'Amra Hodžić'])->assertSessionHasErrors('name');
    expect($this->amra->refresh()->name)->toBe('Amra Hodžić');
});

it('does both over the API with the scope and the right (S-1765, S-1766)', function () {
    $secret = app(ApiTokens::class)->create($this->admin, 'privacy', ['core:admin'], 30)['secret'];
    $answer = $this->withToken($secret)->get("/api/v1/users/{$this->amra->id}/data")->assertOk();
    expect(personFile((string) $answer->getContent()))->toHaveKey('account.json');
    $this->postJson("/api/v1/users/{$this->amra->id}/anonymize", ['name' => 'Amra Hodžić'])->assertUnprocessable();
    $this->amra->forceFill(['deactivated_at' => now()])->save();
    $this->postJson("/api/v1/users/{$this->amra->id}/anonymize", ['name' => 'Amra Hodžić'])->assertOk()->assertExactJson(['id' => $this->amra->id, 'name' => 'Bivša osoba 1']);

    auth()->forgetGuards();
    $read = app(ApiTokens::class)->create($this->admin, 'other', ['projects:read'], 30)['secret'];
    $this->withToken($read)->getJson("/api/v1/users/{$this->amra->id}/data")->assertForbidden();
});

/*
 * A new table that belongs to a person must be thought of: either the file of the person has it,
 * or it only says who did something (the name goes with the account).
 */
it('knows every table that names a person (S-1765)', function () {
    $exported = ['absence_allowances', 'absence_pay_statuses', 'absence_regions', 'absence_requests', 'absence_time_adjustments', 'absence_working_times',
        'ai_requests', 'audit_log', 'automation_rules', 'expense_payee_accounts', 'expenses', 'files', 'issue_comments', 'issue_times', 'issues', 'notification_preferences', 'notifications',
        'project_job_roles', 'project_members', 'recurring_bookings', 'sessions', 'shared_links', 'signoff_events', 'time_entries', 'timers', 'user_identities', 'user_job_roles', 'user_roles',
        'work_filters', 'work_package_assignees', 'automation_approval_votes'];
    // Follow from an exported row, or hold nothing but the id.
    $follows = ['absence_approvers', 'absence_days', 'captured_times', 'data_reset_grants', 'issue_events', 'issue_watchers', 'oauth_grants', 'work_filter_tiles', 'automation_runs', 'work_packages',
        // Who did a step of an order; the audit log of the person has it.
        'license_order_events'];

    $unknown = [];
    foreach (Schema::getTables() as $table) {
        foreach (Schema::getColumnListing($table['name']) as $column) {
            if (in_array($column, ['user_id', 'actor_id', 'owner_id', 'author_id', 'reporter_id', 'assignee_id', 'deputy_id', 'approver_id', 'person_id', 'employee_id'], true)
                && ! in_array($table['name'], [...$exported, ...$follows, 'addresses'], true)) {
                $unknown[] = "{$table['name']}.{$column}";
            }
        }
    }
    expect($unknown)->toBe([]);
});
