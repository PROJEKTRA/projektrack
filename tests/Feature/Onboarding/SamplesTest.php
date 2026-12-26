<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Automation\Happened;
use App\Dashboard\Dashboard;
use App\DataReset\DataAreas;
use App\Documents\NumberSequence;
use App\I18n\TenantLanguages;
use App\Models\AppNotification;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectCheck;
use Modules\Projects\Domain\WorkPackage;
use Modules\Rates\Domain\RateRule;
use Modules\Timesheets\Domain\Timesheets;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTypes;

/*
 * S-1798: sample data for an empty company, and its removal.
 */

beforeEach(function () {
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantContext::class)->set($this->tenant);
    app(TenantModules::class)->enable('work');
    app(TenantModules::class)->enable('timesheets');
    // The kinds of tasks and their workflows come with the first look at the module, not with a sample.
    app(IssueTypes::class)->all();
    $this->admin = sampleUser('admin');
    $this->actingAs($this->admin);
});

function sampleUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user->fresh();
}

/** @return array<string, int> rows of every table of the company, without what records that something happened */
function sampleRows(): array
{
    $counts = [];
    foreach (app(DataAreas::class)->all() as $area) {
        foreach ($area['tables'] as $table) {
            $counts[$table] = DB::table($table)->where('tenant_id', app(TenantContext::class)->id())->count();
        }
    }

    return $counts;
}

it('makes three clients, two projects with packages and fifteen tasks, marked, and tells nobody', function () {
    Mail::fake();
    Notification::fake();
    Queue::fake();
    $before = sampleRows();
    $this->get('/setup')->assertInertia(fn (AssertableInertia $p) => $p->where('samples', ['offered' => true, 'names' => []]));
    $this->post('/setup/samples')->assertRedirect('/setup')->assertSessionHasNoErrors();

    $after = sampleRows();
    $changed = array_keys(array_filter($after, fn (int $n, string $table): bool => $n !== $before[$table], ARRAY_FILTER_USE_BOTH));
    // Nothing else appeared: no people, hours, reports, quotes, invoices, rates or amounts.
    expect($changed)->toEqualCanonicalizing(['addresses', 'companies', 'company_tax_profiles', 'contacts', 'issue_events', 'issues', 'project_checks', 'project_members', 'projects', 'sample_records', 'work_packages', 'work_projects'])
        ->and([Company::query()->count(), Project::query()->count(), WorkPackage::query()->count(), Issue::query()->count()])->toBe([3, 2, 6, 15])
        ->and(NumberSequence::query()->count())->toBe(0)
        ->and(Project::query()->whereNotNull('budget_minor')->orWhereNotNull('budget_minutes')->count())->toBe(0)
        ->and(Issue::query()->distinct()->pluck('status_category')->sort()->values()->all())->toBe(['done', 'in_progress', 'todo'])
        ->and(AppNotification::query()->count())->toBe(0);
    foreach ([...Company::query()->pluck('name'), ...Project::query()->pluck('name')] as $name) {
        expect($name)->toEndWith(__('core:samples.mark', ['name' => ''], app(TenantLanguages::class)->official()));
    }
    expect(DB::table('contacts')->pluck('email_normalized')->every(fn (string $mail): bool => str_ends_with($mail, '.example')))->toBeTrue();
    Mail::assertNothingOutgoing();
    Notification::assertNothingSent();
    Queue::assertNothingPushed();

    $this->get('/setup')->assertInertia(fn (AssertableInertia $p) => $p->where('samples.offered', false)->has('samples.names', 5));
    // A second time there is something already.
    $this->post('/setup/samples')->assertSessionHasErrors('samples');
    // The pages work with it.
    $project = Project::query()->firstOrFail();
    $this->get("/projects/{$project->id}")->assertOk();
    $this->get("/tasks/projects/{$project->id}/board")->assertOk();
});

it('leaves the steps of the first client and project open', function () {
    $done = fn (): array => array_column(app(Dashboard::class)->steps(), 'done', 'label');
    $before = $done();
    $this->post('/setup/samples')->assertSessionHasNoErrors();
    expect($done())->toBe($before);
    sampleOwnClient();
    expect($done()['crm:dashboard.step'])->toBeTrue();
});

it('starts no rule with a sample', function () {
    Event::fake([Happened::class]);
    $this->post('/setup/samples')->assertSessionHasNoErrors();
    Event::assertNotDispatched(Happened::class);
});

it('removes every sample and nothing else, and numbers start again', function () {
    $before = sampleRows();
    $this->post('/setup/samples');
    // Tried out: a task changed, one rewritten and put into the bin.
    $tasks = Issue::query()->orderBy('no')->get();
    app(Issues::class)->change($tasks[4]->id, ['priority' => 'low'], ['tried'], null, $this->admin);
    app(Issues::class)->change($tasks[5]->id, ['title' => 'Another title'], null, null, $this->admin);
    app(Issues::class)->delete($tasks[5]->id, $this->admin);

    $this->delete('/setup/samples')->assertRedirect('/setup')->assertSessionHasNoErrors();
    expect(session('inertia.flash_data')['samplesInUse'] ?? null)->toBeNull();
    $after = sampleRows();
    unset($after['labels'], $before['labels']);
    expect($after)->toBe($before);

    $entry = fn (string $action): AuditEntry => AuditEntry::query()->where('action', $action)->sole();
    expect($entry('samples.made')->actor_id)->toBe($this->admin->id)->and($entry('samples.removed')->contextData()['counts'])->toEqual(['companies' => 3, 'contacts' => 3, 'projects' => 2, 'work_packages' => 6, 'issues' => 15]);

    $company = sampleOwnClient();
    expect($company->number)->toBe('C-00001');
    // With a client of its own nothing is offered any more.
    $this->get('/setup')->assertInertia(fn (AssertableInertia $p) => $p->where('samples', ['offered' => false, 'names' => []]));
});

function sampleOwnClient(string $name = 'Own Client'): Company
{
    return app(Companies::class)->create([
        'company' => ['name' => $name, 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE'], 'address' => ['line1' => 'A 1', 'city' => 'B', 'postal_code' => '1', 'country_code' => 'DE'],
    ], test()->admin);
}

it('keeps a client made beside the samples, with its number', function () {
    $this->post('/setup/samples');
    $own = sampleOwnClient();
    $this->delete('/setup/samples')->assertSessionHasNoErrors();

    expect(Company::query()->pluck('number', 'name')->all())->toBe(['Own Client' => 'C-00004'])->and($own->number)->toBe('C-00004');
});

it('removes nothing while something of the company hangs on a sample, and says what', function (Closure $hang, array $areas, int $renamed) {
    $this->post('/setup/samples');
    $hang();
    $rows = sampleRows();
    $this->delete('/setup/samples')->assertRedirect('/setup');
    $answer = session('inertia.flash_data')['samplesInUse'];

    expect((array) $answer['areas'])->toBe($areas)->and($answer['renamed'])->toHaveCount($renamed)
        ->and(sampleRows())->toBe($rows)->and(AuditEntry::query()->where('action', 'samples.removed')->exists())->toBeFalse();
})->with([
    'booked hours' => [fn () => app(Timesheets::class)->book(test()->admin, WorkPackage::query()->firstOrFail()->id, now()->toDateString(), 60, 'Real work'), ['time' => 1], 0],
    'an own task' => [fn () => app(Issues::class)->create(Project::query()->firstOrFail()->id, ['title' => 'Real', 'issue_type_id' => Issue::query()->firstOrFail()->issue_type_id], [], test()->admin), ['projects' => 1], 0],
    'an own contact' => [fn () => Company::query()->firstOrFail()->contacts()->create(['last_name' => 'Real', 'email_normalized' => 'real@example.test', 'invoice_recipient' => false]), ['customers' => 1], 0],
    'an own project of a sample client' => [fn () => Project::query()->create(['number' => 'P-00009', 'name' => 'Real', 'company_id' => Company::query()->firstOrFail()->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']), ['projects' => 1], 0],
    'a real person in place of the invented contact' => [fn () => Company::query()->firstOrFail()->contacts()->firstOrFail()->update(['first_name' => 'Real', 'last_name' => 'Person', 'email_normalized' => 'real@example.test']), [], 1],
    'an own rate of a sample client' => [fn () => RateRule::query()->create(['kind' => 'sales', 'scope' => 'company', 'scope_id' => Company::query()->firstOrFail()->id, 'rate' => '90', 'currency' => 'EUR', 'valid_from' => '2026-01-01']), ['rates' => 1], 0],
    'a rewritten task' => [fn () => app(Issues::class)->change(Issue::query()->firstOrFail()->id, ['title' => 'Our own task'], null, null, test()->admin), [], 1],
    'a task with a description' => [fn () => app(Issues::class)->change(Issue::query()->firstOrFail()->id, ['description' => 'What we agreed'], null, null, test()->admin), [], 1],
    'a point of one\'s own at the start of a project' => [fn () => ProjectCheck::query()->firstOrFail()->update(['text' => 'Our own point']), [], 1],
    'a renamed package' => [fn () => WorkPackage::query()->firstOrFail()->update(['name' => 'Our own package']), [], 1],
    'a sample made one\'s own' => [fn () => Company::query()->firstOrFail()->update(['name' => 'Real Client']), [], 1],
]);

it('is for who sets the company up, and works over the API', function () {
    $this->actingAs(sampleUser('project_lead'))->post('/setup/samples')->assertForbidden();
    $this->delete('/setup/samples')->assertForbidden();
    auth()->logout();

    $secret = app(ApiTokens::class)->create($this->admin, 'setup', ['core:admin'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($secret)->postJson('/api/v1/samples')->assertCreated()->assertJsonPath('offered', false)->assertJsonCount(5, 'names');
    sampleOwnClient();
    Project::query()->firstOrFail()->update(['name' => 'Real']);
    $this->deleteJson('/api/v1/samples')->assertConflict()->assertJsonPath('renamed', ['Real']);
    Project::query()->where('name', 'Real')->update(['name' => DB::table('sample_records')->where('kind', 'projects')->orderBy('id')->value('name')]);
    $this->deleteJson('/api/v1/samples')->assertOk()->assertExactJson(['offered' => false, 'names' => []]);
});

it('gives nobody more in the sample projects than they may do otherwise (security review)', function () {
    $role = Role::query()->create(['key' => 'setup_only', 'name' => 'Setup only'])->refresh();
    app(RoleManager::class)->grant($role, ['core.settings.manage'], $this->admin);
    $person = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($person, $role);
    auth()->logout();
    $this->flushSession()->actingAs($person->fresh())->get('/setup')->assertInertia(fn (AssertableInertia $p) => $p->where('samples.offered', false));
    $this->post('/setup/samples')->assertSessionHasErrors('samples');
    expect(Project::query()->count())->toBe(0);
});

it('locks the samples before it looks what hangs on them', function () {
    $this->post('/setup/samples');
    DB::enableQueryLog();
    $this->delete('/setup/samples')->assertSessionHasNoErrors();
    $at = fn (string $pattern): int => (int) array_find_key(DB::getQueryLog(), fn (array $q): bool => preg_match($pattern, $q['query']) === 1);
    expect($at('/^select ["`]id["`] from ["`]issues["`] where ["`]tenant_id["`]/'))->toBeGreaterThan(0)->toBeLessThan($at('/count.* from ["`]issue_comments["`]/'));
});
