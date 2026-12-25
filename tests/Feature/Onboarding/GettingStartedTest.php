<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Dashboard\Dashboard;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\SkippedStep;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Crm\Domain\Companies;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Rates\Domain\Rates;
use Modules\Timesheets\Domain\Timesheets;

/*
 * S-0936 "Getting started": steps are checked by what anybody in the tenant
 * did, and only by what happened in that tenant.
 */

beforeEach(function () {
    $this->travelTo('2026-11-05 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('invoices');
    $this->admin = gettingStartedUser('admin');
});

function gettingStartedUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

/**
 * A customer, a project with one billable package, a rate and an employee on it; no time yet.
 *
 * @return array{0: User, 1: string}
 */
function gettingStartedProject(User $actor): array
{
    $company = app(Companies::class)->create([
        'company' => ['name' => 'Customer DE', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '1000', 'country_code' => 'DE'],
    ], $actor);
    $project = Project::query()->create(['number' => 'P-00001', 'name' => 'GG', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $employee = gettingStartedUser('employee');
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $employee->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'Consulting', 'billable' => true], null);
    app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', $actor);

    return [$employee, $package->id];
}

it('checks "book first time entry" as soon as anybody in the tenant books time, and progress grows', function () {
    [$employee, $package] = gettingStartedProject($this->admin);
    $steps = fn (): array => array_column($this->actingAs($this->admin)->get('/dashboard')->assertOk()->inertiaProps('steps'), 'done', 'label');

    $before = $steps();
    expect(array_keys($before))->toEqualCanonicalizing(['core:dashboard.step.basics', 'core:dashboard.step.team', 'rates:dashboard.step', 'crm:dashboard.step', 'projects:dashboard.step', 'timesheets:dashboard.step', 'service_reports:dashboard.step', 'invoices:dashboard.seller_step', 'invoices:dashboard.step', 'core:dashboard.step.brand', 'invoices:dashboard.numbering_step', 'invoices:dashboard.legal_step'])
        ->and($before['timesheets:dashboard.step'])->toBeFalse();

    app(Timesheets::class)->book($employee, $package, '2026-11-02', 30, 'Analysis');

    $after = $steps();
    expect($after['timesheets:dashboard.step'])->toBeTrue()
        ->and(count(array_filter($after)))->toBe(count(array_filter($before)) + 1);
});

it('never checks a step by what happened in another tenant', function () {
    [$employee, $package] = gettingStartedProject($this->admin);
    app(Timesheets::class)->book($employee, $package, '2026-11-02', 30, 'Analysis');

    app(TenantContext::class)->run(Tenant::factory()->create(), function () {
        app(TenantModules::class)->enable('invoices');
        $done = array_column(app(Dashboard::class)->steps(), 'done', 'label');
        expect($done)->toHaveCount(12)->and(array_filter($done))->toBe([]);
    });
    expect(array_column(app(Dashboard::class)->steps(), 'done', 'label')['timesheets:dashboard.step'])->toBeTrue();
});

/*
 * S-0936 skip a step (BL-044): a tenant admin skips a step for the whole
 * tenant; it counts towards progress, shows as skipped and can be undone.
 */

it('skips a step for the tenant, counts it as settled and undoes it', function () {
    $skipped = fn (): array => array_column($this->actingAs($this->admin)->get('/dashboard')->assertOk()->inertiaProps('steps'), 'skipped', 'label');
    expect(array_filter($skipped()))->toBe([]);

    $this->post('/dashboard/steps/skip', ['step' => 'invoices:dashboard.step'])->assertRedirect()->assertSessionHasNoErrors();
    expect(array_keys(array_filter($skipped())))->toBe(['invoices:dashboard.step'])
        ->and(SkippedStep::query()->count())->toBe(1);
    // Twice is the same as once, and audited once.
    $this->post('/dashboard/steps/skip', ['step' => 'invoices:dashboard.step'])->assertRedirect();
    expect(SkippedStep::query()->count())->toBe(1);

    $entries = AuditEntry::query()->where('action', 'settings.changed')->orderBy('seq')->get();
    expect($entries)->toHaveCount(1)
        ->and($entries[0]->actor_id)->toBe($this->admin->id)
        ->and($entries[0]->contextData())->toBe(['changes' => ['invoices:dashboard.step' => ['from' => false, 'to' => true]], 'component' => 'getting_started', 'keys' => ['invoices:dashboard.step']]);

    $this->post('/dashboard/steps/undo', ['step' => 'invoices:dashboard.step'])->assertRedirect();
    expect(array_filter($skipped()))->toBe([])
        ->and(SkippedStep::query()->count())->toBe(0)
        ->and(AuditEntry::query()->where('action', 'settings.changed')->count())->toBe(2);
    // Another admin sees the same: the skip is the tenant's, not the browser's.
    $this->post('/dashboard/steps/skip', ['step' => 'crm:dashboard.step']);
    $other = gettingStartedUser('admin');
    expect(array_column($this->actingAs($other)->get('/dashboard')->inertiaProps('steps'), 'skipped', 'label')['crm:dashboard.step'])->toBeTrue();
});

it('skips a step that another request skipped at the same moment without an error, keeping one row', function () {
    $done = false;
    // The other request wrote its row after this one looked and found none, right before this insert.
    SkippedStep::creating(function () use (&$done): void {
        if (! $done) {
            $done = true;
            DB::table('skipped_steps')->insert(['id' => strtolower((string) Str::ulid()), 'tenant_id' => app(TenantContext::class)->id(), 'step' => 'crm:dashboard.step', 'created_at' => now(), 'updated_at' => now()]);
        }
    });

    $this->actingAs($this->admin)->post('/dashboard/steps/skip', ['step' => 'crm:dashboard.step'])->assertRedirect()->assertSessionHasNoErrors();
    $this->post('/dashboard/steps/skip', ['step' => 'crm:dashboard.step'])->assertRedirect()->assertSessionHasNoErrors();
    expect(SkippedStep::query()->where('step', 'crm:dashboard.step')->count())->toBe(1)
        ->and(array_column(app(Dashboard::class)->steps(), 'skipped', 'label')['crm:dashboard.step'])->toBeTrue();
});

it('hides the list once every step is done or skipped', function () {
    $open = fn (): array => array_values(array_filter(app(Dashboard::class)->steps(), fn (array $s): bool => ! $s['done']));
    $this->actingAs($this->admin);
    foreach (array_slice($open(), 1) as $step) {
        $this->post('/dashboard/steps/skip', ['step' => $step['label']])->assertRedirect();
    }
    $props = $this->get('/dashboard')->inertiaProps('steps');
    expect($props)->toHaveCount(12)
        ->and(count(array_filter($props, fn (array $s): bool => $s['done'] || $s['skipped'])))->toBe(11);

    $this->post('/dashboard/steps/skip', ['step' => $open()[0]['label']]);
    expect($this->get('/dashboard')->inertiaProps('steps'))->toBe([]);
});

it('refuses unknown steps and steps of switched-off modules', function () {
    $this->actingAs($this->admin);
    $this->post('/dashboard/steps/skip', ['step' => 'core:dashboard.unknown'])->assertNotFound();
    $this->post('/dashboard/steps/skip', [])->assertSessionHasErrors('step');
    app(TenantModules::class)->disable('invoices');
    $this->post('/dashboard/steps/skip', ['step' => 'invoices:dashboard.step'])->assertNotFound();
    expect(SkippedStep::query()->count())->toBe(0);
});

it('lets only those who manage the settings skip a step', function () {
    $this->actingAs(gettingStartedUser('employee'))->post('/dashboard/steps/skip', ['step' => 'crm:dashboard.step'])->assertForbidden();
    $this->post('/dashboard/steps/undo', ['step' => 'crm:dashboard.step'])->assertForbidden();
    expect(SkippedStep::query()->count())->toBe(0);
});

it('never shows a skip of one tenant in another', function () {
    $this->actingAs($this->admin)->post('/dashboard/steps/skip', ['step' => 'crm:dashboard.step'])->assertRedirect();

    app(TenantContext::class)->run(Tenant::factory()->create(), function () {
        app(TenantModules::class)->enable('invoices');
        expect(array_filter(array_column(app(Dashboard::class)->steps(), 'skipped', 'label')))->toBe([])
            ->and(SkippedStep::query()->count())->toBe(0);
    });
});

it('skips and undoes a step over the API', function () {
    $secret = app(ApiTokens::class)->create($this->admin, 't', ['core:admin'], 30)['secret'];

    $skipped = fn (string $action): array => array_column((array) $this->withToken($secret)->postJson("/api/v1/getting-started/{$action}", ['step' => 'crm:dashboard.step'])->assertOk()->json('data'), 'skipped', 'label');

    expect($skipped('skip'))->toHaveCount(12)->and($skipped('skip')['crm:dashboard.step'])->toBeTrue()
        ->and($skipped('undo')['crm:dashboard.step'])->toBeFalse();
    $this->postJson('/api/v1/getting-started/skip', ['step' => 'nothing'])->assertNotFound();
    $this->postJson('/api/v1/getting-started/skip', [])->assertUnprocessable();

    $reader = app(ApiTokens::class)->create($this->admin, 'r', ['core:read'], 30)['secret'];
    $this->app['auth']->forgetGuards();
    $this->withToken($reader)->postJson('/api/v1/getting-started/skip', ['step' => 'crm:dashboard.step'])->assertForbidden();
    expect(SkippedStep::query()->count())->toBe(0);
});

it('asks for the seller data before the first invoice and checks it once issuing would not stop on it (BL-071)', function () {
    $steps = fn (): array => array_column($this->actingAs($this->admin)->get('/dashboard')->assertOk()->inertiaProps('steps'), 'done', 'label');
    expect(array_keys($steps()))->toContain('invoices:dashboard.seller_step')
        ->and(array_search('invoices:dashboard.seller_step', array_keys($steps()), true))->toBe(array_search('invoices:dashboard.step', array_keys($steps()), true) - 1)
        ->and($steps()['invoices:dashboard.seller_step'])->toBeFalse();

    $data = ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => null, 'vat_id' => null, 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true];
    app(Settings::class)->save('invoices', $data, $this->admin);
    app()->forgetScopedInstances();
    expect($steps()['invoices:dashboard.seller_step'])->toBeFalse();

    app(Settings::class)->save('invoices', [...$data, 'tax_number' => '99/999/99999'], $this->admin);
    app()->forgetScopedInstances();
    expect($steps()['invoices:dashboard.seller_step'])->toBeTrue();
});
