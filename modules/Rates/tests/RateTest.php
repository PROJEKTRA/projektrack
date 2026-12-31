<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Domain\Money\Amount;
use App\Models\AppNotification;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use App\Users\UserLinks;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Rates\Contracts\TimeValues;
use Modules\Rates\Domain\EntryRate;
use Modules\Rates\Domain\ExchangeRates;
use Modules\Rates\Domain\JobRole;
use Modules\Rates\Domain\Margins;
use Modules\Rates\Domain\RateRule;
use Modules\Rates\Domain\Rates;
use Modules\Rates\Domain\UserJobRole;
use Modules\Rates\Domain\Valuation;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timesheets;

/*
 * S-0950: rate hierarchy, validity, frozen values.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('rates');
    $this->travelTo('2026-11-05 09:00:00');
    $this->company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $this->project = Project::query()->create(['number' => 'P-00001', 'name' => 'GG', 'company_id' => $this->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $this->contract = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'SOW-2026-03', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    $this->package = app(WorkBreakdown::class)->add($this->project, ['name' => 'Consulting', 'billable' => true, 'contract_id' => $this->contract->id], null);
    $this->employee = rateUser('employee');
    $this->controller = rateUser('controller');
    ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $this->employee->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
});

function rateUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

/** Integration users: the roles may use API tokens (admins grant this). */
function rateApi(string ...$roles): void
{
    foreach ($roles as $role) {
        app(RoleManager::class)->grant(Role::query()->where('key', $role)->firstOrFail(), ['core.api_tokens.manage']);
    }
}

function rate(string $scope, ?string $id, string $rate, string $from = '2026-01-01'): RateRule
{
    return app(Rates::class)->add($scope, $id, $rate, 'EUR', $from, test()->controller);
}

function approve_(string $date, int $minutes): TimeEntry
{
    $entry = app(Timesheets::class)->book(test()->employee, test()->package->id, $date, $minutes, null);
    app(Timesheets::class)->submitWeek(test()->employee, $date);
    app(Timesheets::class)->approve(test()->controller, [$entry->id]);

    return $entry;
}

it('takes the most specific rate', function () {
    $resolve = fn (): array => [app(Rates::class)->resolve($this->employee->id, $this->package->id, '2026-11-03')?->scope, app(Rates::class)->resolve($this->employee->id, $this->package->id, '2026-11-03')?->rate];
    expect($resolve())->toBe([null, null]);
    foreach ([['tenant', null, '70'], ['user', $this->employee->id, '80'], ['company', $this->company->id, '85'], ['project', $this->project->id, '90'], ['contract', $this->contract->id, '95'], ['work_package', $this->package->id, '99.5']] as [$scope, $id, $value]) {
        rate($scope, $id, $value);
        expect($resolve())->toBe([$scope, number_format((float) $value, 4, '.', '')]);
    }
    rate('user', $this->controller->id, '500');
    expect($resolve()[0])->toBe('work_package');
});

it('values each day with the rate of that day', function () {
    rate('tenant', null, '100');
    rate('tenant', null, '110', '2026-11-01');
    expect(RateRule::query()->orderBy('valid_from')->first()?->valid_to?->toDateString())->toBe('2026-10-31');

    approve_('2026-10-31', 90);
    approve_('2026-11-01', 90);
    expect(Valuation::query()->orderBy('amount_minor')->pluck('amount_minor')->all())->toBe([15000, 16500]);
});

it('freezes the value at approval', function () {
    rate('tenant', null, '100');
    $entry = approve_('2026-11-03', 20);
    rate('project', $this->project->id, '200');
    expect(app(TimeValues::class)->of([$entry->id])[$entry->id])->toBe(['rate' => '100.0000', 'currency' => 'EUR', 'minutes' => 20, 'amount_minor' => 3333, 'source' => 'tenant'])
        ->and(fn () => Valuation::query()->sole()->update(['amount_minor' => 1]))->toThrow(LogicException::class)
        ->and(fn () => Valuation::query()->sole()->delete())->toThrow(LogicException::class);

    // A correction keeps the rate of its entry.
    app(Timesheets::class)->correct($this->controller, $entry->refresh(), 80, 'forgot an hour');
    expect(Valuation::query()->sum('amount_minor'))->toEqual(13333)->and(Valuation::query()->count())->toBe(2);
});

it('leaves time without a rate without a value', function () {
    $entry = approve_('2026-11-03', 60);
    expect(app(TimeValues::class)->of([$entry->id]))->toBe([]);
    app(Timesheets::class)->correct($this->controller, $entry->refresh(), 30, 'x');
    expect(Valuation::query()->count())->toBe(0);
});

it('never overlaps and never edits', function () {
    rate('tenant', null, '100', '2026-06-01');
    $this->actingAs($this->controller)->post('/rates', ['scope' => 'tenant', 'rate' => '90', 'currency' => 'EUR', 'valid_from' => '2026-06-01'])->assertSessionHasErrors('valid_from');
    $this->post('/rates', ['scope' => 'tenant', 'rate' => '90,5', 'currency' => 'EUR', 'valid_from' => '2026-07-01'])->assertSessionHasNoErrors();
    $last = RateRule::query()->orderByDesc('valid_from')->firstOrFail();
    expect($last->rate)->toBe('90.5000');
    $first = RateRule::query()->orderBy('valid_from')->firstOrFail();
    $this->post("/rates/{$first->id}/end", ['valid_to' => '2026-12-31'])->assertSessionHasErrors('valid_to');
    $this->post("/rates/{$last->id}/end", ['valid_to' => '2026-06-30'])->assertSessionHasErrors('valid_to');
    $this->post("/rates/{$last->id}/end", ['valid_to' => '2026-12-31'])->assertSessionHasNoErrors();
    expect(app(Rates::class)->resolve($this->employee->id, $this->package->id, '2027-01-01'))->toBeNull();
});

it('refuses wrong input', function (array $changes, string $field) {
    $this->actingAs($this->controller)->post('/rates', array_replace(['scope' => 'tenant', 'rate' => '90', 'currency' => 'EUR', 'valid_from' => '2026-07-01'], $changes))->assertSessionHasErrors($field);
})->with([[['rate' => '-1'], 'rate'], [['rate' => '1e3'], 'rate'], [['currency' => 'XXQ'], 'currency'], [['scope' => 'project'], 'scope_id'], [['scope' => 'user', 'scope_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'], 'scope_id']]);

it('takes the offered currencies, the base currency and those of the projects', function () {
    $this->tenant->update(['base_currency' => 'CHF']);
    Project::query()->whereKey($this->project->id)->update(['currency' => 'GBP']);
    $entry = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 60, null);
    $rule = fn (string $currency): TestResponse => $this->actingAs($this->controller)->post('/rates', ['scope' => 'tenant', 'rate' => '90', 'currency' => $currency, 'valid_from' => '2026-07-01']);
    $fx = fn (string $from): TestResponse => $this->actingAs($this->controller)->post('/rates/exchange', ['from_currency' => $from, 'to_currency' => 'EUR', 'rate' => '0,9', 'rate_date' => '2026-11-01']);
    $own = fn (string $currency): TestResponse => $this->actingAs($this->controller)->post("/rates/entries/{$entry->id}", ['rate' => '150', 'currency' => $currency, 'reason' => 'Agreed special rate for the night shift.']);

    foreach (['BAM', 'USD', 'CHF', 'GBP'] as $currency) {
        $rule($currency)->assertSessionDoesntHaveErrors('currency');
        $fx($currency)->assertSessionDoesntHaveErrors('from_currency');
        $own($currency)->assertSessionDoesntHaveErrors('currency');
    }
    $rule('JPY')->assertSessionHasErrors('currency');
    $fx('JPY')->assertSessionHasErrors('from_currency');
    $own('JPY')->assertSessionHasErrors('currency');
    expect(RateRule::query()->where('currency', 'JPY')->exists())->toBeFalse()
        ->and(EntryRate::query()->where('currency', 'JPY')->exists())->toBeFalse();
});

it('values in the currency of the project with the rate of the day', function () {
    app(Rates::class)->add('tenant', null, '195.583', 'BAM', '2026-01-01', $this->controller);
    $entry = approve_('2026-11-03', 90);
    expect(app(TimeValues::class)->of([$entry->id])[$entry->id])->toBe(['rate' => '100.0000', 'currency' => 'EUR', 'minutes' => 90, 'amount_minor' => 15000, 'source' => 'tenant'])
        ->and(Valuation::query()->sole()->rule_currency)->toBe('BAM')->and(Valuation::query()->sole()->fx_rate)->toBe('0.5112918812');

    app(Rates::class)->add('user', $this->employee->id, '110', 'USD', '2026-01-01', $this->controller);
    $waiting = approve_('2026-11-04', 60);
    expect(app(TimeValues::class)->of([$waiting->id]))->toBe([]);
    $add = fn (array $c): TestResponse => $this->actingAs($this->controller)->post('/rates/exchange', array_replace(['from_currency' => 'USD', 'to_currency' => 'EUR', 'rate' => '0,9', 'rate_date' => '2026-11-01'], $c));
    $add(['rate_date' => '2026-11-05'])->assertSessionHasNoErrors();
    $add([])->assertSessionHasNoErrors();
    $add(['rate' => '9,0'])->assertSessionHasNoErrors();
    $add([])->assertSessionHasNoErrors();
    expect(app(ExchangeRates::class)->on('USD', 'EUR', '2026-11-04')?->isEqualTo('0.9'))->toBeTrue()
        ->and(app(ExchangeRates::class)->on('USD', 'EUR', '2026-12-20'))->toBeNull();
    $add(['rate' => '0', 'rate_date' => '2026-10-01'])->assertSessionHasErrors('rate');
    $add(['from_currency' => 'BAM'])->assertSessionHasErrors('rate');
    $add(['rate_date' => '2026-11-06'])->assertSessionHasErrors('rate_date');
    $row = fn (TimeEntry $e): array => ['id' => $e->id, 'user_id' => $e->user_id, 'work_package_id' => $e->work_package_id, 'project_id' => $e->project_id, 'date' => $e->work_date->toDateString(), 'billable_minutes' => $e->billable_minutes, 'minutes' => $e->duration_minutes, 'corrects' => null];
    expect(app(TimeValues::class)->valueMissing([$row($waiting->refresh())], $this->controller))->toBe(1)
        ->and(app(TimeValues::class)->of([$waiting->id])[$waiting->id]['amount_minor'])->toBe(9900)
        ->and(app(TimeValues::class)->valueMissing([$row($waiting)], $this->controller))->toBe(0);
});

it('values missing hours of a company one request after the other (finance review of 0.31, F5)', function () {
    $first = null;
    Event::listen(TransactionBeginning::class, function () use (&$first): void {
        $first ??= '';
    });
    DB::listen(function (QueryExecuted $query) use (&$first): void {
        $first = $first === '' ? $query->sql : $first;
    });
    // What the other one valued is read only after waiting for it, so nothing is valued twice.
    expect(app(TimeValues::class)->valueMissing([], $this->controller))->toBe(0)
        ->and(preg_replace('/[`"]/', '', (string) $first))->toStartWith('select * from tenants');
});

it('uses the job role of the day between employee and company default', function () {
    $this->actingAs($this->controller);
    foreach (['Junior Consultant', 'Technical Architect'] as $name) {
        $this->post('/rates/job-roles', ['name' => $name])->assertSessionHasNoErrors();
    }
    $this->post('/rates/job-roles', ['name' => 'Junior Consultant'])->assertSessionHasErrors('name');
    [$junior, $architect] = JobRole::query()->orderBy('name')->get()->all();
    $assign = fn (JobRole $r, string $from) => $this->post('/rates/job-roles/assign', ['user_id' => $this->employee->id, 'job_role_id' => $r->id, 'valid_from' => $from]);
    $assign($junior, '2026-01-01')->assertSessionHasNoErrors();
    $assign($architect, '2026-11-01')->assertSessionHasNoErrors();
    $assign($junior, '2026-11-01')->assertSessionHasErrors('valid_from');
    rate('tenant', null, '70');
    rate('job_role', $junior->id, '80');
    rate('job_role', $architect->id, '130');
    $on = fn (string $d): ?string => app(Rates::class)->resolve($this->employee->id, $this->package->id, $d)?->rate;
    expect([$on('2026-10-31'), $on('2026-11-01'), $on('2025-12-31')])->toBe(['80.0000', '130.0000', null]);
    rate('user', $this->employee->id, '99');
    expect($on('2026-11-01'))->toBe('99.0000');
});

it('keeps cost apart, values every worked minute and shows the margin to those who may', function () {
    rate('tenant', null, '100');
    $this->actingAs($this->controller)->post('/rates', ['kind' => 'cost', 'scope' => 'tenant', 'rate' => '40', 'currency' => 'EUR', 'valid_from' => '2026-01-01'])->assertSessionHasNoErrors();
    $entry = approve_('2026-11-03', 90);
    $this->package->update(['billable' => false]);
    approve_('2026-11-04', 60);
    expect(app(TimeValues::class)->of([$entry->id])[$entry->id]['amount_minor'])->toBe(15000)
        ->and(Valuation::query()->where('kind', 'cost')->sum('amount_minor'))->toEqual(10000);

    $row = $this->get('/rates/margin?from=2026-11-01&to=2026-11-30')->assertOk()->inertiaProps('rows.0');
    expect([$row['minutes'], $row['sales_minor'], $row['cost_minor'], $row['margin_minor'], $row['without_sales'], $row['without_cost']])->toBe([150, 15000, 10000, 5000, 0, 0]);

    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['rates.view_cost']);
    app()->forgetScopedInstances();
    $this->get('/rates/margin')->assertForbidden();
    $page = (string) $this->get('/rates')->assertOk()->getContent();
    expect($page)->not->toContain('40.0000');
    $this->post('/rates', ['kind' => 'cost', 'scope' => 'tenant', 'rate' => '1', 'currency' => 'EUR', 'valid_from' => '2026-12-01'])->assertForbidden();
    $this->post('/rates/'.RateRule::query()->where('kind', 'cost')->sole()->id.'/end', ['valid_to' => '2026-12-31'])->assertNotFound();
});

/** @return array<string, mixed>|null the first row of the margin page */
function marginRow(string $from = '2026-11-01', string $to = '2026-11-30'): ?array
{
    return test()->actingAs(test()->controller)->get("/rates/margin?from={$from}&to={$to}")->assertOk()->inertiaProps('rows.0');
}

function costRate(string $rate, string $currency = 'EUR'): RateRule
{
    return app(Rates::class)->add('tenant', null, $rate, $currency, '2026-01-01', test()->controller, 'cost');
}

it('shows no margin while a value or a cost is missing', function () {
    approve_('2026-11-03', 60);
    $short = fn (): array => array_values(array_intersect_key((array) marginRow(), array_flip(['sales_minor', 'cost_minor', 'margin_minor', 'without_sales', 'without_cost'])));
    $value = fn () => $this->actingAs($this->controller)->post('/rates/margin/value', ['from' => '2026-11-01', 'to' => '2026-11-30'])->assertSessionHasNoErrors();
    expect($short())->toBe([0, 0, null, 1, 1]);

    costRate('40');
    $value();
    expect($short())->toBe([0, 4000, null, 1, 0]);

    rate('tenant', null, '100');
    $value();
    expect($short())->toBe([10000, 4000, 6000, 0, 0]);
    $value();
    expect(Valuation::query()->count())->toBe(2);
});

it('shows no margin where only the cost is missing', function () {
    rate('tenant', null, '100');
    approve_('2026-11-03', 60);
    $row = marginRow();
    expect([$row['sales_minor'], $row['margin_minor'], $row['without_sales'], $row['without_cost']])->toBe([10000, null, 0, 1]);
});

it('never adds values of another currency to the margin', function () {
    rate('tenant', null, '100');
    costRate('40');
    approve_('2026-11-03', 60);
    expect(marginRow()['margin_minor'])->toBe(6000);

    // The project changes its currency after the value was frozen; the next entry is valued in the new one.
    $this->project->update(['currency' => 'BAM']);
    approve_('2026-11-04', 60);
    $row = marginRow();
    expect([$row['currency'], $row['minutes'], $row['sales_minor'], $row['cost_minor'], $row['margin_minor'], $row['without_sales'], $row['without_cost']])
        ->toBe(['BAM', 120, 19558, 7823, null, 1, 1]);
    expect(Valuation::query()->where('kind', 'sales')->orderBy('amount_minor')->pluck('currency')->all())->toBe(['EUR', 'BAM']);
});

it('converts cost and value with the fixed rate of BAM and EUR', function () {
    rate('tenant', null, '100');
    costRate('78.2332', 'BAM');
    approve_('2026-11-03', 90);
    $row = marginRow();
    expect([$row['sales_minor'], $row['cost_minor'], $row['margin_minor']])->toBe([15000, 6000, 9000]);

    $this->project->update(['currency' => 'BAM']);
    $bam = approve_('2026-11-04', 60);
    $sales = Valuation::query()->where('kind', 'sales')->where('time_entry_id', $bam->id)->sole();
    // 100.00 EUR are 195.583 BAM, billed as 195.58.
    expect([$sales->rate, $sales->amount_minor, (int) $sales->rule_rate, $sales->rule_currency, $sales->fx_rate])->toBe(['195.5830', 19558, 100, 'EUR', '1.9558300000']);
});

it('counts the last day of the margin and not the day after', function () {
    rate('tenant', null, '100');
    costRate('40');
    approve_('2026-10-31', 60);
    approve_('2026-11-01', 30);

    $minutes = fn (string $from, string $to): ?int => marginRow($from, $to)['minutes'] ?? null;
    expect($minutes('2026-10-01', '2026-10-31'))->toBe(60)
        ->and($minutes('2026-11-01', '2026-11-30'))->toBe(30)
        ->and($minutes('2026-10-31', '2026-10-31'))->toBe(60)
        ->and($minutes('2026-10-31', '2026-11-01'))->toBe(90)
        ->and($minutes('2026-10-01', '2026-10-30'))->toBeNull()
        ->and($minutes('2026-11-02', '2026-11-30'))->toBeNull();
});

it('counts the leap day of the margin', function () {
    rate('tenant', null, '100');
    costRate('40');
    approve_('2028-02-29', 60);

    expect(marginRow('2028-02-01', '2028-02-29')['margin_minor'])->toBe(6000)
        ->and(marginRow('2028-02-29', '2028-02-29')['minutes'])->toBe(60)
        ->and(marginRow('2028-02-01', '2028-02-28'))->toBeNull()
        ->and(marginRow('2028-03-01', '2028-03-31'))->toBeNull();
});

it('takes corrections into the margin with the frozen rate', function () {
    rate('tenant', null, '100');
    costRate('40');
    $entry = approve_('2026-11-03', 60);
    app(Rates::class)->add('project', $this->project->id, '500', 'EUR', '2026-01-01', $this->controller);
    app(Timesheets::class)->correct($this->controller, $entry->refresh(), 30, 'typing error');

    $row = marginRow();
    expect([$row['minutes'], $row['sales_minor'], $row['cost_minor'], $row['margin_minor']])->toBe([30, 5000, 2000, 3000]);
});

it('shows no margin at a fixed price', function () {
    rate('tenant', null, '100');
    costRate('40');
    approve_('2026-11-03', 60);
    $this->project->update(['billing_model' => 'fixed_price']);
    expect(marginRow()['margin_minor'])->toBeNull();
});

it('keeps margins and their values in the tenant', function () {
    $entry = approve_('2026-11-03', 60);
    rate('tenant', null, '100');
    $other = Tenant::factory()->withDomain('other.test')->create();
    $foreign = app(TenantContext::class)->run($other, function (): User {
        app(TenantModules::class)->enable('rates');
        app()->forgetScopedInstances();
        $user = rateUser('controller');
        app(Rates::class)->add('tenant', null, '999', 'EUR', '2026-01-01', $user);

        return $user;
    });
    app()->forgetScopedInstances();

    $this->actingAs($foreign)->get('http://other.test/rates/margin?from=2026-11-01&to=2026-11-30')->assertOk()->assertInertia(fn ($p) => $p->has('rows', 0));
    $this->post('http://other.test/rates/margin/value', ['from' => '2026-11-01', 'to' => '2026-11-30'])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    expect(Valuation::query()->count())->toBe(0);

    app()->forgetScopedInstances();
    $this->actingAs($this->controller)->post('http://localhost/rates/margin/value', ['from' => '2026-11-01', 'to' => '2026-11-30'])->assertSessionHasNoErrors();
    expect(app(TimeValues::class)->of([$entry->id])[$entry->id]['amount_minor'])->toBe(10000);
});

it('is for those who manage rates, in their tenant', function () {
    $this->actingAs($this->employee)->get('/rates')->assertForbidden();
    $this->actingAs(rateUser('project_lead'))->get('/rates')->assertForbidden();
    $rule = rate('tenant', null, '100');
    app(TenantContext::class)->run(Tenant::factory()->create(), fn () => expect(RateRule::query()->count())->toBe(0));
    $this->actingAs($this->controller)->get('/rates')->assertOk()->assertSee($rule->id);
});

it('values a contract rate above the role rate and the default and stores its source', function () {
    $role = JobRole::query()->create(['name' => 'Senior IT Project Lead']);
    UserJobRole::query()->create(['user_id' => $this->employee->id, 'job_role_id' => $role->id, 'valid_from' => '2026-01-01']);
    rate('tenant', null, '70');
    rate('job_role', $role->id, '100');
    $before = approve_('2026-11-02', 60);
    $contract = rate('contract', $this->contract->id, '95');
    $entry = approve_('2026-11-03', 60);

    expect(app(TimeValues::class)->of([$before->id])[$before->id])->toBe(['rate' => '100.0000', 'currency' => 'EUR', 'minutes' => 60, 'amount_minor' => 10000, 'source' => 'job_role'])
        ->and(app(TimeValues::class)->of([$entry->id])[$entry->id])->toBe(['rate' => '95.0000', 'currency' => 'EUR', 'minutes' => 60, 'amount_minor' => 9500, 'source' => 'contract'])
        ->and(Valuation::query()->where('kind', 'sales')->where('time_entry_id', $entry->id)->sole()->rate_rule_id)->toBe($contract->id);
});

it('holds a cost rate at every level apart from the sales rate', function () {
    $role = JobRole::query()->create(['name' => 'Technical Architect']);
    UserJobRole::query()->create(['user_id' => $this->employee->id, 'job_role_id' => $role->id, 'valid_from' => '2026-01-01']);
    rate('tenant', null, '100');
    $cost = fn (): array => [app(Rates::class)->resolve($this->employee->id, $this->package->id, '2026-11-03', 'cost')?->scope, app(Rates::class)->resolve($this->employee->id, $this->package->id, '2026-11-03', 'cost')?->rate];
    $levels = [['tenant', null, '30'], ['job_role', $role->id, '40'], ['user', $this->employee->id, '45'], ['company', $this->company->id, '50'], ['project', $this->project->id, '55'], ['contract', $this->contract->id, '60'], ['work_package', $this->package->id, '65']];
    foreach ($levels as [$scope, $id, $value]) {
        app(Rates::class)->add($scope, $id, $value, 'EUR', '2026-01-01', $this->controller, 'cost');
        expect($cost())->toBe([$scope, "{$value}.0000"])
            ->and(app(Rates::class)->resolve($this->employee->id, $this->package->id, '2026-11-03')?->rate)->toBe('100.0000');
    }

    $entry = approve_('2026-11-03', 90);
    expect(Valuation::query()->where('time_entry_id', $entry->id)->orderBy('kind')->get()->map(fn (Valuation $v): array => [$v->kind, $v->source, $v->amount_minor])->all())
        ->toBe([['cost', 'work_package', 9750], ['sales', 'tenant', 15000]]);
});

it('seeds the demo rates of the three job roles', function () {
    $demo = Tenant::factory()->create(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    $this->artisan('projektrack:demo', ['tenant' => $demo->slug])->assertSuccessful();

    $rates = app(TenantContext::class)->run($demo, fn (): array => RateRule::query()->where('kind', 'sales')->where('scope', 'job_role')->get()
        ->mapWithKeys(fn (RateRule $r): array => [(string) JobRole::query()->find($r->scope_id)?->name => $r->rate])->all());
    app(TenantContext::class)->set($this->tenant);

    expect($rates)->toEqual(['Junior Consultant' => '80.0000', 'Senior IT Project Lead' => '100.0000', 'Technical Architect' => '130.0000']);
});

it('values by a rate that ended in the past only up to its last day (QA-07)', function () {
    rate('tenant', null, '100');
    $this->actingAs($this->controller)->post('/rates', ['scope' => 'project', 'scope_id' => $this->project->id, 'rate' => '150', 'currency' => 'EUR', 'valid_from' => '2026-01-01', 'valid_to' => '2026-03-31'])->assertSessionHasNoErrors();
    $project = RateRule::query()->where('scope', 'project')->sole();
    // The form takes no end date: a rule starts open.
    expect($project->valid_to)->toBeNull();
    $frozen = approve_('2026-08-03', 60);

    $this->post("/rates/{$project->id}/end", ['valid_to' => '2026-06-30'])->assertSessionHasNoErrors();
    $this->post("/rates/{$project->id}/end", ['valid_to' => '2025-12-31'])->assertSessionHasErrors('valid_to');
    $last = approve_('2026-06-30', 60);
    $after = approve_('2026-07-01', 60);

    expect(app(TimeValues::class)->of([$last->id])[$last->id]['amount_minor'])->toBe(15000)
        ->and(app(TimeValues::class)->of([$after->id])[$after->id])->toMatchArray(['amount_minor' => 10000, 'source' => 'tenant'])
        // Values frozen before the end stay as they were.
        ->and(app(TimeValues::class)->of([$frozen->id])[$frozen->id])->toMatchArray(['amount_minor' => 15000, 'source' => 'project']);

    // Without a rule of a less specific scope the time after the end has no value, shown as missing.
    RateRule::query()->where('scope', 'tenant')->update(['valid_to' => '2026-06-30']);
    $none = approve_('2026-07-02', 60);
    expect(app(TimeValues::class)->of([$none->id]))->toBe([]);
});

it('values rates and hours above 99999 exactly in minor units (QA-07)', function () {
    $this->actingAs($this->controller)->post('/rates', ['scope' => 'tenant', 'rate' => '123456,7891', 'currency' => 'EUR', 'valid_from' => '2026-01-01'])->assertSessionHasNoErrors();
    $this->post('/rates', ['scope' => 'tenant', 'rate' => '99999999999', 'currency' => 'EUR', 'valid_from' => '2026-02-01'])->assertSessionHasErrors('rate');
    $entry = approve_('2026-11-03', 1440);
    // 24 hours at 123456.7891 are 2962962.9384, billed as 2962962.94.
    expect(app(TimeValues::class)->of([$entry->id])[$entry->id])->toMatchArray(['rate' => '123456.7891', 'amount_minor' => 296296294]);

    // The highest rate the form takes: one hour is the largest amount a value holds, a whole day is more.
    rate('user', $this->employee->id, '9999999999.9999');
    $hour = approve_('2026-11-04', 60);
    $day = approve_('2026-11-05', 1440);
    expect(app(TimeValues::class)->of([$hour->id])[$hour->id]['amount_minor'])->toBe(Amount::MAX_MINOR)
        ->and(app(TimeValues::class)->of([$day->id]))->toBe([])
        ->and($day->refresh()->status)->toBe('approved');
});

it('keeps approval working when a converted rate is too large to hold (QA-07)', function () {
    Log::spy();
    app(Rates::class)->add('tenant', null, '9999999999.9999', 'USD', '2026-01-01', $this->controller);
    $exchange = fn (string $rate): TestResponse => $this->actingAs($this->controller)->post('/rates/exchange', ['from_currency' => 'USD', 'to_currency' => 'EUR', 'rate' => $rate, 'rate_date' => '2026-11-01']);
    $exchange('1000000,0001')->assertSessionHasErrors('rate');
    $exchange('999999999')->assertSessionHasErrors('rate');
    $exchange('1000000')->assertSessionHasNoErrors();

    $entry = approve_('2026-11-03', 1440);
    // Approved, but without a value: shown as missing instead of a failed approval.
    expect($entry->refresh()->status)->toBe('approved')->and(app(TimeValues::class)->of([$entry->id]))->toBe([]);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => ($context['reason'] ?? null) === 'too_large' && ($context['entry'] ?? null) === $entry->id)->atLeast()->once();
});

it('values a converted rate up to what a rate holds, and neither sales nor cost beyond (QA-07)', function () {
    $this->package->update(['billable' => false]);
    foreach (['sales', 'cost'] as $kind) {
        app(Rates::class)->add('tenant', null, '9999999999.9999', 'USD', '2026-01-01', $this->controller, $kind);
    }
    $exchange = fn (string $rate, string $date) => $this->actingAs($this->controller)->post('/rates/exchange', ['from_currency' => 'USD', 'to_currency' => 'EUR', 'rate' => $rate, 'rate_date' => $date])->assertSessionHasNoErrors();
    // 9999999999.9999 x 100000 = 999999999999999.99, the last rate below 10^15; x 100000.0001 is above.
    $exchange('100000', '2026-11-03');
    $exchange('100000.0001', '2026-11-04');
    $value = fn (TimeEntry $e): array => Valuation::query()->where('time_entry_id', $e->id)->orderBy('kind')->get()->map(fn (Valuation $v): array => [$v->kind, $v->amount_minor])->all();

    // Not billable: no sales minutes, so only the rate decides; the cost of an hour is beyond any amount.
    $last = approve_('2026-11-03', 60);
    $beyond = approve_('2026-11-04', 60);
    expect($value($last))->toBe([['sales', 0]])
        ->and(Valuation::query()->where('time_entry_id', $last->id)->sole()->fx_rate)->toBe('100000.0000000000')
        ->and($value($beyond))->toBe([]);
});

it('tells other modules the job role of a person on each day, as the rates find it (S-0953)', function () {
    $consultant = JobRole::query()->create(['name' => 'Junior Consultant']);
    $architect = JobRole::query()->create(['name' => 'Technical Architect']);
    UserJobRole::query()->create(['user_id' => $this->employee->id, 'job_role_id' => $consultant->id, 'valid_from' => '2026-01-01', 'valid_to' => '2026-10-15']);
    UserJobRole::query()->create(['user_id' => $this->employee->id, 'job_role_id' => $architect->id, 'valid_from' => '2026-10-16']);
    $days = [['user_id' => $this->employee->id, 'date' => '2025-12-31'], ['user_id' => $this->employee->id, 'date' => '2026-10-15'], ['user_id' => $this->employee->id, 'date' => '2026-10-16'], ['user_id' => $this->controller->id, 'date' => '2026-10-16']];

    expect(app(TimeValues::class)->jobRoles($days))->toBe([$this->employee->id => ['2026-10-15' => 'Junior Consultant', '2026-10-16' => 'Technical Architect']]);
});

it('takes the rate of the job role inside a project and a contract (BL-038)', function () {
    $senior = JobRole::query()->create(['name' => 'Senior']);
    UserJobRole::query()->create(['user_id' => $this->employee->id, 'job_role_id' => $senior->id, 'valid_from' => '2026-01-01']);
    $other = rateUser('employee');
    $resolve = fn (User $user): ?string => app(Rates::class)->resolve($user->id, $this->package->id, '2026-11-03')?->rate;
    rate('project', $this->project->id, '90');
    app(Rates::class)->add('project', $this->project->id, '120', 'EUR', '2026-01-01', $this->controller, 'sales', $senior->id);
    expect([$resolve($this->employee), $resolve($other)])->toBe(['120.0000', '90.0000']);

    app(Rates::class)->add('contract', $this->contract->id, '130', 'EUR', '2026-01-01', $this->controller, 'sales', $senior->id);
    expect([$resolve($this->employee), $resolve($other)])->toBe(['130.0000', '90.0000']);

    // A new rate of the role ends only the rate of the role, not the one for everybody.
    $this->actingAs($this->controller)->post('/rates', ['scope' => 'project', 'scope_id' => $this->project->id, 'job_role_id' => $senior->id, 'rate' => '125', 'currency' => 'EUR', 'valid_from' => '2026-11-01'])->assertSessionHasNoErrors();
    expect(RateRule::query()->where('scope', 'project')->whereNull('job_role_id')->sole()->valid_to)->toBeNull()
        ->and(RateRule::query()->where('scope', 'project')->where('job_role_id', $senior->id)->whereNull('valid_to')->sole()->rate)->toBe('125.0000');
    $this->post('/rates', ['scope' => 'project', 'scope_id' => $this->project->id, 'job_role_id' => '01JZZZZZZZZZZZZZZZZZZZZZZZ', 'rate' => '1', 'currency' => 'EUR', 'valid_from' => '2026-11-02'])->assertSessionHasErrors('job_role_id');
});

it('ends a job role on a day, and later time takes the rates without it (BL-038)', function () {
    $senior = JobRole::query()->create(['name' => 'Senior']);
    $assignment = UserJobRole::query()->create(['user_id' => $this->employee->id, 'job_role_id' => $senior->id, 'valid_from' => '2026-01-01']);
    rate('tenant', null, '70');
    rate('job_role', $senior->id, '100');

    $this->actingAs(rateUser('employee'))->post("/rates/job-roles/{$assignment->id}/end", ['valid_to' => '2026-10-31'])->assertForbidden();
    $this->actingAs($this->controller)->post("/rates/job-roles/{$assignment->id}/end", ['valid_to' => '2025-12-31'])->assertSessionHasErrors('valid_to');
    $this->post("/rates/job-roles/{$assignment->id}/end", ['valid_to' => '2026-10-31'])->assertSessionHasNoErrors();

    expect(app(Rates::class)->resolve($this->employee->id, $this->package->id, '2026-10-31')?->rate)->toBe('100.0000')
        ->and(app(Rates::class)->resolve($this->employee->id, $this->package->id, '2026-11-03')?->rate)->toBe('70.0000')
        ->and(AuditEntry::query()->where('action', 'rates.job_role.ended')->sole()->contextData())->toMatchArray(['valid_to' => '2026-10-31']);
});

it('sets the rate of one entry before approval, only with its own permission (BL-038)', function () {
    rate('tenant', null, '70');
    $entry = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 60, null);
    $data = ['rate' => '150', 'currency' => 'EUR', 'reason' => 'Agreed special rate for the night shift.'];

    $this->actingAs(rateUser('employee'))->post("/rates/entries/{$entry->id}", $data)->assertForbidden();
    $this->actingAs($this->controller)->post("/rates/entries/{$entry->id}", $data)->assertSessionHasNoErrors();
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');
    app(Timesheets::class)->approve($this->controller, [$entry->id]);

    $value = Valuation::query()->where('kind', 'sales')->where('time_entry_id', $entry->id)->sole();
    expect([$value->source, $value->rate, $value->amount_minor])->toBe(['entry', '150.0000', 15000])
        ->and(AuditEntry::query()->where('action', 'rates.entry_rate.set')->sole()->contextData())->toMatchArray(['rate' => '150', 'reason' => $data['reason']]);
    // Approved time keeps its value.
    $this->post("/rates/entries/{$entry->id}", [...$data, 'rate' => '10'])->assertSessionHasErrors('rate');
});

it('refuses the rate of an entry whose approval lands between the check and the write (BL-038)', function () {
    rate('tenant', null, '70');
    $entry = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 60, null);
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');
    $done = false;
    // One connection cannot run two requests; the approval is made to land right before the row is written.
    EntryRate::creating(function () use ($entry, &$done): void {
        if (! $done) {
            $done = true;
            app(Timesheets::class)->approve($this->controller, [$entry->id]);
        }
    });

    expect(fn () => app(Rates::class)->setEntryRate($entry->id, '150', 'EUR', 'Agreed special rate for the night.', $this->controller))->toThrow(ValidationException::class);
    // Refused, or valued at the rate of the entry: never a rate of the entry next to a value without it.
    $sales = Valuation::query()->where('kind', 'sales')->where('time_entry_id', $entry->id)->first();
    expect(EntryRate::query()->count() === 0 || $sales?->source === 'entry')->toBeTrue();
});

it('takes two first rates of one entry at the same time without an error (BL-038)', function () {
    $entry = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 60, null);
    $done = false;
    // The other request wrote its row after this one looked and found none, right before this insert.
    EntryRate::creating(function () use ($entry, &$done): void {
        if (! $done) {
            $done = true;
            DB::table('entry_rates')->insert(['id' => strtolower((string) Str::ulid()), 'tenant_id' => app(TenantContext::class)->id(), 'time_entry_id' => $entry->id, 'rate' => '120', 'currency' => 'EUR', 'reason' => 'The other request was first.', 'set_by' => $this->controller->id, 'created_at' => now(), 'updated_at' => now()]);
        }
    });

    // Taken over the row of the other (a second connection), or a clear refusal to try again (one connection): never a server error.
    try {
        $row = app(Rates::class)->setEntryRate($entry->id, '150', 'EUR', 'Agreed special rate for the night.', $this->controller);
        expect(EntryRate::query()->sole()->id)->toBe($row->id);
    } catch (ValidationException $e) {
        expect($e->errors())->toBe(['rate' => [__('rates:errors.entry_rate_busy')]]);
    }
    $this->actingAs($this->controller)->post("/rates/entries/{$entry->id}", ['rate' => '150', 'currency' => 'EUR', 'reason' => 'Agreed special rate for the night.'])->assertSessionHasNoErrors();
    expect(EntryRate::query()->sole()->rate)->toBe('150.0000');
});

it('drops the rate of an entry that is emptied or joined into another, with an audit entry (BL-038)', function () {
    $set = fn (string $id) => app(Rates::class)->setEntryRate($id, '150', 'EUR', 'Agreed special rate for the night shift.', $this->controller);
    $entry = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 60, null);
    $set($entry->id);
    app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 0, null);
    expect(EntryRate::query()->count())->toBe(0)
        ->and(AuditEntry::query()->where('action', 'rates.entry_rate.dropped')->sole()->contextData())->toMatchArray(['entry' => $entry->id, 'cause' => 'emptied', 'rate' => '150.0000']);

    // A cell submitted, booked again and then rejected becomes one entry: neither rate is carried onto the joined minutes.
    $submitted = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-04', 60, null);
    $set($submitted->id);
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-04');
    $later = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-04', 30, null);
    $set($later->id);
    app(Timesheets::class)->reject($this->controller, [$submitted->id], 'Please describe the work.');

    expect($submitted->refresh()->duration_minutes)->toBe(90)
        ->and(EntryRate::query()->count())->toBe(0)
        ->and(AuditEntry::query()->where('action', 'rates.entry_rate.dropped')->get()->map(fn (AuditEntry $a): string => $a->contextData()['cause'])->sort()->values()->all())->toBe(['emptied', 'joined', 'merged']);
});

it('never keeps the rate of an entry that is gone: the database refuses to delete the entry first (BL-038)', function () {
    $entry = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 60, null);
    app(Rates::class)->setEntryRate($entry->id, '150', 'EUR', 'Agreed special rate for the night shift.', $this->controller);

    // In a savepoint of its own: PostgreSQL ends the whole transaction after a refused statement.
    expect(fn () => DB::transaction(fn () => DB::table('time_entries')->where('id', $entry->id)->delete()))->toThrow(QueryException::class)
        ->and(EntryRate::query()->count())->toBe(1);
});

it('shows value, cost and margin of every entry (BL-038)', function () {
    rate('tenant', null, '100');
    app(Rates::class)->add('tenant', null, '60', 'EUR', '2026-01-01', $this->controller, 'cost');
    $entry = approve_('2026-11-03', 90);

    expect(app(Margins::class)->entries('2026-11-01', '2026-11-30'))->toHaveCount(1)
        ->and(app(Margins::class)->entries('2026-11-01', '2026-11-30')[0])->toMatchArray(['id' => $entry->id, 'minutes' => 90, 'sales_minor' => 15000, 'cost_minor' => 9000, 'margin_minor' => 6000]);
    expect($this->actingAs($this->controller)->get('/rates/margin?from=2026-11-01&to=2026-11-30')->inertiaProps('entries.0.margin_minor'))->toBe(6000);
});

it('reads the entries of the margin with a fixed number of queries, the limit in the database (BL-038)', function () {
    rate('tenant', null, '100');
    approve_('2026-11-03', 60);
    approve_('2026-11-04', 30);
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(Margins::class)->entries('2026-11-01', '2026-11-30');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $before = $count();
    foreach (range(1, 5) as $i) {
        Project::query()->create(['number' => "P-0010{$i}", 'name' => "More {$i}", 'company_id' => $this->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    }

    expect($count())->toBe($before)
        ->and(app(Margins::class)->entries('2026-11-01', '2026-11-30', 1))->toHaveCount(1)
        ->and(app(Margins::class)->entries('2026-11-01', '2026-11-30', 1)[0]['minutes'])->toBe(60);
});

it('reads the projects once for both tables of the margin page (performance budget)', function () {
    rate('tenant', null, '100');
    approve_('2026-11-03', 60);
    $margins = app(Margins::class);
    DB::flushQueryLog();
    DB::enableQueryLog();
    $margins->between('2026-11-01', '2026-11-30');
    $entries = $margins->entries('2026-11-01', '2026-11-30');
    DB::disableQueryLog();

    expect(collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'from "projects"') || str_contains($q['query'], 'from `projects`'))->count())->toBe(1)
        ->and($entries[0])->toMatchArray(['date' => '2026-11-03', 'minutes' => 60]);
});

it('sets the rate of an entry and ends a job role by the API only with scope and permission (BL-038)', function () {
    rate('tenant', null, '70');
    $entry = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 60, null);
    $senior = JobRole::query()->create(['name' => 'Senior']);
    $assignment = UserJobRole::query()->create(['user_id' => $this->employee->id, 'job_role_id' => $senior->id, 'valid_from' => '2026-01-01']);
    $data = ['rate' => '150', 'currency' => 'EUR', 'reason' => 'Agreed special rate for the night shift.'];
    $token = fn (User $user, array $scopes): string => app(ApiTokens::class)->create($user, 't', $scopes, 30)['secret'];
    rateApi('controller', 'employee');
    $entryUrl = "/api/v1/rates/entries/{$entry->id}";
    $endUrl = "/api/v1/rates/job-roles/{$assignment->id}/end";

    $read = $token($this->controller, ['timesheets:read']);
    $this->withToken($read)->postJson($entryUrl, $data)->assertForbidden();
    $this->withToken($read)->postJson($endUrl, ['valid_to' => '2026-10-31'])->assertForbidden();
    app('auth')->forgetGuards();
    $employee = $token($this->employee, ['rates:write']);
    $this->withToken($employee)->postJson($entryUrl, $data)->assertForbidden();
    $this->withToken($employee)->postJson($endUrl, ['valid_to' => '2026-10-31'])->assertForbidden();
    expect(EntryRate::query()->count())->toBe(0)->and($assignment->refresh()->valid_to)->toBeNull();

    app('auth')->forgetGuards();
    $write = $token($this->controller, ['rates:write']);
    // An identifier in capitals is the same identifier.
    $this->withToken($write)->postJson('/api/v1/rates/entries/'.strtoupper($entry->id), $data)->assertOk()->assertJsonPath('entry', $entry->id);
    $this->withToken($write)->postJson('/api/v1/rates/job-roles/'.strtoupper($assignment->id).'/end', ['valid_to' => '2026-10-31'])->assertOk()->assertJsonPath('id', $assignment->id);
    expect(EntryRate::query()->sole()->rate)->toBe('150.0000')->and($assignment->refresh()->valid_to?->toDateString())->toBe('2026-10-31')
        ->and(AuditEntry::query()->where('action', 'rates.job_role.ended')->sole()->contextData())->toMatchArray(['valid_to' => '2026-10-31', 'previous_valid_to' => null]);

    // Approved time keeps its value.
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');
    app(Timesheets::class)->approve($this->controller, [$entry->id]);
    $this->withToken($write)->postJson($entryUrl, [...$data, 'rate' => '10'])->assertUnprocessable()->assertJsonValidationErrors('rate');
    expect(EntryRate::query()->sole()->rate)->toBe('150.0000');
});

it('ends a job role by the API, as in the web, only with the right to see sales rates (BL-038)', function () {
    $senior = JobRole::query()->create(['name' => 'Senior']);
    $assignment = UserJobRole::query()->create(['user_id' => $this->employee->id, 'job_role_id' => $senior->id, 'valid_from' => '2026-01-01']);
    rateApi('controller');
    $write = app(ApiTokens::class)->create($this->controller, 't', ['rates:write'], 30)['secret'];
    // The token itself works.
    $this->withToken($write)->postJson("/api/v1/rates/job-roles/{$assignment->id}/end", ['valid_to' => '2026-12-31'])->assertOk();
    app('auth')->forgetGuards();
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['rates.view_sales']);
    app()->forgetScopedInstances();

    $this->withToken($write)->postJson("/api/v1/rates/job-roles/{$assignment->id}/end", ['valid_to' => '2026-10-31'])->assertForbidden();
    app('auth')->forgetGuards();
    $this->actingAs($this->controller)->post("/rates/job-roles/{$assignment->id}/end", ['valid_to' => '2026-10-31'])->assertForbidden();
    expect($assignment->refresh()->valid_to?->toDateString())->toBe('2026-12-31');
});

it('sets the rate of an entry by the web and the API only with the right to see sales rates as well (BL-038)', function () {
    $entry = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 60, null);
    $data = ['rate' => '150', 'currency' => 'EUR', 'reason' => 'Agreed special rate for the night shift.'];
    rateApi('controller');
    $write = app(ApiTokens::class)->create($this->controller, 't', ['rates:write'], 30)['secret'];
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['rates.view_sales']);
    app()->forgetScopedInstances();

    $this->withToken($write)->postJson("/api/v1/rates/entries/{$entry->id}", $data)->assertForbidden();
    app('auth')->forgetGuards();
    $this->actingAs($this->controller->refresh())->post("/rates/entries/{$entry->id}", $data)->assertForbidden();
    expect(EntryRate::query()->count())->toBe(0);
});

it('refuses the rate of an entry and the end of a role of another tenant, without a row or an audit entry (BL-038)', function () {
    $entry = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 60, null);
    $senior = JobRole::query()->create(['name' => 'Senior']);
    $assignment = UserJobRole::query()->create(['user_id' => $this->employee->id, 'job_role_id' => $senior->id, 'valid_from' => '2026-01-01']);
    $other = Tenant::factory()->withDomain('other.test')->create();
    [$foreign, $secret] = app(TenantContext::class)->run($other, function (): array {
        app(TenantModules::class)->enable('rates');
        app()->forgetScopedInstances();
        rateApi('controller');
        $user = rateUser('controller');

        return [$user, app(ApiTokens::class)->create($user, 't', ['rates:write'], 30)['secret']];
    });
    app()->forgetScopedInstances();
    $data = ['rate' => '150', 'currency' => 'EUR', 'reason' => 'Agreed special rate for the night shift.'];

    $this->actingAs($foreign)->post("http://other.test/rates/entries/{$entry->id}", $data)->assertNotFound();
    $this->post("http://other.test/rates/job-roles/{$assignment->id}/end", ['valid_to' => '2026-10-31'])->assertNotFound();
    app('auth')->forgetGuards();
    $this->withToken($secret)->postJson("http://other.test/api/v1/rates/entries/{$entry->id}", $data)->assertNotFound();
    $this->withToken($secret)->postJson("http://other.test/api/v1/rates/job-roles/{$assignment->id}/end", ['valid_to' => '2026-10-31'])->assertNotFound();

    app(TenantContext::class)->set($this->tenant);
    expect(EntryRate::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and($assignment->refresh()->valid_to)->toBeNull()
        ->and(AuditEntry::query()->withoutGlobalScopes()->whereIn('action', ['rates.entry_rate.set', 'rates.job_role.ended'])->count())->toBe(0);
});

it('ends a job role only inside its days, also on a leap day, and names the end it had (BL-038)', function () {
    $senior = JobRole::query()->create(['name' => 'Senior']);
    $assignment = UserJobRole::query()->create(['user_id' => $this->employee->id, 'job_role_id' => $senior->id, 'valid_from' => '2026-01-01', 'valid_to' => '2028-12-31']);
    $this->actingAs($this->controller)->post("/rates/job-roles/{$assignment->id}/end", ['valid_to' => '2029-01-01'])->assertSessionHasErrors('valid_to');
    $this->post("/rates/job-roles/{$assignment->id}/end", ['valid_to' => '2028-02-30'])->assertSessionHasErrors('valid_to');
    $this->post("/rates/job-roles/{$assignment->id}/end", ['valid_to' => '2028-02-29'])->assertSessionHasNoErrors();

    expect($assignment->refresh()->valid_to?->toDateString())->toBe('2028-02-29')
        ->and(AuditEntry::query()->where('action', 'rates.job_role.ended')->sole()->contextData())->toMatchArray(['valid_to' => '2028-02-29', 'previous_valid_to' => '2028-12-31']);
    // Not past the end it has now.
    $this->post("/rates/job-roles/{$assignment->id}/end", ['valid_to' => '2028-03-01'])->assertSessionHasErrors('valid_to');
});

it('values odd minutes at an odd rate exactly, half up (BL-038)', function () {
    rate('tenant', null, '99.9999');
    $entry = approve_('2026-11-03', 37);

    // 37 / 60 * 99.9999 = 61.666605 EUR.
    expect(app(TimeValues::class)->of([$entry->id])[$entry->id]['amount_minor'])->toBe(6167);
});

it('values the rate of an entry for sales only, the cost stays with the cost rates (BL-038)', function () {
    rate('tenant', null, '70');
    app(Rates::class)->add('tenant', null, '60', 'EUR', '2026-01-01', $this->controller, 'cost');
    $entry = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 60, null);
    app(Rates::class)->setEntryRate($entry->id, '150', 'EUR', 'Agreed special rate for the night shift.', $this->controller);
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');
    app(Timesheets::class)->approve($this->controller, [$entry->id]);

    $value = fn (string $kind): array => Valuation::query()->where('kind', $kind)->sole()->only(['source', 'rate', 'amount_minor']);
    expect($value('sales'))->toBe(['source' => 'entry', 'rate' => '150.0000', 'amount_minor' => 15000])
        ->and($value('cost'))->toBe(['source' => 'tenant', 'rate' => '60.0000', 'amount_minor' => 6000]);

    // A correction keeps the rate of the entry.
    app(Timesheets::class)->correct($this->controller, $entry->refresh(), 90, 'Forgot half an hour.');
    expect(Valuation::query()->where('kind', 'sales')->sum('amount_minor'))->toEqual(22500)
        ->and(Valuation::query()->where('kind', 'sales')->pluck('source')->unique()->values()->all())->toBe(['entry']);
});

it('values the rate of an entry in another currency only with a rate of the day, never with another rate (BL-038)', function () {
    rate('tenant', null, '70');
    $set = function (string $date): TimeEntry {
        $entry = app(Timesheets::class)->book($this->employee, $this->package->id, $date, 60, null);
        app(Rates::class)->setEntryRate($entry->id, '110', 'USD', 'Agreed in the currency of the customer.', $this->controller);
        app(Timesheets::class)->submitWeek($this->employee, $date);
        app(Timesheets::class)->approve($this->controller, [$entry->id]);

        return $entry;
    };

    $waiting = $set('2026-11-03');
    expect(app(TimeValues::class)->of([$waiting->id]))->toBe([]);

    $this->actingAs($this->controller)->post('/rates/exchange', ['from_currency' => 'USD', 'to_currency' => 'EUR', 'rate' => '0,9', 'rate_date' => '2026-11-01'])->assertSessionHasNoErrors();
    $valued = $set('2026-11-04');
    expect(app(TimeValues::class)->of([$valued->id])[$valued->id])->toMatchArray(['rate' => '99.0000', 'currency' => 'EUR', 'amount_minor' => 9900, 'source' => 'entry']);
});

it('values the days of a job role that ends mid-month apart from the days after it (BL-038)', function () {
    $senior = JobRole::query()->create(['name' => 'Senior']);
    $assignment = UserJobRole::query()->create(['user_id' => $this->employee->id, 'job_role_id' => $senior->id, 'valid_from' => '2026-01-01']);
    rate('tenant', null, '70');
    rate('job_role', $senior->id, '100');
    app(Rates::class)->endJobRole($assignment, '2026-10-15', $this->controller);

    $before = approve_('2026-10-15', 60);
    $after = approve_('2026-10-16', 60);
    $values = app(TimeValues::class)->of([$before->id, $after->id]);

    expect([$values[$before->id]['amount_minor'], $values[$before->id]['source']])->toBe([10000, 'job_role'])
        ->and([$values[$after->id]['amount_minor'], $values[$after->id]['source']])->toBe([7000, 'tenant']);
});

it('lists time not approved yet with its own rate, only to those who may set it (BL-038)', function () {
    rate('tenant', null, '70');
    $open = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 60, null);
    app(Rates::class)->setEntryRate($open->id, '150', 'EUR', 'Agreed special rate for the night shift.', $this->controller);
    $plain = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-04', 30, null);
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-04');
    $done = approve_('2026-11-10', 45);

    $page = $this->actingAs($this->controller)->get('/rates/margin?from=2026-11-01&to=2026-11-30')->assertOk();
    expect($page->inertiaProps('canOverride'))->toBeTrue()
        ->and(array_column($page->inertiaProps('open'), 'id'))->toBe([$open->id, $plain->id])
        ->and($page->inertiaProps('open.0'))->toMatchArray(['date' => '2026-11-03', 'user' => $this->employee->name, 'project' => 'P-00001', 'currency' => 'EUR', 'minutes' => 60, 'status' => 'submitted', 'rate' => '150.0000', 'rate_currency' => 'EUR', 'reason' => 'Agreed special rate for the night shift.'])
        ->and($page->inertiaProps('open.1'))->toMatchArray(['status' => 'submitted', 'rate' => null])
        ->and(array_column($page->inertiaProps('entries'), 'id'))->toBe([$done->id]);
    // Outside the period nothing is listed.
    expect($this->get('/rates/margin?from=2026-12-01&to=2026-12-31')->inertiaProps('open'))->toBe([]);

    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['rates.override_entry']);
    app()->forgetScopedInstances();
    $page = $this->actingAs($this->controller->refresh())->get('/rates/margin?from=2026-11-01&to=2026-11-30')->assertOk();
    expect($page->inertiaProps('canOverride'))->toBeFalse()->and($page->inertiaProps('open'))->toBe([]);
    $this->post("/rates/entries/{$plain->id}", ['rate' => '99', 'currency' => 'EUR', 'reason' => 'Agreed special rate for the night shift.'])->assertForbidden();
});

it('shows where the sales rate of every entry came from, as stored at the approval (S-0950)', function () {
    rate('tenant', null, '70');
    rate('contract', $this->contract->id, '95');
    $byContract = approve_('2026-11-03', 60);
    $own = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-04', 60, null);
    app(Rates::class)->setEntryRate($own->id, '150', 'EUR', 'Agreed special rate for the night shift.', $this->controller);
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-04');
    app(Timesheets::class)->approve($this->controller, [$own->id]);
    // A rule added later changes nothing that is frozen.
    rate('work_package', $this->package->id, '120', '2026-11-01');

    $entries = collect(app(Margins::class)->entries('2026-11-01', '2026-11-30'))->keyBy('id');
    expect($entries[$byContract->id]['source'])->toBe('contract')->and($entries[$own->id]['source'])->toBe('entry')
        ->and($entries[$own->id]['sales_minor'])->toBe(15000);
    expect($this->actingAs($this->controller)->get('/rates/margin?from=2026-11-01&to=2026-11-30')->inertiaProps('entries.0.source'))->toBe('contract');
});

it('shows no source for an entry without a sales value (S-0950)', function () {
    app(Rates::class)->add('tenant', null, '60', 'EUR', '2026-01-01', $this->controller, 'cost');
    approve_('2026-11-03', 60);

    expect(app(Margins::class)->entries('2026-11-01', '2026-11-30')[0])->toMatchArray(['sales_minor' => null, 'cost_minor' => 6000, 'source' => null]);
});

it('lists the job roles of people with their days, so one can be ended (BL-038)', function () {
    $senior = JobRole::query()->create(['name' => 'Senior']);
    $junior = JobRole::query()->create(['name' => 'Junior']);
    $first = UserJobRole::query()->create(['user_id' => $this->employee->id, 'job_role_id' => $junior->id, 'valid_from' => '2025-01-01', 'valid_to' => '2025-12-31']);
    $second = UserJobRole::query()->create(['user_id' => $this->employee->id, 'job_role_id' => $senior->id, 'valid_from' => '2026-01-01']);

    $page = $this->actingAs($this->controller)->get('/rates')->assertOk();
    expect($page->inertiaProps('assignments'))->toBe([
        ['id' => $second->id, 'user' => $this->employee->name, 'role' => 'Senior', 'valid_from' => '2026-01-01', 'valid_to' => null],
        ['id' => $first->id, 'user' => $this->employee->name, 'role' => 'Junior', 'valid_from' => '2025-01-01', 'valid_to' => '2025-12-31'],
    ]);

    $this->post("/rates/job-roles/{$second->id}/end", ['valid_to' => '2026-11-30'])->assertSessionHasNoErrors();
    expect($this->get('/rates')->inertiaProps('assignments.0.valid_to'))->toBe('2026-11-30');
});

it('links an invited person to the hourly rate and opens the rate dialog for them (BL-071)', function () {
    $admin = rateUser('admin');
    $invited = rateUser('employee');
    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);
    $links = fn (): array => collect($this->get('/admin/users')->assertOk()->inertiaProps('users.data'))->firstWhere('id', $invited->id)['links'];

    expect($links())->toBe([['label' => 'rates:users.link', 'href' => "/rates?user={$invited->id}"]]);
    $this->get("/rates?user={$invited->id}")->assertOk()->assertInertia(fn ($p) => $p->where('person', $invited->id));

    // Nobody without the rights to rates, nobody for a leaver, nothing while the module is off.
    expect(app(UserLinks::class)->for($this->employee, $invited))->toBe([]);
    $invited->forceFill(['deactivated_at' => now()])->save();
    expect($links())->toBe([]);
    $invited->forceFill(['deactivated_at' => null])->save();
    app(TenantModules::class)->disable('rates');
    app()->forgetScopedInstances();
    expect($links())->toBe([]);
});

it('opens the rate dialog for nobody of another tenant (BL-071)', function () {
    $other = Tenant::factory()->withDomain('other.test')->create();
    $foreign = app(TenantContext::class)->run($other, fn (): User => User::factory()->create());
    app()->forgetScopedInstances();

    $this->actingAs(rateUser('admin'))->get("/rates?user={$foreign->id}")->assertOk()->assertInertia(fn ($p) => $p->where('person', null));
    $this->get('/rates?user[]=x')->assertOk()->assertInertia(fn ($p) => $p->where('person', null));
});

/** A new rate through the form of the rates page (S-1719). */
function ratePost(array $with = []): TestResponse
{
    return test()->actingAs(test()->controller)->post('/rates', [...['scope' => 'contract', 'scope_id' => test()->contract->id, 'rate' => '80', 'currency' => 'EUR', 'valid_from' => '2026-01-01'], ...$with]);
}

it('takes a role rate for one contract before the one of the client and the global one (S-1719)', function () {
    $consultant = JobRole::query()->create(['name' => 'Consultant']);
    UserJobRole::query()->create(['user_id' => $this->employee->id, 'job_role_id' => $consultant->id, 'valid_from' => '2026-01-01']);
    rate('job_role', $consultant->id, '100');
    ratePost(['scope' => 'company', 'scope_id' => $this->company->id, 'job_role_id' => $consultant->id, 'rate' => '90'])->assertSessionHasNoErrors();
    ratePost(['job_role_id' => $consultant->id])->assertSessionHasNoErrors();
    $loose = app(WorkBreakdown::class)->add($this->project, ['name' => 'Loose', 'billable' => true], null);
    $resolve = function (string $package): array {
        $rule = app(Rates::class)->resolve($this->employee->id, $package, '2026-11-03');

        return [$rule?->scope, $rule?->rate];
    };

    expect($resolve($this->package->id))->toBe(['contract', '80.0000'])
        ->and($resolve($loose->id))->toBe(['company', '90.0000']);
    // Approval freezes the contract rate and names its level.
    approve_('2026-11-03', 60);
    $frozen = Valuation::query()->where('kind', 'sales')->sole();
    expect([$frozen->source, $frozen->amount_minor])->toBe(['contract', 8000]);
    // A price agreed on the package itself stays above the contract.
    rate('work_package', $this->package->id, '95');
    expect($resolve($this->package->id))->toBe(['work_package', '95.0000']);
});

it('changes a contract rate from a day on and keeps what was approved (S-1719)', function () {
    ratePost()->assertSessionHasNoErrors();
    approve_('2026-10-30', 60);
    ratePost(['rate' => '85', 'valid_from' => '2026-11-01'])->assertSessionHasNoErrors();
    approve_('2026-11-02', 60);
    expect(Valuation::query()->where('kind', 'sales')->orderBy('amount_minor')->pluck('amount_minor')->all())->toBe([8000, 8500]);
});

it('refuses a contract that is not there and a role where the level holds none (S-1719)', function () {
    ratePost(['scope_id' => strtolower((string) Str::ulid())])->assertSessionHasErrors('scope_id');
    $role = JobRole::query()->create(['name' => 'Consultant']);
    foreach (['tenant' => null, 'user' => $this->employee->id, 'job_role' => $role->id] as $scope => $id) {
        ratePost(['scope' => $scope, 'scope_id' => $id, 'job_role_id' => $role->id])->assertSessionHasErrors('job_role_id');
    }
    expect(RateRule::query()->count())->toBe(0);

    $other = Tenant::factory()->create();
    $foreign = app(TenantContext::class)->run($other, function (): string {
        $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Other', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
        $project = Project::query()->create(['number' => 'P-00001', 'name' => 'Theirs', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);

        return Contract::query()->create(['project_id' => $project->id, 'number' => 'SOW-X', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0])->id;
    });
    app(TenantContext::class)->set($this->tenant);
    ratePost(['scope_id' => $foreign])->assertSessionHasErrors('scope_id');
    expect(RateRule::query()->count())->toBe(0);
});

it('offers the contracts on the rates page, names them and counts their rates for project roles (S-1719)', function () {
    $role = JobRole::query()->create(['name' => 'Consultant']);
    $this->actingAs($this->controller)->post('/rates/project-roles', ['project_id' => $this->project->id, 'user_id' => $this->employee->id, 'job_role_id' => $role->id])->assertSessionHasNoErrors();
    $props = fn (): array => $this->actingAs($this->controller)->get('/rates')->assertOk()->inertiaProps();
    expect($props()['projectRoles'][0]['priced'])->toBeFalse()
        ->and($props()['scopes'])->toContain('contract')
        ->and($props()['choices']['contract'])->toBe([['value' => $this->contract->id, 'text' => 'SOW-2026-03 · GG']]);

    ratePost(['job_role_id' => $role->id])->assertSessionHasNoErrors();
    expect($props()['rules'][0]['name'])->toBe('SOW-2026-03 · GG · Consultant')
        ->and($props()['projectRoles'][0]['priced'])->toBeTrue();
});

it('adds and ends a rate and adds a role over the API only with scope and permission (S-1719)', function () {
    rateApi('controller', 'employee');
    $token = fn (User $user, array $scopes): string => app(ApiTokens::class)->create($user, 't', $scopes, 30)['secret'];
    $data = ['scope' => 'contract', 'scope_id' => $this->contract->id, 'rate' => '80,5', 'currency' => 'EUR', 'valid_from' => '2026-01-01'];

    $this->withToken($token($this->controller, ['rates:read']))->postJson('/api/v1/rates/rules', $data)->assertForbidden();
    app('auth')->forgetGuards();
    $employee = $token($this->employee, ['rates:write']);
    $this->withToken($employee)->postJson('/api/v1/rates/rules', $data)->assertForbidden();
    $this->withToken($employee)->postJson('/api/v1/rates/job-roles', ['name' => 'Consultant'])->assertForbidden();
    expect(RateRule::query()->count())->toBe(0)->and(JobRole::query()->count())->toBe(0);

    app('auth')->forgetGuards();
    $write = $token($this->controller, ['rates:write']);
    $role = $this->withToken($write)->postJson('/api/v1/rates/job-roles', ['name' => 'Consultant'])->assertCreated()->json('id');
    $rule = $this->withToken($write)->postJson('/api/v1/rates/rules', [...$data, 'job_role_id' => $role])->assertCreated()->assertJsonPath('rate', '80.5000')->json('id');
    $this->withToken($write)->postJson('/api/v1/rates/rules', [...$data, 'scope_id' => strtolower((string) Str::ulid())])->assertUnprocessable()->assertJsonValidationErrors('scope_id');
    $this->withToken($write)->postJson("/api/v1/rates/rules/{$rule}/end", ['valid_to' => '2026-12-31'])->assertOk()->assertJsonPath('valid_to', '2026-12-31');
    expect(RateRule::query()->sole()->valid_to?->toDateString())->toBe('2026-12-31')
        ->and(AuditEntry::query()->whereIn('action', ['rates.job_role.added', 'rates.rule.added', 'rates.rule.ended'])->count())->toBe(3);
});

it('keeps cost rates from who may not see them and takes only real days over the API (S-1719)', function () {
    rateApi('controller');
    $token = app(ApiTokens::class)->create($this->controller, 't', ['rates:write'], 30)['secret'];
    $data = ['scope' => 'contract', 'scope_id' => $this->contract->id, 'rate' => '40', 'currency' => 'EUR', 'valid_from' => '2026-01-01'];
    $this->withToken($token)->postJson('/api/v1/rates/rules', [...$data, 'valid_from' => '0000-01-01'])->assertUnprocessable()->assertJsonValidationErrors('valid_from');
    $cost = app(Rates::class)->add('contract', $this->contract->id, '40', 'EUR', '2026-01-01', $this->controller, 'cost');

    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['rates.view_cost']);
    app()->forgetScopedInstances();
    app('auth')->forgetGuards();
    $this->withToken($token)->postJson('/api/v1/rates/rules', [...$data, 'kind' => 'cost', 'valid_from' => '2026-06-01'])->assertForbidden();
    $this->withToken($token)->postJson("/api/v1/rates/rules/{$cost->id}/end", ['valid_to' => '2026-12-31'])->assertNotFound();
    expect(RateRule::query()->count())->toBe(1)->and($cost->refresh()->valid_to)->toBeNull();
});

it('refuses an end date on a new rate over the API instead of dropping it (S-1719)', function () {
    rateApi('controller');
    $token = app(ApiTokens::class)->create($this->controller, 't', ['rates:write'], 30)['secret'];
    $this->withToken($token)->postJson('/api/v1/rates/rules', ['scope' => 'tenant', 'rate' => '80', 'currency' => 'EUR', 'valid_from' => '2026-01-01', 'valid_to' => '2026-12-31'])->assertUnprocessable()->assertJsonValidationErrors('valid_to');
    expect(RateRule::query()->count())->toBe(0);
});

it('names every level of a rate in the sentence about the order, in every language', function () {
    foreach (['en', 'bs', 'de'] as $language) {
        $lines = json_decode((string) file_get_contents(dirname(__DIR__)."/lang/{$language}/rates.json"), true);
        $order = explode('.', explode(':', $lines['description'])[1])[0];
        expect(explode(',', $order))->toHaveCount(count(RateRule::SCOPES));
    }
});

it('ends the rate set by hand when minutes are added to the entry, and keeps it when some are taken away (S-1781, BL-171)', function (string $how) {
    $entry = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 60, 'Night shift');
    app(Rates::class)->setEntryRate($entry->id, '150', 'EUR', 'Agreed special rate for the night shift.', $this->controller);
    app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 60, 'Other words');
    app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 45, 'Other words');
    expect(EntryRate::query()->count())->toBe(1);

    $how === 'added' ? app(Timesheets::class)->addTo($this->employee, $this->package->id, '2026-11-03', 30, null) : app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 75, 'Other words');
    expect($entry->refresh()->duration_minutes)->toBe(75)->and(EntryRate::query()->count())->toBe(0)
        ->and(AuditEntry::query()->where('action', 'rates.entry_rate.dropped')->sole()->contextData())->toMatchArray(['entry' => $entry->id, 'cause' => 'grown', 'rate' => '150.0000', 'reason' => 'Agreed special rate for the night shift.']);
    // Not in silence: who set it is told once, without the amount.
    $notice = AppNotification::query()->where('user_id', $this->controller->id)->where('type', 'rates.entry_rate_ended')->sole();
    expect($notice->data['args'])->toEqual(['person' => $this->employee->name, 'date' => '2026-11-03']);
})->with(['added', 'typed']);

it('gives a person a job role by API as the page does (S-1873)', function () {
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    $role = JobRole::query()->create(['name' => 'Tester']);
    $secret = app(ApiTokens::class)->create($this->controller, 't', ['rates:write'], 30)['secret'];
    app('auth')->forgetGuards();
    $give = fn (string $from) => $this->withToken($secret)->postJson('/api/v1/rates/job-roles/assign', ['user_id' => $this->controller->id, 'job_role_id' => $role->id, 'valid_from' => $from]);
    $give('2026-11-01')->assertCreated()->assertJsonPath('valid_from', '2026-11-01');
    $give('2026-12-01')->assertCreated();
    expect(UserJobRole::query()->where('user_id', $this->controller->id)->orderBy('valid_from')->get()->map(fn (UserJobRole $one): ?string => $one->valid_to?->toDateString())->all())->toBe(['2026-11-30', null]);
    $give('2026-11-15')->assertUnprocessable()->assertJsonValidationErrors('valid_from');
});

it('gives missing values by API as the page does, and nothing more the second time (S-1872)', function () {
    $entry = approve_('2026-11-03', 60);
    costRate('40');
    rate('tenant', null, '100');
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    $token = fn (string $scope): string => app(ApiTokens::class)->create($this->controller, 't', [$scope], 30)['secret'];
    $send = function (string $secret): TestResponse {
        app('auth')->forgetGuards();

        return $this->withToken($secret)->postJson('/api/v1/rates/margin/value', ['from' => '2026-11-01', 'to' => '2026-11-30']);
    };
    $send($token('rates:read'))->assertForbidden();
    $write = $token('rates:write');
    expect($send($write)->assertOk()->json('valued'))->toBeGreaterThan(0)->and($send($write)->assertOk()->json('valued'))->toBe(0)
        ->and(app(TimeValues::class)->of([$entry->id])[$entry->id]['amount_minor'])->toBe(10000);
});

it('ends also a job role that would run on after the new one (finance review of 0.31, L14)', function () {
    $this->actingAs($this->controller);
    [$first, $second] = [JobRole::query()->create(['name' => 'First']), JobRole::query()->create(['name' => 'Second'])];
    UserJobRole::query()->create(['user_id' => $this->employee->id, 'job_role_id' => $first->id, 'valid_from' => '2026-01-01', 'valid_to' => '2026-12-31']);
    $this->post('/rates/job-roles/assign', ['user_id' => $this->employee->id, 'job_role_id' => $second->id, 'valid_from' => '2026-07-01'])->assertSessionHasNoErrors()->assertRedirect();
    expect(UserJobRole::query()->where('job_role_id', $first->id)->sole()->valid_to?->toDateString())->toBe('2026-06-30');
});
