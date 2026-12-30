<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Models\ProjectRole;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Modules\Absences\Domain\WorkingTimes;
use Modules\Projects\Domain\WorkPackage;
use Modules\Rates\Domain\RateRule;
use Modules\Rates\Domain\Rates;
use Tests\Support\WebsiteExample;

/*
 * S-2045: how a figure is made and what is missing in it, with the example of E18. Money in minor units, time in minutes.
 */

beforeEach(function () {
    $this->site = new WebsiteExample($this->tenant);
    foreach ([$this->site->emir, $this->site->selma] as $person) {
        app(WorkingTimes::class)->set($person, '2026-01-01', [480, 480, 480, 480, 480, 0, 0], WebsiteExample::person('admin', 'Amra'));
    }
});

/** @return array{day: string, currency: string, figures: list<array<string, mixed>>, missing: list<array<string, mixed>>} */
function exOf(User $user): array
{
    WebsiteExample::fresh();

    return test()->actingAs($user->fresh())->get('/projects/'.test()->site->project->id)->assertOk()->inertiaProps('explained');
}

/** @param list<string> $permissions in the project only */
function exGrant(string $role, array $permissions): void
{
    app(RoleManager::class)->grantInProject(ProjectRole::query()->where('key', $role)->firstOrFail(), $permissions);
}

/** From 24.3. on no cost rate applies any more. */
function exEndCost(): void
{
    app(Rates::class)->end(RateRule::query()->where('kind', 'cost')->sole(), '2027-03-23', test()->site->lejla);
}

/** @return array<string, mixed>|null */
function exFigure(User $user, string $key): ?array
{
    return collect(exOf($user)['figures'])->firstWhere('key', $key);
}

it('says how the margin is made: income less cost of time less bought', function () {
    $this->site->worked();
    $margin = exFigure($this->site->lejla, 'margin');
    // 10,000.00 less 4,160.00 less 300.00 is 5,540.00.
    expect($margin)->toMatchArray(['state' => 'known', 'value' => 554_000, 'lacks' => []])
        ->and(collect($margin['parts'])->map(fn (array $p): array => [$p['key'], $p['sign'], $p['value']])->all())->toBe([['income', 1, 1_000_000], ['cost_of_time', -1, 416_000], ['purchased', -1, 30_000]])
        ->and(exOf($this->site->lejla)['day'])->toBe('2027-03-31');
});

it('leads to the source: the sum by work package, the entries only for who may see the cost of entries', function () {
    $this->site->worked();
    $cost = exFigure($this->site->lejla, 'cost_of_time');
    expect(collect($cost['packages'])->pluck('value', 'name')->all())->toEqual(['Design' => 176_000, 'Build' => 240_000])
        ->and($cost['entries'])->toBe('/rates/margin?from=2027-03-01&to=2027-03-23');
    // A lead with values in this project alone reads the sums, but not the page of the entries of the company.
    exGrant('project_lead', ['rates.view_cost', 'rates.view_sales']);
    $lead = exFigure($this->site->selma, 'cost_of_time');
    expect($lead['value'])->toBe(416_000)->and($lead['entries'])->toBeNull();
});

it('lists what is missing with who can repair it, and is empty once it is repaired', function () {
    $this->site->worked();
    exEndCost();
    $this->site->time($this->site->launch, '2027-03-24', 60);
    $this->site->time($this->site->launch, '2027-03-25', 60);
    $texts = $this->site->package('Texts', null, 10_000, '2027-04-01', '2027-04-02');

    $margin = exFigure($this->site->lejla, 'margin');
    expect($margin)->toMatchArray(['state' => 'not_known', 'value' => null])->and($margin['lacks'])->toEqual([['what' => 'without_cost', 'count' => 2]]);
    $missing = exOf($this->site->lejla)['missing'];
    expect($missing)->toHaveCount(2)
        ->and($missing[0])->toMatchArray(['what' => 'without_cost', 'count' => 2, 'packages' => [['id' => $this->site->launch->id, 'name' => 'Launch', 'count' => 2]], 'may' => true, 'url' => '/rates/margin?from=2027-03-24&to=2027-03-25'])
        ->and($missing[0]['who'])->toContain('Lejla')->not->toContain('Emir')
        ->and($missing[1])->toMatchArray(['what' => 'without_planned_hours', 'count' => 1, 'packages' => [['id' => $texts->id, 'name' => 'Texts', 'count' => 1]]])
        ->and($missing[1]['who'])->toContain('Selma')->not->toContain('Emir');

    // The cost is set, the entries get it the way the rates module allows, the hours are planned.
    app(Rates::class)->add('tenant', null, '40', 'BAM', '2027-03-24', $this->site->lejla, 'cost');
    $this->actingAs($this->site->lejla->fresh())->withSession(['auth.password_confirmed_at' => time()])->post('/rates/margin/value', ['from' => '2027-03-24', 'to' => '2027-03-25'])->assertRedirect();
    $texts->update(['planned_minutes' => 120]);
    // 10,200.00 less 4,240.00 less 300.00.
    expect(exOf($this->site->lejla)['missing'])->toBe([])->and(exFigure($this->site->lejla, 'margin'))->toMatchArray(['state' => 'known', 'value' => 566_000]);
});

it('names nobody whose right counts in this project alone where the whole company is needed, and asks nobody one by one', function () {
    $this->site->worked();
    exEndCost();
    $this->site->time($this->site->launch, '2027-03-24', 60);
    exGrant('project_lead', ['rates.manage', 'rates.view_cost', 'rates.view_sales']);
    $asked = 0;
    DB::listen(function (QueryExecuted $query) use (&$asked): void {
        $asked += preg_match('/from .role_permissions/', $query->sql);
    });
    // The names, and how often rights of roles were read for them by a request of its own.
    $names = function () use (&$asked): array {
        app(Permissions::class)->flush();
        $asked = 0;

        return [exOf($this->site->lejla)['missing'][0]['who'], $asked];
    };
    [$who, $few] = $names();
    expect($who)->toContain('Lejla')->not->toContain('Selma');
    foreach (['Ana', 'Berina', 'Ceca'] as $name) {
        WebsiteExample::person('admin', $name);
    }
    [$who, $many] = $names();
    expect($who)->toContain('Ana', 'Lejla')->and($many)->toBe($few);
});

it('gives nobody a part he may not see, no rate, and another company nothing', function () {
    $this->site->worked();
    exEndCost();
    $this->site->time($this->site->launch, '2027-03-24', 60);
    $this->site->launch->update(['planned_minutes' => null]);
    exGrant('project_member', ['projects.view']);
    // Emir sees hours only: he reads who plans, without a link, and hears nothing of a missing cost.
    $emir = exOf($this->site->emir);
    expect(array_intersect(array_column($emir['figures'], 'key'), ['income', 'margin', 'cost', 'cost_of_time', 'purchased', 'value_of_time', 'planned_cost', 'budget_left']))->toBe([])
        ->and($emir['missing'])->toHaveCount(1)->and($emir['missing'][0])->toMatchArray(['what' => 'without_planned_hours', 'may' => false, 'url' => null]);
    expect(json_encode(exOf($this->site->lejla)))->not->toContain('"rate"');

    WebsiteExample::api($this->site->lejla, ['projects:read']);
    $token = $this->getJson("/api/v1/projects/{$this->site->project->id}/figures/explained")->assertOk()->json();
    expect(array_column($token['figures'], 'key'))->not->toContain('margin')->and(array_column($token['missing'], 'what'))->toBe(['without_planned_hours']);

    $this->getJson('/api/v1/projects/01kdaaaaaaaaaaaaaaaaaaaaaa/figures/explained')->assertNotFound();
});

it('leaves an income out whose agreed part may not be seen, so nobody can work it out', function () {
    $contract = $this->site->contract('C-2', 'fixed_price');
    $package = $this->site->package('Texts', 600, 40_000, '2027-04-01', '2027-04-02', 0, $contract);
    $this->site->time($package, '2027-03-24', 600);
    $this->site->invoice('1500', $contract);
    // Invoiced 1,500.00, nothing by the hour, cost 400.00.
    $income = exFigure($this->site->lejla, 'income');
    expect(collect($income['parts'])->pluck('value', 'key')->all())->toEqual(['income_hourly' => 0, 'income_invoiced' => 150_000]);
    exGrant('project_lead', ['rates.view_cost', 'rates.view_sales']);
    $selma = array_column(exOf($this->site->selma)['figures'], 'key');
    expect($selma)->toContain('cost')->not->toContain('income')->not->toContain('margin');
});

it('names the person without a working time to who leads the project, not to its members', function () {
    $lena = WebsiteExample::person('employee', 'Lena');
    WebsiteExample::member($this->site->project, $lena);
    exGrant('project_member', ['projects.view']);
    expect(exOf($this->site->selma)['missing'])->toEqual([['what' => 'without_working_time', 'count' => 1, 'packages' => [], 'people' => ['Lena'], 'who' => exOf($this->site->selma)['missing'][0]['who'], 'may' => false, 'url' => null]])
        ->and(exOf($this->site->emir)['missing'])->toBe([]);
    app(TenantModules::class)->disable('absences');
    expect(exOf($this->site->selma)['missing'])->toBe([]);
});

it('begins a new project with what to plan', function () {
    WorkPackage::query()->delete();
    expect(array_column(exOf($this->site->selma)['missing'], 'what'))->toBe(['without_packages']);
    // One above others needs no plan of its own.
    $above = $this->site->package('Phase');
    $this->site->package('Texts', 60, 4_000, '2027-04-01', null, 0, null, null, $above);
    expect(exOf($this->site->lejla)['missing'])->toHaveCount(1)->and(exOf($this->site->lejla)['missing'][0])->toMatchArray(['what' => 'without_days', 'count' => 1]);
});
