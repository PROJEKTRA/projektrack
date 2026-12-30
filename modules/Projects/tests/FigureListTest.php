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
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Invoices\Domain\Invoices;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Figures;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectFigures;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkPackage;
use Modules\Projects\Http\ProjectApiController;
use Modules\Rates\Domain\Valuation;
use Modules\Timesheets\Domain\TimeEntry;
use Tests\Support\WebsiteExample;

/*
 * S-2044: every figure from one list, with its unit, its rights and what it can be asked by.
 */

const FL_ALL = ['projects:read', 'rates:read', 'invoices:read', 'timesheets:read'];

beforeEach(function () {
    $this->site = (new WebsiteExample($this->tenant))->worked();
    // Outside the first quarter: a question about it must not count it.
    $this->site->time($this->site->build, '2026-12-30', 60);
});

function flAsk(string $figures, string $by = 'project', string $from = '2027-01-01', string $to = '2027-03-31'): TestResponse
{
    WebsiteExample::fresh();

    return test()->getJson('/api/v1/figures/values?'.http_build_query(['figures' => $figures, 'by' => $by, 'from' => $from, 'to' => $to]));
}

/** @return list<array<string, mixed>> */
function flValues(string $figures, string $by = 'project', string $from = '2027-01-01', string $to = '2027-03-31'): array
{
    return flAsk($figures, $by, $from, $to)->assertOk()->json('data');
}

/** @return list<string> */
function flKeys(): array
{
    WebsiteExample::fresh();

    return array_column(test()->getJson('/api/v1/figures')->assertOk()->json('data'), 'key');
}

/** How much the company shows of single people. */
function flShow(string $step): void
{
    app(Settings::class)->save('timesheets', ['people_figures' => $step], test()->site->lejla, only: true);
    WebsiteExample::fresh();
    WebsiteExample::api(test()->site->lejla, FL_ALL);
}

it('lists every figure with its unit, its meaning in the language of the person and what it is asked by', function () {
    WebsiteExample::api($this->site->lejla, ['projects:read']);
    $row = collect($this->getJson('/api/v1/figures')->assertOk()->json('data'))->firstWhere('key', 'approved_minutes');
    expect($row)->toMatchArray(['unit' => 'minutes', 'by' => ['project', 'customer', 'person', 'month'], 'period' => true, 'name' => 'Approved hours'])->and($row['formula'])->toContain('approved');
    $this->site->lejla->update(['locale' => 'bs']);
    WebsiteExample::api($this->site->lejla, FL_ALL);
    WebsiteExample::fresh();
    $all = $this->getJson('/api/v1/figures')->assertOk()->json('data');
    expect(collect($all)->firstWhere('key', 'approved_minutes')['name'])->toBe('Odobreni sati');
    foreach ($all as $figure) {
        expect($figure['name'])->not->toContain('figure.')->and($figure['formula'])->not->toContain('figure.')->not->toBe('');
    }
});

it('gives the numbers of the page for the days asked', function () {
    WebsiteExample::api($this->site->lejla, FL_ALL);
    $project = ['id' => $this->site->project->id, 'name' => 'Website'];
    expect(flValues('approved_minutes,margin'))->toEqual([
        ['figure' => 'approved_minutes', 'unit' => 'minutes', 'project' => $project, 'state' => 'known', 'value' => 6_240, 'missing' => 0],
        ['figure' => 'margin', 'unit' => 'amount', 'project' => $project, 'currency' => 'BAM', 'state' => 'known', 'value' => 554_000, 'missing' => 0],
    ]);
    // All days together are the line of the project, with every figure of the list that is in it.
    $line = $this->getJson("/api/v1/projects/{$this->site->project->id}/figures")->assertOk()->json('project');
    expect($line['approved_minutes'])->toBe(6_300);
    $keys = array_values(array_diff(flKeys(), ['deviation_minutes', 'deviation_percent', 'deviation_cost', 'deviation_cost_percent']));
    $found = collect(flValues(implode(',', array_slice($keys, 0, 20)), from: '2026-01-01', to: '2027-12-31'));
    foreach (ProjectFigures::fields() as $field => $figures) {
        foreach ($found->whereIn('figure', $figures) as $value) {
            if (! str_starts_with($field, 'without_') && ! in_array($field, ['income_without_sales', 'invoices_left_out', 'unpriced_minutes', 'own_expenses_other', 'own_expenses_missing', 'expenses_not_counted'], true)) {
                expect([$field, $value['value']])->toBe([$field, $line[$field]]);
            }
        }
    }
    expect($found)->toHaveCount(20);
});

it('says that a value is not known and how many entries are missing', function () {
    Valuation::query()->where('kind', 'cost')->where('time_entry_id', TimeEntry::query()->where('work_package_id', $this->site->design->id)->firstOrFail()->id)->delete();
    WebsiteExample::api($this->site->lejla, FL_ALL);
    expect(collect(flValues('approved_minutes,margin,cost,income'))->map(fn (array $v): array => [$v['figure'], $v['state'], $v['value'], $v['missing']])->all())->toBe([
        ['approved_minutes', 'known', 6_240, 0], ['margin', 'not_known', null, 1], ['cost', 'not_known', null, 1], ['income', 'known', 1_000_000, 0],
    ]);
    // A month without the gap is known, and the sum with it is not.
    $this->site->time($this->site->build, '2027-02-10', 60);
    expect(array_column(flValues('margin', 'month', '2027-02-01'), 'state', 'month'))->toBe(['2027-02' => 'known', '2027-03' => 'not_known'])
        ->and(flValues('margin', 'customer', '2027-02-01')[0])->toMatchArray(['state' => 'not_known', 'missing' => 1]);
});

it('refuses a figure without its right or scope and does not list it', function () {
    WebsiteExample::api($this->site->lejla, ['projects:read']);
    expect(flKeys())->toContain('approved_minutes', 'percent_complete')->not->toContain('margin', 'cost', 'budget_left', 'value_of_time');
    $answer = flAsk('approved_minutes,margin')->assertForbidden();
    expect($answer->getContent())->not->toContain('554')->not->toContain('6240');
    flAsk('approved_minutes', 'person')->assertForbidden();
    // Selma leads the project and sees no value of time.
    WebsiteExample::api($this->site->selma, FL_ALL);
    expect(flKeys())->toContain('approved_minutes')->not->toContain('margin', 'cost');
    flAsk('cost')->assertForbidden();
    WebsiteExample::api($this->site->lejla, ['timesheets:read']);
    $this->getJson('/api/v1/figures')->assertForbidden();
});

it('refuses a question that does not fit and names what would', function () {
    WebsiteExample::api($this->site->lejla, FL_ALL);
    expect(flAsk('margin', 'month,person', '2022-01-01', '2026-12-31')->assertUnprocessable()->json('errors.to.0'))->toContain('24');
    expect(flAsk('margin', 'month', '2025-01-01', '2026-12-31')->assertOk()->json('data'))->toHaveCount(24);
    flAsk('margin', 'project', '2016-01-01', '2026-01-01')->assertUnprocessable()->assertJsonValidationErrors('to');
    flAsk('margin', 'person')->assertUnprocessable()->assertJsonValidationErrors('by');
    flAsk('percent_complete', 'month')->assertUnprocessable()->assertJsonValidationErrors('by');
    flAsk('happiness')->assertUnprocessable()->assertJsonValidationErrors('figures');
    flAsk('')->assertUnprocessable()->assertJsonValidationErrors('figures');
    flAsk('margin', 'weather')->assertUnprocessable()->assertJsonValidationErrors('by.0');
    flAsk('margin', from: '2027-03-31', to: '2027-03-01')->assertUnprocessable()->assertJsonValidationErrors('to');
});

it('splits the months and adds up by customer, each currency for itself', function () {
    $euro = $this->site->project('P-00002', 'Shop', ['currency' => 'EUR']);
    $this->site->time($this->site->package('Work', 600, project: $euro), '2027-02-10', 90);
    $this->site->time($this->site->build, '2027-02-28', 30);
    WebsiteExample::api($this->site->lejla, FL_ALL);
    $months = collect(flValues('approved_minutes', 'month', '2026-12-01'))->pluck('value', 'month')->all();
    expect($months)->toBe(['2026-12' => 60, '2027-01' => 0, '2027-02' => 120, '2027-03' => 6_240]);
    // The month is cut where the period ends.
    expect(collect(flValues('approved_minutes', 'month', '2027-03-02', '2027-03-04'))->pluck('value', 'month')->all())->toBe(['2027-03' => 3 * 528]);
    // 1:30 hours at 40.00 BAM are 30.68 EUR: the cost is kept in the currency of the project.
    $customer = collect(flValues('approved_minutes,cost', 'customer'));
    expect($customer->where('figure', 'approved_minutes')->pluck('value')->all())->toBe([6_360])
        ->and($customer->where('figure', 'cost')->map(fn (array $v): array => [$v['currency'], $v['state'], $v['value'], $v['missing']])->values()->all())->toEqualCanonicalizing([['BAM', 'known', 448_000, 0], ['EUR', 'known', 3_068, 0]]);
});

it('has the time of others by person only where the company shows single people, and writes down each look', function () {
    // Approving time is not enough: at the start there is only the own row.
    WebsiteExample::api($this->site->lejla, FL_ALL);
    $this->site->time($this->site->build, '2027-03-25', 30, $this->site->lejla);
    $names = fn (): array => collect(flValues('booked_minutes', 'person'))->pluck('person.name')->sort()->values()->all();
    $looks = fn (): array => AuditEntry::query()->where('action', 'timesheets.utilization.looked')->pluck('subject_id')->all();
    foreach (['own', 'teams'] as $step) {
        flShow($step);
        expect($names())->toBe(['Lejla'])->and($looks())->toBe([]);
    }
    flShow('people');
    expect($names())->toBe(['Lejla']);
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->sole(), ['timesheets.view_utilization']);
    expect($names())->toBe(['Emir', 'Lejla'])->and($names())->toBe(['Emir', 'Lejla'])->and($looks())->toBe([$this->site->emir->id]);
});

it('has the time of others only for who approves it, by person', function () {
    flShow('people');
    foreach (['controller', 'employee'] as $role) {
        app(RoleManager::class)->grant(Role::query()->where('key', $role)->sole(), ['timesheets.view_utilization']);
    }
    $other = $this->site->project('P-00002', 'Shop');
    $this->site->time($this->site->package('Work', 600, project: $other), '2027-03-10', 90, $this->site->selma);
    $this->site->open($this->site->build, '2027-03-24', 45);
    WebsiteExample::api($this->site->lejla, FL_ALL);
    $of = fn (array $rows): array => collect($rows)->map(fn (array $v): array => [$v['person']['name'], $v['figure'], $v['value']])->sort()->values()->all();
    expect($of(flValues('approved_minutes,booked_minutes,billable_minutes', 'person')))->toBe([
        ['Emir', 'approved_minutes', 6_240], ['Emir', 'billable_minutes', 6_000], ['Emir', 'booked_minutes', 6_285],
        ['Selma', 'approved_minutes', 90], ['Selma', 'billable_minutes', 90], ['Selma', 'booked_minutes', 90],
    ]);
    // Who opens every project and approves no time sees the own time only.
    $reader = WebsiteExample::person('employee', 'Tarik');
    app(RoleManager::class)->grant(Role::query()->where('key', 'employee')->sole(), ['projects.view']);
    $this->site->time($this->site->build, '2027-03-25', 30, $reader);
    WebsiteExample::api($reader, FL_ALL);
    expect($of(flValues('approved_minutes', 'person')))->toBe([['Tarik', 'approved_minutes', 30]]);
});

it('counts only projects the person may open, and never those of another company', function () {
    $hidden = $this->site->project('P-00002', 'Shop');
    $this->site->time($this->site->package('Work', 600, project: $hidden), '2027-03-10', 90);
    ProjectMember::query()->where('project_id', $hidden->id)->where('user_id', $this->site->selma->id)->delete();
    WebsiteExample::api($this->site->selma, FL_ALL);
    expect(array_column(array_column(flValues('approved_minutes'), 'project'), 'name'))->toBe(['Website'])
        ->and(array_column(flValues('approved_minutes', 'customer'), 'value'))->toBe([6_240])
        ->and(array_column(flValues('approved_minutes', 'month', '2027-03-01'), 'value'))->toBe([6_240]);
    // Another company with the same example: the controller of this one opens every project, and finds none of theirs.
    $other = Tenant::factory()->create();
    $theirs = app(TenantContext::class)->run($other, fn (): string => (new WebsiteExample($other))->worked()->project->id);
    app(TenantContext::class)->set($this->tenant);
    WebsiteExample::api($this->site->lejla, FL_ALL);
    $answer = flAsk('approved_minutes')->assertOk();
    expect(array_column($answer->json('data'), 'value'))->toBe([90, 6_240])->and($answer->getContent())->not->toContain($theirs);
});

it('has every figure a page of a project shows', function () {
    $known = array_keys(ProjectFigures::fields());
    // Counts of what a sum leaves out, and what is not known: notes to a figure, no figures.
    $notes = ['without_planned_cost'];
    $schema = (new ReflectionClassConstant(ProjectApiController::class, 'WHOLE'))->getValue();
    expect(array_values(array_diff(array_keys($schema['properties']), $known, $notes)))->toBe([]);
    $this->actingAs($this->site->lejla->fresh());
    WebsiteExample::fresh();
    $line = $this->get("/projects/{$this->site->project->id}")->assertOk()->inertiaProps('project')['totals'];
    expect(array_values(array_diff(array_keys($line), array_keys($schema['properties']))))->toBe([])
        ->and(array_values(array_diff(array_keys($line), $known, $notes)))->toBe([]);
});

it('reads many projects at once as each of them alone, with as many questions for ten as for two (S-2046)', function () {
    $site = $this->site;
    $make = function (int $from, int $to) use ($site): void {
        foreach (range($from, $to) as $i) {
            $own = $site->project(sprintf('P-1%04d', $i), "Many {$i}", ['budget_minor' => 100_000 * $i, 'currency' => $i % 3 === 0 ? 'EUR' : 'BAM']);
            $contract = $site->contract("M-{$i}", $i % 2 === 0 ? 'fixed_price' : 'time_and_material', project: $own);
            $site->contract("S-{$i}", 'retainer', project: $own);
            $package = $site->package('Work', 600, 5_000, project: $own, contract: $contract);
            $site->time($package, '2027-03-0'.(1 + $i % 5), 37 * $i);
            $site->time($package, '2027-02-1'.($i % 5), 11 * $i, billable: false);
        }
    };
    $make(1, 2);
    $figures = app(Figures::class);
    $lejla = $this->site->lejla->fresh();
    $count = function (?string $from, ?string $to) use ($figures, $lejla): int {
        $projects = array_values(Project::query()->where('currency', 'BAM')->orderBy('id')->get()->all());
        DB::flushQueryLog();
        DB::enableQueryLog();
        $figures->lines($projects, $lejla, $from, $to);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    [$few, $fewInPeriod] = [$count(null, null), $count('2027-03-01', '2027-03-31')];
    $make(3, 10);
    expect([$count(null, null), $count('2027-03-01', '2027-03-31')])->toBe([$few, $fewInPeriod]);

    // Invoices: of a contract by its number, one of a project with two contracts that names none, credited and cancelled ones.
    $two = Project::query()->where('name', 'Many 2')->sole();
    $four = Project::query()->where('name', 'Many 4')->sole();
    foreach ([['600.00', 'M-2', $two->id, '2027-02-10'], ['200.00', 'M-4', null, '2027-03-10'], ['300.00', 'S-4', null, '2027-03-11'], ['50.00', null, $four->id, '2027-03-12'], ['80.00', 'M-4', null, '2027-03-13']] as [$price, $number, $project, $day]) {
        $invoice = $site->invoice($price, null, $day, ['contract_number' => $number, 'project_id' => $project]);
    }
    app(Invoices::class)->cancel($invoice->refresh(), $this->site->lejla);
    foreach ([[null, null], ['2027-03-01', '2027-03-11'], ['2027-02-01', '2027-02-28']] as [$from, $to]) {
        $all = array_values(Project::query()->orderBy('id')->get()->all());
        $together = $figures->lines($all, $lejla, $from, $to);
        expect($together)->toHaveCount(11);
        foreach ($all as $project) {
            expect($figures->lines([$project], $lejla, $from, $to)[$project->id])->toBe($together[$project->id]);
            if ($from === null) {
                $alone = $figures->of($project, WorkPackage::query()->where('project_id', $project->id)->get(), Contract::query()->where('project_id', $project->id)->get(), $lejla)['project'];
                expect($together[$project->id])->toBe($alone);
            }
        }
    }
    // The sums say something: the invoice of February and that of March, each in its month.
    expect($figures->lines([$two], $lejla, '2027-02-01', '2027-02-28')[$two->id]['income_minor'])->toBe(60_000)
        ->and($figures->lines([$four], $lejla)[$four->id])->toMatchArray(['income_minor' => null, 'invoices_left_out' => 1])
        ->and($figures->lines([$four], $lejla, '2027-03-10', '2027-03-10')[$four->id])->toMatchArray(['income_minor' => 20_000, 'invoices_left_out' => 0]);
});

it('refuses a share of projects without the project, as shares cannot be added', function () {
    $shop = $this->site->project('P-00002', 'Shop');
    $this->site->time($this->site->package('Work', 600, project: $shop), '2027-03-10', 60);
    WebsiteExample::api($this->site->lejla, FL_ALL);
    flAsk('margin_percent', 'month')->assertUnprocessable()->assertJsonValidationErrors('by');
    expect(array_column(flValues('margin_percent', 'project,month', '2027-03-01'), 'value'))->toEqualCanonicalizing([55, 60]);
    // The own utilization is counted for each month by itself.
    expect(flAsk('utilization', 'month', '2027-03-01')->assertOk()->json('data'))->toHaveCount(1);
});

it('says how many projects a sum leaves out because their figure may not be seen', function () {
    $shop = $this->site->project('P-00002', 'Shop');
    $this->site->time($this->site->package('Work', 600, project: $shop), '2027-03-10', 60);
    $sees = Role::query()->create(['key' => 'fl_time', 'name' => 'Time'])->refresh();
    app(RoleManager::class)->grant($sees, ['projects.view']);
    $user = User::factory()->withTwoFactor()->create();
    app(RoleManager::class)->assign($user, $sees);
    $lead = ProjectRole::query()->create(['key' => 'fl_sales', 'name' => 'Sales'])->refresh();
    app(RoleManager::class)->grantInProject($lead, ['projects.view', 'rates.view_sales']);
    ProjectMember::query()->create(['project_id' => $shop->id, 'user_id' => $user->id, 'project_role_id' => $lead->id]);
    WebsiteExample::api($user, FL_ALL);
    [$sum] = flValues('value_of_time', 'customer');
    expect($sum)->toMatchArray(['state' => 'known', 'value' => 10_000, 'left_out' => 1])
        // By project each one is there or not; and a sum of all has no mark.
        ->and(array_column(flValues('value_of_time'), 'left_out'))->toBe([])->and(flValues('value_of_time'))->toHaveCount(1)
        ->and(flValues('approved_minutes', 'customer')[0])->not->toHaveKey('left_out');
});

it('refuses a question that is too large before any work, and a second one while the first still runs (S-2046)', function () {
    $lejla = $this->site->lejla;
    WebsiteExample::api($lejla, FL_ALL);
    $list = array_filter($this->getJson('/api/v1/figures')->assertOk()->json('data'), fn (array $figure): bool => $figure['unit'] !== 'percent' && array_diff(['project', 'month'], $figure['by']) === []);
    $ask = fn (): TestResponse => flAsk(implode(',', array_column($list, 'key')), 'month', '2025-04-01', '2027-03-31');
    $ask()->assertOk();
    // In 24 months: one project more than fits into 50,000 numbers.
    $first = Project::query()->firstOrFail();
    foreach (range(1, intdiv(50_000, 24 * count($list))) as $i) {
        $first->replicate()->forceFill(['number' => sprintf('P-2%04d', $i), 'name' => "Copy {$i}"])->save();
    }
    DB::enableQueryLog();
    $ask()->assertUnprocessable()->assertJsonValidationErrors(['figures' => 'at most 50000']);
    expect(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, 'from "time_entries"') || str_contains($sql, 'from `time_entries`')))->toBe([]);
    DB::disableQueryLog();

    $running = Cache::lock("figures:{$lejla->id}", 60);
    expect($running->get())->toBeTrue();
    flAsk('approved_minutes')->assertStatus(429)->assertHeader('Retry-After');
    $running->release();
    flAsk('approved_minutes')->assertOk();
    // Whatever the answer, the next one may be asked.
    flAsk('nothing')->assertUnprocessable();
    flAsk('approved_minutes')->assertOk();
});
