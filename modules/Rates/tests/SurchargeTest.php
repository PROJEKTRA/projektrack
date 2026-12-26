<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use Illuminate\Support\Str;
use Modules\Absences\Domain\RegionChange;
use Modules\Crm\Domain\Company;
use Modules\Invoices\Domain\InvoiceLine;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Rates\Contracts\TimeValues;
use Modules\Rates\Domain\RateRule;
use Modules\Rates\Domain\Rates;
use Modules\Rates\Domain\SurchargeRule;
use Modules\Rates\Domain\Surcharges;
use Modules\Rates\Domain\Valuation;
use Modules\ServiceReports\Domain\Reports;
use Modules\Timesheets\Contracts\ApprovedTime;
use Modules\Timesheets\Contracts\PublicHolidays;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timesheets;

/*
 * PRD-RATE-05: surcharges for weekends, holidays, night and on-call work.
 */

beforeEach(function () {
    foreach (['rates', 'absences', 'service_reports', 'invoices'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    $this->travelTo('2026-12-30 09:00:00');
    $this->company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $this->project = Project::query()->create(['number' => 'P-00001', 'name' => 'GG', 'company_id' => $this->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $this->package = app(WorkBreakdown::class)->add($this->project, ['name' => 'Consulting', 'billable' => true], null);
    $this->night = app(WorkBreakdown::class)->add($this->project, ['name' => 'Night support', 'billable' => true], null);
    $this->employee = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->employee, Role::query()->where('key', 'employee')->firstOrFail());
    $this->controller = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->controller, Role::query()->where('key', 'controller')->firstOrFail());
    ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $this->employee->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    app(Settings::class)->save('absences', ['region' => 'de_bw', 'vacation_days' => 20, 'second_step' => false, 'deputies_decide' => false, 'hourly' => false], $this->controller);
    app()->forgetScopedInstances();
    app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', $this->controller);
});

function surcharge(string $kind, string $value, string $scope = 'tenant', ?string $id = null, string $mode = 'percent', ?string $currency = null): void
{
    app(Surcharges::class)->add(['kind' => $kind, 'scope' => $scope, 'scope_id' => $id, 'mode' => $mode, 'value' => $value, 'currency' => $currency, 'valid_from' => '2026-01-01'], test()->controller);
}

/** Books and approves an hour or more; returns the frozen rate and amount. */
function surchargedTime(string $date, int $minutes = 60, ?string $package = null): array
{
    $entry = app(Timesheets::class)->book(test()->employee, $package ?? test()->package->id, $date, $minutes, 'Work');
    app(Timesheets::class)->submitWeek(test()->employee, $date);
    app(Timesheets::class)->approve(test()->controller, [$entry->id]);
    $value = Valuation::query()->where('kind', 'sales')->where('time_entry_id', $entry->id)->sole();

    return [$value->rate, $value->amount_minor];
}

it('raises the rate by the day, a holiday in place of the weekend', function (string $date, string $rate, int $amount) {
    surcharge('saturday', '25');
    surcharge('sunday', '50');
    surcharge('holiday', '100');
    expect(surchargedTime($date))->toBe([$rate, $amount]);
})->with([
    'Friday' => ['2026-12-18', '100.0000', 10000],
    'Saturday' => ['2026-12-19', '125.0000', 12500],
    'Sunday' => ['2026-12-20', '150.0000', 15000],
    'holiday on a Friday' => ['2026-12-25', '200.0000', 20000],
    'holiday on a Saturday' => ['2026-12-26', '200.0000', 20000],
]);

it('adds night work to the day, each from the rate itself, and amounts per hour', function () {
    surcharge('sunday', '50');
    surcharge('night', '25', 'work_package', $this->night->id);
    surcharge('on_call', '12.5', 'work_package', $this->night->id, 'amount', 'EUR');
    // 100 + 50 + 25 + 12.50, not 100 x 1.5 x 1.25.
    expect(surchargedTime('2026-12-20', 90, $this->night->id))->toBe(['187.5000', 28125])
        ->and(surchargedTime('2026-12-18', 60, $this->night->id))->toBe(['137.5000', 13750])
        ->and(surchargedTime('2026-12-18'))->toBe(['100.0000', 10000]);
    $value = Valuation::query()->where('rate', '187.5')->sole();
    expect($value->base_rate)->toBe('100.0000')->and(app(TimeValues::class)->surchargeLabel($value->surcharges ?? [], 'en'))->toBe('Sunday +50 %, Night +25 %, On-call +12.50 EUR/h');
});

it('takes the most specific surcharge, and 0 for a customer who pays none', function () {
    surcharge('sunday', '50');
    surcharge('sunday', '0', 'company', $this->company->id);
    expect(surchargedTime('2026-12-20'))->toBe(['100.0000', 10000])->and(Valuation::query()->where('kind', 'sales')->sole()->surcharges)->toBeNull();
    surcharge('sunday', '30', 'project', $this->project->id);
    expect(surchargedTime('2026-12-13'))->toBe(['130.0000', 13000]);
});

it('converts an amount into the currency of the project and keeps the surcharge for corrections', function () {
    surcharge('sunday', '19.5583', 'tenant', null, 'amount', 'BAM');
    expect(surchargedTime('2026-12-20'))->toBe(['110.0000', 11000]);
    $entry = TimeEntry::query()->sole();
    app(Surcharges::class)->end(SurchargeRule::query()->sole(), '2026-06-30', $this->controller);
    app(Timesheets::class)->correct($this->controller, $entry, 120, 'One hour was missing');
    expect(Valuation::query()->where('kind', 'sales')->orderBy('id')->get()->map(fn (Valuation $v): array => [$v->rate, $v->amount_minor, $v->base_rate])->all())->toBe([['110.0000', 11000, '100.0000'], ['110.0000', 11000, '100.0000']]);
});

it('tells the customer the surcharge in the report and on the invoice, with the same total', function () {
    surcharge('sunday', '50');
    surchargedTime('2026-12-18', 50);
    surchargedTime('2026-12-20', 50);
    $report = app(Reports::class)->generate($this->project->id, '2026-12-01', '2026-12-31', true, $this->controller);
    $lines = $report->content()['lines'];
    expect(array_column($lines, 'description'))->toBe(['Work', 'Work (Sunday +50 %)'])->and($report->content()['amounts'])->toBe(['EUR' => 20833]);

    $this->actingAs($this->controller)->post('/invoices/from-time', ['project_id' => $this->project->id, 'period_from' => '2026-12-01', 'period_to' => '2026-12-31'])->assertSessionHasNoErrors();
    expect(InvoiceLine::query()->orderBy('position')->get()->map(fn (InvoiceLine $l): array => [$l->description, $l->unit_price, $l->net_minor])->all())
        ->toBe([['1 Consulting', '100.0000', 8333], ['1 Consulting (Sunday +50 %)', '150.0000', 12500]]);
});

it('checks what is entered and who enters it', function () {
    $data = ['kind' => 'night', 'scope' => 'tenant', 'mode' => 'percent', 'value' => '25', 'valid_from' => '2026-12-01'];
    $this->actingAs($this->employee)->post('/rates/surcharges', $data)->assertForbidden();
    $this->actingAs($this->controller)->post('/rates/surcharges', $data)->assertSessionHasErrors('scope');
    $this->post('/rates/surcharges', [...$data, 'scope' => 'work_package', 'scope_id' => strtolower((string) Str::ulid())])->assertSessionHasErrors('scope_id');
    $this->post('/rates/surcharges', [...$data, 'kind' => 'sunday', 'value' => '1000,01'])->assertSessionHasErrors('value');
    $this->post('/rates/surcharges', [...$data, 'kind' => 'sunday', 'mode' => 'amount'])->assertSessionHasErrors('currency');
    $this->post('/rates/surcharges', [...$data, 'kind' => 'sunday', 'value' => '50,5'])->assertSessionHasNoErrors();
    $this->post('/rates/surcharges', [...$data, 'kind' => 'sunday', 'value' => '60'])->assertSessionHasErrors('valid_from');
    $this->get('/rates/surcharges')->assertOk()->assertInertia(fn ($page) => $page->where('rules.0.value', '50.5000'));
});

it('values time later by the rate of the contract it was booked on', function () {
    $contract = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'SOW-1', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    $this->package->update(['contract_id' => $contract->id]);
    RateRule::query()->update(['valid_to' => '2026-01-31']);
    $entry = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-12-18', 60, null);
    app(Timesheets::class)->submitWeek($this->employee, '2026-12-18');
    app(Timesheets::class)->approve($this->controller, [$entry->id]);
    app(Rates::class)->add('contract', $contract->id, '140', 'EUR', '2026-12-01', $this->controller);
    app(TimeValues::class)->valueMissing(app(ApprovedTime::class)->between($this->project->id, '2026-12-01', '2026-12-31'), $this->controller);
    expect(Valuation::query()->where('kind', 'sales')->sole()->rate)->toBe('140.0000');
});

it('claims a surcharge on the invoice only for the hours that had it', function () {
    surcharge('sunday', '50');
    surchargedTime('2026-12-20');
    // The same rate without a surcharge on a Friday.
    $senior = $this->employee = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($senior, Role::query()->where('key', 'employee')->firstOrFail());
    ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $senior->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    app()->forgetScopedInstances();
    app(Rates::class)->add('user', $senior->id, '150', 'EUR', '2026-01-01', $this->controller);
    expect(surchargedTime('2026-12-18', 480))->toBe(['150.0000', 120000]);
    $this->actingAs($this->controller)->post('/invoices/from-time', ['project_id' => $this->project->id, 'period_from' => '2026-12-01', 'period_to' => '2026-12-31'])->assertSessionHasNoErrors();
    expect(InvoiceLine::query()->sole()->only(['description', 'minutes', 'net_minor']))->toBe(['description' => '1 Consulting (Sunday +50 %: 1:00 h)', 'minutes' => 540, 'net_minor' => 135000]);
});

it('pays the holiday of the town of one person, and approved time keeps it when their region changes (S-1856)', function () {
    app(Settings::class)->save('absences', ['region' => 'de_by'], $this->controller, only: true);
    app()->forgetScopedInstances();
    surcharge('saturday', '25');
    surcharge('holiday', '100');
    $region = fn (?string $region, string $from) => $this->actingAs($this->controller)->put("/absences/people/{$this->employee->id}", ['year' => 2026, 'halves' => 40, 'carried_halves' => 0, 'region' => $region, 'region_from' => $from]);
    $region('de_by_augsburg', '2026-07-01')->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    // 8 August 2026 is a Saturday, and a holiday in Augsburg alone.
    expect(surchargedTime('2026-08-08'))->toBe(['200.0000', 20000]);
    $kept = fn (): array => Valuation::query()->orderBy('id')->get()->map(fn (Valuation $v): array => [$v->kind, $v->rate, $v->amount_minor, $v->base_rate, $v->surcharges])->all();
    $before = $kept();

    // Not back past the approved day; from the next day on nothing of it moves.
    $region('de_by', '2026-08-08')->assertSessionHasErrors('region_from');
    $region('de_by', '2026-08-09')->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    expect($kept())->toEqual($before);
    // Also when it is corrected, with a region that says nothing of the town any more.
    RegionChange::query()->delete();
    app()->forgetScopedInstances();
    expect(app(PublicHolidays::class)->isHoliday($this->employee->id, '2026-08-08'))->toBeFalse();
    app(Timesheets::class)->correct($this->controller, TimeEntry::query()->sole(), 120, 'One hour was missing');
    expect(Valuation::query()->where('kind', 'sales')->orderBy('id')->get()->map(fn (Valuation $v): array => [$v->rate, $v->amount_minor])->all())->toBe([['200.0000', 20000], ['200.0000', 20000]]);
});
