<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Models\User;
use App\Settings\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Expenses\Domain\Expense;
use Modules\Invoices\Domain\Invoices;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Figures;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkPackage;
use Modules\Rates\Domain\Valuation;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timesheets;
use Tests\Support\WebsiteExample;

/*
 * S-1917: plan and actual of a whole project, with the example of E18. Money in minor units, time in minutes.
 */

beforeEach(function () {
    $this->site = new WebsiteExample($this->tenant);
});

/** @return array<string, mixed> the project as the page has it */
function pfTotals(?User $user = null): array
{
    WebsiteExample::fresh();

    return test()->actingAs(($user ?? test()->site->lejla)->fresh())->get('/projects/'.test()->site->project->id)->assertOk()->inertiaProps('project');
}

/** @return array<string, mixed> the line of the project */
function pfLine(?User $user = null): array
{
    return pfTotals($user)['totals'];
}

/** @return array<string, mixed> */
function pfRow(WorkPackage $package, ?User $user = null): array
{
    return collect(pfTotals($user)['work_packages'])->firstWhere('id', $package->id);
}

/** @return array<string, mixed> */
function pfContract(Contract $contract, ?User $user = null): array
{
    return collect(pfTotals($user)['contracts'])->firstWhere('id', $contract->id)['totals'];
}

function pfExpense(int $minor, string $day, bool $rebillable = false, string $currency = 'BAM', string $status = 'approved'): void
{
    Expense::query()->create(['user_id' => test()->site->emir->id, 'project_id' => test()->site->project->id, 'type' => 'other', 'spent_on' => $day, 'description' => 'Ticket', 'amount_minor' => $minor, 'tax_minor' => 0, 'currency' => $currency, 'rebillable' => $rebillable, 'status' => $status]);
}

it('has one line for the project', function () {
    $this->site->worked();
    expect(pfLine())->toMatchArray([
        'planned_minutes' => 9_600, 'approved_minutes' => 6_240, 'billable_minutes' => 6_000, 'booked_minutes' => 6_240, 'percent_complete' => 56,
        'planned_cost_minor' => 640_000, 'without_planned_cost' => 0, 'cost_minor' => 416_000, 'purchased_minor' => 30_000, 'cost_total_minor' => 446_000,
        'income_minor' => 1_000_000, 'margin_minor' => 554_000, 'margin_percent' => 55,
        'budget_minor' => 2_000_000, 'used_minor' => 1_000_000, 'left_minor' => 1_000_000,
        'deviation_minutes' => null, 'deviation_percent' => null, 'left_minutes' => 3_360,
    ]);
    // The sums of the line are those of the entries, their frozen values, and of the packages.
    $entries = TimeEntry::query()->where('project_id', $this->site->project->id)->where('status', 'approved');
    $values = fn (string $kind): int => (int) Valuation::query()->where('kind', $kind)->whereIn('time_entry_id', $entries->clone()->select('id'))->sum('amount_minor');
    expect((int) $entries->clone()->sum('duration_minutes'))->toBe(6_240)->and($values('cost'))->toBe(416_000)->and($values('sales'))->toBe(1_000_000);
});

it('says where a work package leaves the plan', function () {
    $this->site->worked();
    expect(pfRow($this->site->design))->toMatchArray(['deviation_minutes' => 240, 'deviation_percent' => 10, 'deviation_cost_minor' => 16_000, 'deviation_cost_percent' => 10, 'left_minutes' => null])
        ->and(pfRow($this->site->build))->toMatchArray(['deviation_minutes' => null, 'deviation_percent' => null, 'deviation_cost_minor' => null, 'left_minutes' => 2_400, 'percent_complete' => 50])
        ->and(pfRow($this->site->launch))->toMatchArray(['deviation_minutes' => null, 'left_minutes' => 1_200]);
    // An open one above its plan leaves it at once; one that is done below its plan saved time.
    $this->site->design->update(['planned_minutes' => 3_000]);
    $this->site->build->update(['planned_minutes' => 3_200]);
    expect(pfRow($this->site->design))->toMatchArray(['deviation_minutes' => -360, 'deviation_percent' => -12])
        ->and(pfRow($this->site->build))->toMatchArray(['deviation_minutes' => 400, 'deviation_percent' => 13, 'left_minutes' => null]);
    // Without a plan there is nothing to leave.
    $this->site->build->update(['planned_minutes' => null]);
    expect(pfRow($this->site->build))->toMatchArray(['deviation_minutes' => null, 'left_minutes' => null]);
});

it('takes the invoices as income of an agreed price and adds each income once', function () {
    $this->site->worked();
    $fixed = $this->site->contract('C-2', 'fixed_price', ['budget_minor' => 1_200_000]);
    $shop = $this->site->package('Shop', 3_000, null, percent: 10, contract: $fixed);
    // 62:30 hours at 40.00 are 2,500.00; at 100.00 they would be worth 6,250.00.
    foreach (['2027-03-08' => 900, '2027-03-09' => 900, '2027-03-10' => 900, '2027-03-11' => 900, '2027-03-12' => 150] as $day => $minutes) {
        $this->site->time($shop, $day, $minutes);
    }
    $this->site->invoice('6000.00', $fixed);
    expect(pfContract($fixed))->toMatchArray(['margin_from_invoices' => 1, 'invoiced_net_minor' => 600_000, 'cost_minor' => 250_000, 'margin_minor' => 350_000, 'margin_percent' => 58])
        ->and(pfLine())->toMatchArray(['income_minor' => 1_600_000, 'cost_total_minor' => 696_000, 'margin_minor' => 904_000, 'margin_percent' => 57, 'invoices_left_out' => 0, 'without_planned_cost' => 1]);
    // Entries of the agreed price without a value are no gap: its income is not hours times rate.
    Valuation::query()->where('kind', 'sales')->whereIn('time_entry_id', TimeEntry::query()->where('contract_id', $fixed->id)->select('id'))->delete();
    expect(pfLine())->toMatchArray(['income_minor' => 1_600_000, 'margin_minor' => 904_000]);
});

it('leaves the income of an agreed price out for who may not see invoices, never a part of the sum', function () {
    $this->site->worked();
    $fixed = $this->site->contract('C-2', 'fixed_price');
    WebsiteExample::api($this->site->lejla, ['projects:read', 'rates:read']);
    $line = fn (): array => $this->getJson("/api/v1/projects/{$this->site->project->id}/figures")->assertOk()->json('project');
    expect($line())->not->toHaveKeys(['income_minor', 'margin_minor', 'invoices_left_out'])->toMatchArray(['cost_total_minor' => 446_000, 'sales_minor' => 1_000_000]);
    $fixed->delete();
    expect($line())->toMatchArray(['income_minor' => 1_000_000, 'margin_minor' => 554_000]);
});

it('counts time on no contract as income where the project is billed by the hour', function () {
    $loose = $this->site->package('Support', 600, null);
    $loose->update(['contract_id' => null]);
    $this->site->time($loose->refresh(), '2027-03-08', 120);
    expect(pfLine())->toMatchArray(['income_minor' => 20_000, 'cost_total_minor' => 8_000, 'margin_minor' => 12_000, 'unpriced_minutes' => 0]);
    // With a fixed price and no contract nobody knows what these hours bring.
    $this->site->project->update(['billing_model' => 'fixed_price']);
    expect(pfLine())->toMatchArray(['income_minor' => null, 'margin_minor' => null, 'margin_percent' => null, 'unpriced_minutes' => 120]);
});

it('knows no margin where a cost is missing and says how many entries have none', function () {
    $this->site->worked();
    Valuation::query()->where('kind', 'cost')->whereIn('time_entry_id', TimeEntry::query()->where('work_package_id', $this->site->design->id)->limit(1)->pluck('id'))->delete();
    $gap = ['without_cost' => 1, 'margin_minor' => null, 'margin_percent' => null];
    expect(pfRow($this->site->design))->toMatchArray([...$gap, 'deviation_minutes' => 240, 'deviation_cost_minor' => null])
        ->and(pfContract($this->site->contract))->toMatchArray($gap)
        ->and(pfLine())->toMatchArray([...$gap, 'approved_minutes' => 6_240, 'deviation_cost_minor' => null]);
});

it('follows a correction and leaves the invoice as it is', function () {
    $this->site->worked();
    $invoice = $this->site->invoice('4400.00', $this->site->contract);
    $entry = TimeEntry::query()->where('work_package_id', $this->site->design->id)->orderBy('work_date')->firstOrFail();
    app(Timesheets::class)->correct($this->site->lejla, $entry, 408, 'Two hours too many');
    expect(pfRow($this->site->design))->toMatchArray(['approved_minutes' => 2_520, 'cost_minor' => 168_000, 'deviation_minutes' => 120])
        ->and(pfLine())->toMatchArray(['approved_minutes' => 6_120, 'cost_total_minor' => 438_000, 'income_minor' => 980_000])
        ->and($invoice->refresh()->net_minor)->toBe(440_000);
});

it('shows a person without rights hours and percent only, and nobody else anything', function () {
    $this->site->worked();
    $line = pfLine($this->site->selma);
    expect($line)->toEqual(['planned_minutes' => 9_600, 'approved_minutes' => 6_240, 'billable_minutes' => 6_000, 'booked_minutes' => 6_240, 'percent_complete' => 56, 'deviation_minutes' => null, 'deviation_percent' => null, 'left_minutes' => 3_360]);
    WebsiteExample::api($this->site->selma, ['projects:read', 'rates:read', 'invoices:read']);
    expect($this->getJson("/api/v1/projects/{$this->site->project->id}/figures")->assertOk()->json('project'))->toEqual($line);
    // A project that is not there answers as one she may not open.
    $other = $this->site->project('P-00002', 'Shop');
    ProjectMember::query()->where('project_id', $other->id)->delete();
    WebsiteExample::fresh();
    expect([$this->getJson("/api/v1/projects/{$other->id}/figures")->status(), $this->getJson('/api/v1/projects/01arz3ndektsv4rrffq69g5fav/figures')->status()])->toBe([403, 403]);
    WebsiteExample::api($this->site->emir, ['projects:read']);
    $this->getJson("/api/v1/projects/{$this->site->project->id}/figures")->assertForbidden();
});

it('names expenses nobody passes on beside the cost, and counts them from the day the company says', function () {
    $this->site->worked();
    pfExpense(5_000, '2027-03-09');
    pfExpense(7_000, '2027-03-25');
    // Before that day, so nothing is missing in the cost.
    pfExpense(900, '2027-03-10', currency: 'EUR');
    pfExpense(100_000, '2027-03-25', status: 'submitted');
    pfExpense(4_000, '2027-03-25', rebillable: true);
    expect(pfLine())->toMatchArray(['own_expenses_minor' => 12_000, 'own_expenses_counted_minor' => 0, 'own_expenses_other' => 1, 'cost_total_minor' => 446_000, 'margin_minor' => 554_000, 'used_minor' => 1_004_000, 'left_minor' => 996_000]);
    app(Settings::class)->save('projects', [...app(Settings::class)->values('projects'), 'expenses_in_cost_from' => '2027-03-20'], $this->site->lejla);
    expect(pfLine())->toMatchArray(['own_expenses_minor' => 12_000, 'own_expenses_counted_minor' => 7_000, 'cost_total_minor' => 453_000, 'margin_minor' => 547_000])
        ->and(pfLine($this->site->selma))->not->toHaveKey('own_expenses_minor');
    // Emptied, or not sent at all, none counts.
    app(Settings::class)->save('projects', ['rounding_minutes' => 1, 'minimum_minutes' => 0], $this->site->lejla);
    expect(pfLine())->toMatchArray(['own_expenses_counted_minor' => 0, 'cost_total_minor' => 446_000]);
    expect(fn () => app(Settings::class)->save('projects', [...app(Settings::class)->values('projects'), 'expenses_in_cost_from' => 'soon'], $this->site->lejla))->toThrow(ValidationException::class);
});

it('says that figures begin with the first work package or hour', function () {
    WorkPackage::query()->where('project_id', $this->site->project->id)->delete();
    expect(pfLine())->toMatchArray(['planned_minutes' => null, 'approved_minutes' => 0, 'percent_complete' => 0, 'left_minutes' => null]);
});

it('knows no margin while an expense in another currency should be in the cost, and says so in the list of figures', function () {
    $this->site->worked();
    app(Settings::class)->save('projects', ['expenses_in_cost_from' => '2027-03-20'], $this->site->lejla, only: true);
    pfExpense(10_000, '2027-03-25', currency: 'EUR');
    expect(pfLine())->toMatchArray(['own_expenses_other' => 1, 'income_minor' => 1_000_000, 'margin_minor' => null, 'margin_percent' => null]);
    $of = function (string $figure): array {
        WebsiteExample::api($this->site->lejla, ['projects:read', 'rates:read', 'invoices:read']);
        WebsiteExample::fresh();

        return array_intersect_key($this->getJson("/api/v1/figures/values?figures={$figure}&by=project&from=2027-01-01&to=2027-03-31")->assertOk()->json('data.0'), array_flip(['state', 'value', 'missing']));
    };
    $gap = ['state' => 'not_known', 'value' => null, 'missing' => 1];
    expect($of('cost'))->toBe($gap)->and($of('margin'))->toBe($gap)->and($of('own_expenses'))->toBe($gap)->and($of('income'))->toBe(['state' => 'known', 'value' => 1_000_000, 'missing' => 0]);
    // Passed on in another currency: the budget has a gap.
    pfExpense(500, '2027-03-25', rebillable: true, currency: 'EUR');
    expect($of('budget_left'))->toBe($gap)->and($of('expenses_passed_on'))->toBe($gap);
});

it('knows no income of an agreed price while an invoice in another currency is left out', function () {
    $fixed = $this->site->contract('C-2', 'fixed_price');
    $this->site->invoice('6000.00', $fixed);
    expect(pfLine()['income_minor'])->toBe(600_000);
    $invoice = $this->site->invoice('1000.00', $fixed);
    DB::table('invoices')->where('id', $invoice->id)->update(['currency' => 'EUR']);
    expect(pfLine())->toMatchArray(['invoices_left_out' => 1, 'income_minor' => null, 'margin_minor' => null]);
});

it('knows no income of a project with an agreed price and no contract, and says why', function (string $model, ?int $income) {
    Contract::query()->where('project_id', $this->site->project->id)->update(['project_id' => $this->site->project('P-00009', 'Other')->id]);
    WorkPackage::query()->where('project_id', $this->site->project->id)->update(['contract_id' => null]);
    $this->site->project->update(['billing_model' => $model]);
    WebsiteExample::bought([$this->site->build->id => ['2027-03-10' => 30_000]]);
    $this->site->invoice('6000.00', null);
    expect(pfLine())->toMatchArray(['cost_total_minor' => 30_000, 'income_minor' => $income, 'margin_minor' => $income === null ? null : $income - 30_000])
        ->and(pfLine()['without_contract'] ?? 0)->toBe($income === null ? 1 : 0);
})->with(['a fixed price' => ['fixed_price', null], 'a package of hours' => ['hour_package', null], 'by the hour' => ['time_and_material', 0], 'nobody pays' => ['internal', 0]]);

it('counts what an agreed price brings in the month of each document', function () {
    $fixed = $this->site->contract('C-2', 'fixed_price');
    $invoice = $this->site->invoice('6000.00', $fixed, '2027-03-10');
    $this->travelTo('2027-04-20 09:00:00');
    app(Invoices::class)->credit($invoice->refresh(), [1 => 100_000], 'Less was delivered.', $this->site->lejla);
    $figures = app(Figures::class);
    $income = fn (?string $from, ?string $to): ?int => $figures->lines([$this->site->project->refresh()], $this->site->lejla->fresh(), $from, $to)[$this->site->project->id]['income_minor'];
    expect([$income('2027-03-01', '2027-03-31'), $income('2027-04-01', '2027-04-30'), $income('2027-03-01', '2027-04-30'), $income(null, null)])->toBe([600_000, -100_000, 500_000, 500_000]);
});

it('takes a credit note of a supplier off what was bought', function () {
    $this->site->worked();
    WebsiteExample::bought([$this->site->build->id => ['2027-03-10' => 30_000, '2027-03-20' => -10_000]]);
    expect(pfLine())->toMatchArray(['purchased_minor' => 20_000, 'cost_total_minor' => 436_000, 'margin_minor' => 564_000]);
});
