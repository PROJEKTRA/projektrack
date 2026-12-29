<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Automation\Happened;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Modules\Automation\Domain\Conditions;
use Modules\Automation\Domain\Rule;
use Modules\Automation\Domain\Rules;
use Modules\Automation\Domain\Run;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTypes;

/*
 * S-1888: conditions that ask when it happened, who did it and for which contract.
 */

beforeEach(function () {
    $this->travelTo('2027-05-03 09:00:00');
    $this->tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM', 'timezone' => 'Europe/Sarajevo']);
    foreach (['work', 'timesheets', 'absences', 'automation'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    app()->forgetScopedInstances();
    Notification::fake();
    $this->admin = whenUser('admin', 'Amra');
    app(Settings::class)->save('absences', ['region' => 'ba_fbih', 'vacation_days' => 20, 'second_step' => false, 'deputies_decide' => false, 'hourly' => false], $this->admin);
    app()->forgetScopedInstances();
    $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'BAM', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    [$this->project, $this->plain] = array_map(fn (string $n): Project => Project::query()->create(['number' => $n, 'name' => $n, 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'BAM']), ['P-00001', 'P-00002']);
});

function whenUser(string $role, string $name): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => $name]);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

/** @param array<string, mixed> $more */
function whenWindow(array $more = []): array
{
    return [...['field' => 'time', 'op' => 'is', 'value' => ['1', '2', '3', '4', '5'], 'from' => '08:00', 'to' => '16:00', 'holidays' => false], ...$more];
}

/** @param array<string, mixed> $condition */
function whenRule(array $condition, string $trigger = 'work.created'): Rule
{
    $rule = app(Rules::class)->save(null, 'Rule', null, ['trigger' => $trigger, 'on' => [], 'query' => '', 'conditions' => [$condition], 'steps' => [['do' => 'automation.notify', 'settings' => ['to' => ['owner'], 'text' => 'told']]]], null, test()->admin);
    app(Rules::class)->switch($rule, true, test()->admin);

    return $rule;
}

function whenTask(?User $by = null, ?Project $in = null): void
{
    $type = array_find(app(IssueTypes::class)->all(), fn ($t) => $t->standard === 'task')->id;
    app(Issues::class)->create(($in ?? test()->project)->id, ['title' => 'Task', 'issue_type_id' => $type], [], $by ?? test()->admin);
}

/** @return list<string> */
function whenRuns(): array
{
    $tenant = app(TenantContext::class)->current();
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--memory' => 4096]);
    app(TenantContext::class)->set($tenant);
    $found = Run::query()->orderBy('id')->pluck('status')->all();
    Run::query()->toBase()->delete();

    return $found;
}

/** @param array<string, mixed> $condition */
function whenHolds(array $condition, string $utc): bool
{
    return app(Conditions::class)->hold([$condition], ['key' => 'work.created', 'label' => '', 'items' => 'work', 'permission' => 'work.view', 'settings' => [], 'values' => []], new Happened('work.created', at: $utc), test()->admin, null);
}

it('runs from Monday 08:00 to before 16:00 and not on a public holiday', function (string $utc, bool $runs) {
    whenRule(whenWindow());
    $this->travelTo($utc);
    whenTask();
    expect(whenRuns())->toBe([$runs ? 'done' : 'skipped']);
})->with([
    'Monday 07:59' => ['2027-05-10 05:59:59', false],
    'Monday 08:00' => ['2027-05-10 06:00:00', true],
    'Monday 15:59' => ['2027-05-10 13:59:59', true],
    'Monday 16:00' => ['2027-05-10 14:00:00', false],
    'Saturday' => ['2027-05-08 08:00:00', false],
    // Labour Day of 2026 was a Friday.
    '1 May' => ['2026-05-01 08:00:00', false],
]);

it('counts in the time of the company, also in the night the clocks change', function () {
    $night = whenWindow(['value' => ['7'], 'from' => '02:00', 'to' => '04:00']);
    // 28 March 2027: 02:00 does not exist, after 01:59 comes 03:00.
    expect(whenHolds($night, '2027-03-28T00:59:00+00:00'))->toBeFalse()
        ->and(whenHolds($night, '2027-03-28T01:00:00+00:00'))->toBeTrue()
        ->and(whenHolds($night, '2027-03-28T02:00:00+00:00'))->toBeFalse()
        // 31 October 2027: the hour from 02:00 comes twice.
        ->and(whenHolds($night, '2027-10-31T00:30:00+00:00'))->toBeTrue()
        ->and(whenHolds($night, '2027-10-31T01:30:00+00:00'))->toBeTrue()
        ->and(whenHolds($night, '2027-10-31T03:00:00+00:00'))->toBeFalse()
        // Until midnight.
        ->and(whenHolds(whenWindow(['from' => '16:00', 'to' => '24:00']), '2027-05-10T21:59:00+00:00'))->toBeTrue()
        ->and(whenHolds(whenWindow(['from' => '16:00', 'to' => '24:00']), '2027-05-10T22:00:00+00:00'))->toBeFalse();
});

it('runs outside of these hours only when the condition is turned around, and on holidays when they count', function () {
    expect(whenHolds(whenWindow(['op' => 'not']), '2027-05-10T05:59:00+00:00'))->toBeTrue()
        ->and(whenHolds(whenWindow(['op' => 'not']), '2027-05-10T06:00:00+00:00'))->toBeFalse()
        ->and(whenHolds(whenWindow(['op' => 'not']), '2026-05-01T08:00:00+00:00'))->toBeTrue()
        ->and(whenHolds(whenWindow(['holidays' => true]), '2026-05-01T08:00:00+00:00'))->toBeTrue();
});

it('looks at when it happened, not at when the rule starts', function () {
    whenRule(whenWindow());
    $this->travelTo('2027-05-10 13:59:00');
    whenTask();
    // Many were waiting.
    $this->travelTo('2027-05-10 18:00:00');
    expect(whenRuns())->toBe(['done']);
});

it('refuses hours that are none or end before they begin', function (array $with, string $field) {
    expect(fn () => whenRule(whenWindow($with)))->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey("conditions.0.{$field}"));
})->with([
    'no time' => [['from' => '8'], 'from'],
    'turned' => [['from' => '16:00', 'to' => '08:00'], 'to'],
    'no day' => [['value' => []], 'value'],
    'wrong day' => [['value' => ['8']], 'value'],
]);

it('asks for the role of who did it, and nobody has none', function () {
    $guest = whenUser('external', 'Mia');
    whenRule(['field' => 'role', 'op' => 'is', 'value' => [Role::query()->where('key', 'external')->firstOrFail()->id]]);
    whenTask($guest);
    expect(whenRuns())->toBe(['done']);
    whenTask();
    expect(whenRuns())->toBe(['skipped']);
    $condition = ['field' => 'role', 'op' => 'not', 'value' => [Role::query()->where('key', 'external')->firstOrFail()->id]];
    expect(whenHolds($condition, '2027-05-10T06:00:00+00:00'))->toBeFalse();
});

it('holds for a project with the contract chosen and offers only contracts the owner may see', function () {
    [$first, $second] = array_map(fn (string $no): Contract => Contract::query()->create(['project_id' => $this->project->id, 'number' => $no, 'contract_type' => 'time_and_material', 'status' => 'active']), ['V-1', 'V-2']);
    $condition = ['field' => 'contract', 'op' => 'is', 'value' => [$second->id]];
    whenRule($condition);
    whenTask();
    whenTask(in: $this->plain);
    expect(whenRuns())->toBe(['done', 'skipped']);

    $offered = fn (User $user, ?string $project): array => array_column(array_find(app(Conditions::class)->common($user, $project), fn (array $f): bool => $f['key'] === 'contract')['options'] ?? [], 'value');
    expect($offered($this->admin, null))->toEqualCanonicalizing([$first->id, $second->id])
        ->and($offered($this->admin, $this->plain->id))->toBe([])
        ->and($offered(whenUser('employee', 'Emir'), $this->project->id))->toBe([]);
});

it('starts what was queued before the update without the time in it', function () {
    $old = (array) unserialize(str_replace('O:'.strlen(Happened::class).':"'.Happened::class.'"', 'O:8:"stdClass"', serialize(new Happened('work.created', 'x'))));
    unset($old['at']);
    $kept = new Happened('work.created');
    expect(fn () => (new ReflectionMethod($kept, '__unserialize'))->invoke((new ReflectionClass(Happened::class))->newInstanceWithoutConstructor(), $old))->not->toThrow(Throwable::class);
});
