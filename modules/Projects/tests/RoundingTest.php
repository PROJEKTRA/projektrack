<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Projects\Contracts\ProjectStarter;
use Modules\Projects\Domain\ClientRounding;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackage;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timesheets;

/*
 * S-1836: rounding and the minimum for the company, a client or a contract; the nearest rule counts.
 */

beforeEach(function () {
    $this->travelTo('2026-11-20 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('timesheets');
    app()->forgetScopedInstances();
    $this->admin = roUser('admin');
    $this->controller = roUser('controller');
    $this->employee = roUser('employee');
    $this->muster = roClient('Muster GmbH');
    $this->other = roClient('Other GmbH');
});

function roUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

function roClient(string $name): Company
{
    return app(Companies::class)->create([
        'company' => ['name' => $name, 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '1000', 'country_code' => 'DE'],
    ], test()->controller);
}

/** A package in a project of its own; the contract is made only with values given. @param array<string, int|null>|null $contract */
function roPackage(Company $client, ?array $contract = null): WorkPackage
{
    $n = Project::query()->count() + 1;
    $project = Project::query()->create(['number' => "P-0000{$n}", 'name' => "Project {$n}", 'company_id' => $client->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => test()->employee->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    $id = $contract === null ? null : Contract::query()->create(['project_id' => $project->id, 'number' => "SOW-{$n}", 'contract_type' => 'time_and_material', 'status' => 'active', ...$contract])->id;

    return app(WorkBreakdown::class)->add($project, ['name' => 'Consulting', 'billable' => true, 'contract_id' => $id], null);
}

function roSubmit(WorkPackage $package, int $minutes, string $date = '2026-11-18'): TimeEntry
{
    $entry = app(Timesheets::class)->book(test()->employee, $package->id, $date, $minutes, 'Analysis') ?? throw new LogicException('Not booked.');
    app(Timesheets::class)->submitWeek(test()->employee, $date);

    return $entry->refresh();
}

function roBilled(WorkPackage $package, int $minutes, string $date = '2026-11-18'): int
{
    $entry = roSubmit($package, $minutes, $date);
    app(Timesheets::class)->approve(test()->controller, [$entry->id]);

    return $entry->refresh()->billable_minutes;
}

function roCompany(int $rounding, int $minimum = 0): void
{
    app(Settings::class)->save('projects', ['rounding_minutes' => $rounding, 'minimum_minutes' => $minimum], test()->admin);
}

function roRule(Company $client, ?int $rounding, ?int $minimum = null): void
{
    test()->actingAs(test()->controller)->put("/projects/rounding/{$client->id}", ['rounding_minutes' => $rounding, 'minimum_minutes' => $minimum])->assertRedirect()->assertSessionHasNoErrors();
}

it('bills by the nearest rule: contract, client, company', function () {
    roCompany(15);
    roRule($this->muster, 30);

    expect(roBilled(roPackage($this->other), 35))->toBe(45)
        ->and(roBilled(roPackage($this->other, []), 35))->toBe(45)
        ->and(roBilled(roPackage($this->muster), 35))->toBe(60)
        ->and(roBilled(roPackage($this->muster, []), 35))->toBe(60)
        ->and(roBilled(roPackage($this->muster, ['rounding_minutes' => 6]), 35))->toBe(36);
});

it('takes rounding and the minimum each from its own level', function () {
    roCompany(15, 60);
    roRule($this->muster, null, 0);

    // The step of the company, no minimum for the client.
    expect(roBilled(roPackage($this->muster), 20))->toBe(30)
        // The minimum of the contract with the step of the company.
        ->and(roBilled(roPackage($this->muster, ['minimum_minutes' => 40]), 20))->toBe(45)
        ->and(roBilled(roPackage($this->other), 20))->toBe(60)
        // A contract that says "every minute" is not "as the client".
        ->and(roBilled(roPackage($this->other, ['rounding_minutes' => 1, 'minimum_minutes' => 0]), 20))->toBe(20);
});

it('counts every minute as before while nobody set a rule', function () {
    expect(roBilled(roPackage($this->other), 7))->toBe(7)
        ->and(roBilled(roPackage($this->other, []), 7))->toBe(7);
});

it('never touches time that is not billable', function () {
    roCompany(15, 60);
    $package = roPackage($this->other);
    $package->update(['billable' => false]);

    expect(roBilled($package, 20))->toBe(0);
});

it('keeps approved time and its rule when a rule changes later', function () {
    roCompany(15);
    $package = roPackage($this->muster);
    expect(roBilled($package, 35))->toBe(45);

    roRule($this->muster, 60);
    roCompany(30);
    // More on the same day: 35 + 5 minutes stay at the frozen step of 15, so nothing is added.
    expect(roBilled($package, 5))->toBe(0)
        ->and((int) TimeEntry::query()->sum('billable_minutes'))->toBe(45)
        // A correction follows the frozen rule too.
        ->and(app(Timesheets::class)->correct($this->controller, TimeEntry::query()->orderBy('created_at')->orderBy('id')->firstOrFail(), 50, 'Forgot some')->billable_minutes)->toBe(15)
        // Another day takes the rule of today.
        ->and(roBilled($package, 35, '2026-11-19'))->toBe(60);
});

it('shows the approver the time by the rule that counts now', function () {
    $entry = roSubmit(roPackage($this->muster), 35);
    $free = roPackage($this->other);
    $free->update(['billable' => false]);
    $unbilled = roSubmit($free, 35);
    expect($entry->billable_minutes)->toBe(35);
    roRule($this->muster, 30);
    roCompany(15);

    $this->actingAs($this->controller)->get('/timesheets/approvals')->assertInertia(fn (AssertableInertia $page) => $page->component('Timesheets::Approvals', false)
        ->where('entries', fn ($entries) => collect($entries)->pluck('billable_minutes', 'id')->all() === [$entry->id => 60, $unbilled->id => 0] || collect($entries)->pluck('billable_minutes', 'id')->sortKeys()->all() === collect([$entry->id => 60, $unbilled->id => 0])->sortKeys()->all()));
    app(Timesheets::class)->approve($this->controller, [$entry->id]);
    expect($entry->refresh()->billable_minutes)->toBe(60);

    // More handed in for a day that is approved already: only the difference by the frozen rule.
    $more = roSubmit(WorkPackage::query()->findOrFail($entry->work_package_id), 30);
    roRule($this->muster, 6);
    $this->get('/timesheets/approvals')->assertInertia(fn (AssertableInertia $page) => $page->where('entries', fn ($entries) => collect($entries)->pluck('billable_minutes', 'id')[$more->id] === 30));
});

it('counts the minimum once for two entries that wait for the same work', function () {
    roCompany(1, 60);
    $package = roPackage($this->other);
    $first = roSubmit($package, 20);
    $second = roSubmit($package, 20);
    expect($second->id)->not->toBe($first->id);
    $this->actingAs($this->controller)->get('/timesheets/approvals')->assertInertia(fn (AssertableInertia $page) => $page->where('entries', fn ($entries) => collect($entries)->sum('billable_minutes') === 60));
    app(Timesheets::class)->approve($this->controller, [$first->id, $second->id]);
    expect((int) TimeEntry::query()->sum('billable_minutes'))->toBe(60);
});

it('keeps time without a contract that was approved before there were rules', function () {
    $package = roPackage($this->other);
    expect(roBilled($package, 35))->toBe(35);
    // Approved before the rule was kept with it.
    DB::table('time_entries')->update(['billable' => null, 'rounding_minutes' => null, 'minimum_minutes' => null]);
    roCompany(15, 60);
    expect(app(Timesheets::class)->correct($this->controller, TimeEntry::query()->firstOrFail(), 30, 'Less')->billable_minutes)->toBe(-5);
});

it('asks no more of the database for many waiting entries than for few', function () {
    roCompany(15);
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        test()->actingAs(test()->controller)->get('/timesheets/approvals')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    roSubmit(roPackage($this->muster), 35);
    $count();
    $few = $count();
    foreach (range(1, 5) as $i) {
        roSubmit(roPackage($this->muster, []), 35);
        roSubmit(roPackage($this->other), 35, '2026-11-17');
    }
    // Rights are read for each project, the rules once for all.
    expect($count())->toBeLessThanOrEqual($few + 11);
});

it('makes a new contract as the client and keeps what one from before says', function () {
    roCompany(15);
    roRule($this->muster, 30, 45);
    $project = roPackage($this->muster)->project_id;
    $old = Contract::query()->create(['project_id' => $project, 'number' => 'OLD-1', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    $values = ['contract_type' => 'time_and_material', 'status' => 'active'];
    $url = "/projects/{$project}/contracts";

    $this->actingAs($this->admin)->post($url, [...$values, 'number' => 'NEW-1', 'rounding_minutes' => '', 'minimum_minutes' => ''])->assertRedirect()->assertSessionHasNoErrors();
    $this->post($url, [...$values, 'number' => 'NEW-2', 'rounding_minutes' => 7])->assertSessionHasErrors('rounding_minutes');
    $new = Contract::query()->where('number', 'NEW-1')->sole();
    expect($new->rounding_minutes)->toBeNull()->and($new->minimum_minutes)->toBeNull();
    $this->withoutExceptionHandling()->get("/projects/{$project}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('project.client_rounding', ['rounding' => 30, 'minimum' => 45])
        ->where('project.contracts.0.rounding_minutes', null)->where('project.contracts.1.rounding_minutes', 1));

    // Only for who makes contracts.
    $role = Role::query()->create(['key' => 'ro_views', 'name' => 'Views'])->refresh();
    app(RoleManager::class)->grant($role, ['projects.view']);
    $viewer = User::factory()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($viewer, $role);
    $this->actingAs($viewer)->get("/projects/{$project}")->assertInertia(fn (AssertableInertia $page) => $page->where('project.client_rounding', null));
    $this->actingAs($this->admin);

    // Not sent stays, sent empty goes back to the client.
    $this->put("{$url}/{$old->id}", [...$values, 'number' => 'OLD-1'])->assertRedirect()->assertSessionHasNoErrors();
    expect($old->refresh()->rounding_minutes)->toBe(1)->and($old->minimum_minutes)->toBe(0);
    $this->put("{$url}/{$old->id}", [...$values, 'number' => 'OLD-1', 'rounding_minutes' => null, 'minimum_minutes' => 10])->assertRedirect()->assertSessionHasNoErrors();
    expect($old->refresh()->rounding_minutes)->toBeNull()->and($old->minimum_minutes)->toBe(10);
});

it('starts a project of a quote with a contract as the client', function () {
    $made = app(ProjectStarter::class)->start(['name' => 'From a quote', 'company_id' => $this->muster->id, 'currency' => 'EUR', 'billing_model' => 'time_and_material', 'start_date' => '2026-11-20', 'budget_minutes' => 600, 'budget_minor' => null, 'contract_number' => 'QU-1'], [], $this->controller);
    $contract = Contract::query()->where('project_id', $made['id'])->sole();

    expect($contract->rounding_minutes)->toBeNull()->and($contract->minimum_minutes)->toBeNull();
});

it('sets the rule of a client on the page of the client, only for who manages all contracts', function () {
    roCompany(15);
    $this->actingAs($this->controller)->get("/crm/companies/{$this->muster->id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('rounding', ['rounding_minutes' => null, 'minimum_minutes' => null, 'company' => ['rounding' => 15, 'minimum' => 0], 'steps' => [1, 5, 6, 10, 15, 30, 60], 'url' => "/projects/rounding/{$this->muster->id}"]));
    roRule($this->muster, 30);
    roRule($this->muster, 30);
    $entry = AuditEntry::query()->where('action', 'projects.rounding.changed')->sole();
    expect($entry->contextData())->toEqual(['company_id' => $this->muster->id, 'changes' => ['rounding_minutes' => ['from' => null, 'to' => 30]]]);
    $this->put("/projects/rounding/{$this->muster->id}", ['rounding_minutes' => 7, 'minimum_minutes' => 481])->assertSessionHasErrors(['rounding_minutes', 'minimum_minutes']);
    $this->put("/projects/rounding/{$this->muster->id}", ['rounding_minutes' => 15])->assertSessionHasErrors('minimum_minutes');
    // Back to the company: no row is kept.
    roRule($this->muster, null);
    expect(ClientRounding::query()->count())->toBe(0)->and(AuditEntry::query()->where('action', 'projects.rounding.changed')->count())->toBe(2);

    $lead = roUser('project_lead');
    $may = $lead->can('projects.contracts.manage');
    $this->flushSession();
    $this->actingAs($this->employee)->put("/projects/rounding/{$this->muster->id}", ['rounding_minutes' => 5, 'minimum_minutes' => null])->assertForbidden();
    expect($may)->toBeFalse();
});

it('reads and sets the rules over the API', function () {
    $token = fn (User $user, array $scopes): string => app(ApiTokens::class)->create($user, 't', $scopes, 30)['secret'];
    $as = function (string $secret): mixed {
        app('auth')->forgetGuards();

        return $this->withToken($secret);
    };
    $all = $token($this->admin, ['projects:read', 'projects:write', 'core:admin']);
    $url = '/api/v1/projects/rounding';

    $as($all)->getJson($url)->assertOk()->assertExactJson(['rounding_minutes' => 1, 'minimum_minutes' => 0]);
    $as($all)->putJson($url, ['rounding_minutes' => 15, 'minimum_minutes' => 30])->assertOk()->assertExactJson(['rounding_minutes' => 15, 'minimum_minutes' => 30]);
    $as($all)->putJson($url, ['rounding_minutes' => 7])->assertUnprocessable()->assertJsonValidationErrors('rounding_minutes');
    $as($all)->putJson($url, ['minimum_minutes' => 0])->assertOk()->assertExactJson(['rounding_minutes' => 15, 'minimum_minutes' => 0]);
    $as($all)->putJson("{$url}/{$this->muster->id}", ['rounding_minutes' => null, 'minimum_minutes' => 20])->assertOk()
        ->assertExactJson(['rounding_minutes' => null, 'minimum_minutes' => 20, 'counts' => ['rounding_minutes' => 15, 'minimum_minutes' => 20]]);
    $as($all)->getJson("{$url}/{$this->muster->id}")->assertOk()->assertJsonPath('counts.minimum_minutes', 20);
    $as($all)->getJson("{$url}/01ARZ3NDEKTSV4RRFFQ69G5FAV")->assertNotFound();
    expect(AuditEntry::query()->where('action', 'settings.changed')->count())->toBe(2);

    // A token without the scope for the company, and one for reading only.
    $as($token($this->admin, ['projects:read', 'projects:write']))->putJson($url, ['rounding_minutes' => 5])->assertForbidden();
    $as($token($this->admin, ['projects:read']))->putJson("{$url}/{$this->muster->id}", ['rounding_minutes' => 5, 'minimum_minutes' => null])->assertForbidden();
});
