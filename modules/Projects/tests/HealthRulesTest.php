<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Projects\Domain\HealthRule;
use Modules\Projects\Domain\HealthRules;
use Modules\Projects\Domain\Milestone;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\StatusReport;
use Tests\Support\WebsiteExample;

/*
 * S-1921: when a project is amber or red, with the example "Website" of 200 hours and 20,000.00 on 31.3.2027.
 */

beforeEach(function () {
    $this->site = new WebsiteExample($this->tenant);
    $this->amra = WebsiteExample::person('admin', 'Amra');
    app(RoleManager::class)->grant(Role::query()->where('key', 'admin')->firstOrFail(), ['rates.view_sales', 'rates.view_cost', 'invoices.view']);
    WebsiteExample::fresh();
});

/** @param list<array{0: string, 1: string, 2?: int, 3?: int}> $rules */
function hrSet(array $rules, ?Project $project = null, ?User $by = null): void
{
    app(HealthRules::class)->save($project, array_map(fn (array $r): array => ['rule' => $r[0], 'mode' => $r[1], 'amber' => $r[2] ?? null, 'red' => $r[3] ?? null], $rules), $by ?? test()->amra);
}

/** @return array{health: string, reasons: list<array<string, mixed>>, unknown: list<string>} the light with these booked minutes */
function hrLight(int $minutes = 0, ?Project $project = null, ?User $by = null): array
{
    WebsiteExample::fresh();
    $project ??= test()->site->project;

    return app(HealthRules::class)->lights([$project->refresh()], [$project->id => $minutes], $by ?? test()->site->lejla)[$project->id];
}

function hrMilestone(string $name, string $due): Milestone
{
    return Milestone::query()->create(['project_id' => test()->site->project->id, 'name' => $name, 'due_date' => $due, 'status' => 'open']);
}

it('keeps the light of before until somebody sets a rule', function () {
    $this->site->project->update(['amber_percent' => 80]);
    expect(array_map(fn (int $minutes): string => hrLight($minutes)['health'], [6_240, 9_599, 9_600, 12_000, 12_001]))->toBe(['green', 'green', 'amber', 'amber', 'red'])
        ->and(hrLight(9_600)['reasons'])->toBe([['rule' => 'hours', 'percent' => 80, 'limit' => 80, 'side' => 'from']])
        // Both are 100 percent when rounded; the limit says which side.
        ->and([hrLight(12_000)['reasons'][0], hrLight(12_001)['reasons'][0]])->toBe([['rule' => 'hours', 'percent' => 100, 'limit' => 80, 'side' => 'from'], ['rule' => 'hours', 'percent' => 100, 'limit' => 100, 'side' => 'above']])
        ->and(HealthRule::query()->exists())->toBeFalse();
    // A rule for something else leaves the hours as they were.
    hrSet([['milestones', 'on', 5, 10]]);
    expect(hrLight(9_600)['health'])->toBe('amber');
});

it('lets the worst rule count and names it with the page of the project', function () {
    hrSet([['milestones', 'on', 3, 10]]);
    hrMilestone('Go-live', '2027-03-27');
    expect(hrLight()['health'])->toBe('amber')->and(hrLight()['reasons'])->toBe([['rule' => 'milestones', 'name' => 'Go-live', 'days' => 4]]);
    $page = $this->actingAs($this->site->lejla)->get("/projects/{$this->site->project->id}")->assertOk();
    expect($page->inertiaProps('project.health'))->toBe('amber')->and($page->inertiaProps('project.health_reasons'))->toBe([['rule' => 'milestones', 'name' => 'Go-live', 'days' => 4]]);
    // Red of the hours is worse than amber of the milestone.
    expect(hrLight(12_060))->toMatchArray(['health' => 'red', 'reasons' => [['rule' => 'hours', 'percent' => 101, 'limit' => 100, 'side' => 'above']]]);
    // A closed project waits for nothing.
    $this->site->project->update(['status' => 'closed']);
    expect(hrLight()['health'])->toBe('green');
});

it('counts money, margin and late packages exactly at their limits', function () {
    $this->site->worked();
    // 100:00 for the customer at 100.00 of 20,000.00; cost 4,160.00 and 300.00 bought leave 55 percent.
    hrSet([['budget', 'on', 50, 90]]);
    expect(hrLight())->toMatchArray(['health' => 'amber', 'reasons' => [['rule' => 'budget', 'percent' => 50, 'limit' => 50, 'side' => 'from']]]);
    hrSet([['budget', 'on', 51, 90], ['margin', 'on', 56, 55]]);
    expect(hrLight())->toMatchArray(['health' => 'amber', 'reasons' => [['rule' => 'margin', 'percent' => 55, 'limit' => 56, 'side' => 'below']]]);
    hrSet([['margin', 'on', 60, 56]]);
    expect(hrLight()['health'])->toBe('red');
    hrSet([['margin', 'off'], ['packages', 'on', 1, 19]]);
    // Design should have ended on 12.3. and is still open.
    expect(hrLight())->toMatchArray(['health' => 'red', 'reasons' => [['rule' => 'packages', 'name' => 'Design', 'days' => 19]]]);
});

it('counts no rule on the margin while an entry has no cost, and says so', function () {
    $this->site->worked();
    $this->site->project->update(['budget_minutes' => null]);
    $entry = $this->site->time($this->site->launch, '2027-03-24', 60);
    DB::table('time_entry_valuations')->where('time_entry_id', $entry->id)->where('kind', 'cost')->delete();
    hrSet([['margin', 'on', 90, 80]]);
    expect(hrLight())->toMatchArray(['health' => 'green', 'reasons' => [], 'unknown' => ['margin']]);
});

it('counts the known part of the money when it is already too much, and still says that something is missing', function () {
    $this->site->project->update(['budget_minutes' => null]);
    hrSet([['budget', 'on', 80, 100]]);
    // No rate was in force yet on this day.
    $this->site->time($this->site->design, '2025-12-30', 60);
    foreach (range(1, 5) as $day) {
        $this->site->time($this->site->design, "2027-03-0{$day}", 600);
    }
    // 50:00 are 5,000.00 of 20,000.00: nobody knows yet whether that is all.
    expect(hrLight())->toMatchArray(['health' => 'green', 'reasons' => [], 'unknown' => ['budget']]);
    foreach (range(6, 21) as $day) {
        $this->site->time($this->site->build, sprintf('2027-03-%02d', $day), 600);
    }
    // 210:00 are 21,000.00.
    expect(hrLight())->toBe(['health' => 'red', 'reasons' => [['rule' => 'budget', 'percent' => 105, 'at_least' => true, 'limit' => 100, 'side' => 'above']], 'unknown' => ['budget']]);
});

it('says that there is no income yet instead of something missing', function () {
    // 10:00 for nobody to pay cost 400.00.
    $this->site->time($this->site->design, '2027-03-01', 600, billable: false);
    hrSet([['margin', 'on', 20, 10]]);
    expect(hrLight())->toBe(['health' => 'green', 'reasons' => [], 'unknown' => ['no_income']]);
    // Who may not see the margin does not hear of it.
    app(RoleManager::class)->grantInProject(ProjectRole::query()->where('key', 'project_lead')->firstOrFail(), ['projects.view', 'projects.budget.view']);
    expect(hrLight(by: $this->site->selma)['unknown'])->toBe([]);
});

it('says in the list, the portfolio and to the author of a report what is not counted', function () {
    $this->site->worked();
    $this->site->project->update(['budget_minutes' => null]);
    $entry = $this->site->time($this->site->launch, '2027-03-24', 60);
    DB::table('time_entry_valuations')->where('time_entry_id', $entry->id)->where('kind', 'cost')->delete();
    hrSet([['margin', 'on', 20, 10]]);
    WebsiteExample::fresh();
    $this->actingAs($this->site->lejla);
    expect($this->get('/projects')->assertOk()->inertiaProps('projects.data.0.health_unknown') ?? $this->get('/projects')->inertiaProps('projects.0.health_unknown'))->toBe(['margin'])
        ->and($this->get('/projects/portfolio')->assertOk()->inertiaProps('groups.0.rows.0.health_unknown'))->toBe(['margin'])
        ->and($this->get("/projects/{$this->site->project->id}/status-reports")->assertOk()->inertiaProps('light'))->toBe(['by_rules' => true, 'unknown' => ['margin']]);
});

it('does not tell who may not see the budget that other rules decide the light of a report', function () {
    app(RoleManager::class)->grantInProject(ProjectRole::query()->where('key', 'project_lead')->firstOrFail(), ['projects.view', 'projects.reports.manage']);
    hrSet([['margin', 'on', 20, 10]]);
    $url = "/projects/{$this->site->project->id}/status-reports";
    $this->actingAs($this->site->lejla)->post($url, ['period_from' => '2027-03-01', 'period_to' => '2027-03-31'])->assertSessionHasNoErrors();
    expect($this->get($url)->inertiaProps('reports.0.figures'))->toHaveKey('health_by_rules');
    WebsiteExample::fresh();
    $page = $this->actingAs($this->site->selma)->get($url)->assertOk();
    expect($page->inertiaProps('reports.0.figures'))->not->toHaveKey('health_by_rules')->not->toHaveKey('health')->and($page->inertiaProps('light'))->toBeNull();
});

it('lets nobody measure the value of the time by moving the budget of money', function () {
    app(RoleManager::class)->grantInProject(ProjectRole::query()->where('key', 'project_lead')->firstOrFail(), ['projects.view', 'projects.manage', 'projects.budget.view']);
    $project = $this->site->project;
    $change = function (int $minor) use ($project) {
        WebsiteExample::fresh();

        return $this->actingAs($this->site->selma)->put("/projects/{$project->id}", ['name' => 'Website', 'company_id' => $project->company_id, 'billing_model' => 'time_and_material', 'currency' => 'BAM', 'budget_minutes' => 12_000, 'budget_minor' => $minor]);
    };
    // While no rule counts it, a lead with the budget sets it as before.
    $change(1_900_000)->assertSessionHasNoErrors()->assertRedirect();
    hrSet([['budget', 'on', 80, 100]]);
    $change(1_000_000)->assertForbidden();
    $change(1_900_000)->assertSessionHasNoErrors()->assertRedirect();
    // The locked dialog leaves the field out: the budget stays.
    $this->put("/projects/{$project->id}", ['name' => 'Website 2', 'company_id' => $project->company_id, 'billing_model' => 'time_and_material', 'currency' => 'BAM', 'budget_minutes' => 12_000])->assertSessionHasNoErrors()->assertRedirect();
    expect($project->refresh()->name)->toBe('Website 2');
    expect($project->refresh()->budget_minor)->toBe(1_900_000)
        ->and($this->get("/projects/{$project->id}")->inertiaProps('form.can.budget_locked'))->toBeTrue();
    // Who sees the values anyway may, and a token only with rates:read.
    $input = ['name' => 'Website', 'company_id' => $project->company_id, 'billing_model' => 'time_and_material', 'currency' => 'BAM', 'budget_minor' => 1_000_000];
    WebsiteExample::api($this->site->lejla, ['projects:read', 'projects:write']);
    $this->putJson("/api/v1/projects/{$project->id}", $input)->assertForbidden();
    WebsiteExample::api($this->site->lejla, ['projects:read', 'projects:write', 'rates:read']);
    $this->putJson("/api/v1/projects/{$project->id}", $input)->assertSuccessful();
});

it('asks a token for its scopes also in the rules of the company', function () {
    hrSet([['margin', 'on', 20, 10], ['budget', 'on', 80, 100]]);
    WebsiteExample::api($this->amra, ['projects:read', 'core:admin']);
    $rules = array_column($this->getJson('/api/v1/projects/health-rules')->assertOk()->json('rules'), null, 'rule');
    expect($rules['margin'])->toMatchArray(['may' => false, 'amber' => null])->and($rules['budget']['may'])->toBeFalse()->and($rules['milestones']['may'])->toBeTrue();
    $this->putJson('/api/v1/projects/health-rules', ['rules' => [['rule' => 'margin', 'mode' => 'on', 'amber' => 60, 'red' => 50]]])->assertForbidden();
    WebsiteExample::api($this->amra, ['projects:read', 'core:admin', 'rates:read', 'invoices:read']);
    $this->putJson('/api/v1/projects/health-rules', ['rules' => [['rule' => 'margin', 'mode' => 'on', 'amber' => 60, 'red' => 50]]])->assertOk();
});

it('sets another rule for one project alone and keeps the old and the new limit', function () {
    app(RoleManager::class)->grantInProject(ProjectRole::query()->where('key', 'project_lead')->firstOrFail(), ['projects.view', 'projects.manage', 'projects.budget.view']);
    $other = $this->site->project('P-00002', 'Shop', ['budget_minutes' => 12_000]);
    WebsiteExample::fresh();
    hrSet([['hours', 'on', 80, 100]]);
    $this->actingAs($this->site->selma)->put("/projects/{$this->site->project->id}/health-rules", ['rules' => [['rule' => 'hours', 'mode' => 'on', 'amber' => 90, 'red' => 110]]])->assertSessionHasNoErrors()->assertRedirect("/projects/{$this->site->project->id}/health-rules");
    expect([hrLight(10_000)['health'], hrLight(10_800)['health'], hrLight(12_100)['health'], hrLight(10_000, $other)['health']])->toBe(['green', 'amber', 'amber', 'amber']);
    $entry = AuditEntry::query()->where('action', 'projects.health_rules.changed')->orderByDesc('seq')->firstOrFail();
    expect($entry->subject_id)->toBe($this->site->project->id)->and($entry->contextData()['changes'])->toEqual(['hours' => ['from' => ['mode' => 'inherit', 'amber' => null, 'red' => null], 'to' => ['mode' => 'on', 'amber' => 90, 'red' => 110]]]);
    // As the company again.
    hrSet([['hours', 'inherit']], $this->site->project);
    expect(hrLight(10_000)['health'])->toBe('amber')->and(HealthRule::query()->where('project_id', $this->site->project->id)->exists())->toBeFalse();
});

it('hides the reason, the limits and the change of a rule from who may not see its figures', function () {
    app(RoleManager::class)->grantInProject(ProjectRole::query()->where('key', 'project_lead')->firstOrFail(), ['projects.view', 'projects.manage', 'projects.budget.view']);
    $this->site->worked();
    hrSet([['margin', 'on', 90, 80], ['milestones', 'on', 1, 5]]);
    hrMilestone('Go-live', '2027-03-20');
    WebsiteExample::fresh();
    expect(hrLight(by: $this->site->selma))->toMatchArray(['health' => 'red', 'reasons' => [['rule' => null], ['rule' => 'milestones', 'name' => 'Go-live', 'days' => 11]], 'unknown' => []]);
    $url = "/projects/{$this->site->project->id}/health-rules";
    $rules = array_column($this->actingAs($this->site->selma)->get($url)->assertOk()->inertiaProps('rules'), null, 'rule');
    expect($rules['margin'])->toMatchArray(['may' => false, 'mode' => null, 'amber' => null, 'red' => null, 'inherited' => null])->and($rules['milestones'])->toMatchArray(['may' => true, 'mode' => 'inherit', 'inherited' => ['amber' => 1, 'red' => 5]]);
    // Moving the limit would tell the margin.
    $this->put($url, ['rules' => [['rule' => 'margin', 'mode' => 'on', 'amber' => 60, 'red' => 50]]])->assertForbidden();
    // A token without rates sees no more than that, and who sees no budget sees no light.
    WebsiteExample::api($this->site->lejla, ['projects:read']);
    expect($this->getJson("/api/v1/projects/{$this->site->project->id}")->assertOk()->json('health_reasons.0'))->toBe(['rule' => null]);
    $this->actingAs($this->site->emir)->get($url)->assertForbidden();
});

it('refuses limits where red comes before amber', function (string $rule, int $amber, int $red) {
    $this->actingAs($this->amra)->put('/projects/health-rules', ['rules' => [['rule' => $rule, 'mode' => 'on', 'amber' => $amber, 'red' => $red]]])->assertSessionHasErrors(['rules.0.red' => __('projects:health_rules.order')]);
    expect(HealthRule::query()->exists())->toBeFalse();
})->with([['hours', 80, 70], ['margin', 10, 20]]);

it('keeps the light of an approved report, and a rule stays in its company', function () {
    $this->actingAs($this->site->lejla)->post("/projects/{$this->site->project->id}/status-reports", ['period_from' => '2027-03-01', 'period_to' => '2027-03-31'])->assertSessionHasNoErrors();
    $report = StatusReport::query()->sole();
    $this->post("/projects/{$this->site->project->id}/status-reports/{$report->id}/approve")->assertSessionHasNoErrors();
    hrMilestone('Go-live', '2027-03-01');
    hrSet([['milestones', 'on', 3, 10]]);
    expect(hrLight()['health'])->toBe('red')->and($report->refresh()->health)->toBe('green')->and($report->figures['health'] ?? null)->toBe('green');

    $other = Tenant::factory()->create();
    expect(app(TenantContext::class)->run($other, fn (): int => HealthRule::query()->count()))->toBe(0);
    $foreign = app(TenantContext::class)->run($other, fn (): string => Project::query()->withoutGlobalScopes()->whereKey($this->site->project->id)->value('tenant_id'));
    expect($foreign)->toBe($this->tenant->id);
});

it('gives the rules over the API: the company to its settings, a project to who manages it', function () {
    WebsiteExample::api($this->amra, ['projects:read', 'core:admin']);
    $this->putJson('/api/v1/projects/health-rules', ['rules' => [['rule' => 'milestones', 'mode' => 'on', 'amber' => 3, 'red' => 10]]])->assertOk();
    expect(array_column($this->getJson('/api/v1/projects/health-rules')->assertOk()->json('rules'), null, 'rule')['milestones'])->toMatchArray(['mode' => 'on', 'amber' => 3, 'red' => 10]);
    WebsiteExample::api($this->site->selma, ['projects:read', 'projects:write', 'core:admin']);
    $this->getJson('/api/v1/projects/health-rules')->assertForbidden();
    $this->putJson("/api/v1/projects/{$this->site->project->id}/health-rules", ['rules' => [['rule' => 'milestones', 'mode' => 'off']]])->assertOk();
    expect(HealthRule::query()->where('project_id', $this->site->project->id)->sole()->amber)->toBeNull();
    WebsiteExample::api($this->site->lejla, ['projects:read']);
    $this->getJson('/api/v1/projects/01ARZ3NDEKTSV4RRFFQ69G5FAV/health-rules')->assertNotFound();
});
