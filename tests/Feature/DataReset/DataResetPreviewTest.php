<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\DataReset\DataAreas;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\ServiceReports\Domain\ServiceReport;

/*
 * S-1743, slice 1: the switch, the right and the preview. Nothing is deleted.
 */

beforeEach(function () {
    $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en', 'email' => 'owner@example.test']);
    app(RoleManager::class)->assign($this->admin, Role::query()->where('key', 'admin')->firstOrFail());
    app()->forgetScopedInstances();
    $this->withSession(['auth.password_confirmed_at' => time()]);
});

function resetOn(): void
{
    config(['projektrack.data_reset.company' => app(TenantContext::class)->current()->slug]);
}

function resetGrant(): void
{
    Artisan::call('projektrack:data-reset:grant', ['email' => 'owner@example.test', '--company' => app(TenantContext::class)->current()->slug]);
    app()->forgetScopedInstances();
}

it('does not exist until the operator names the company, also before sign-in (S-1743)', function () {
    resetGrant();
    $this->get('/admin/data-reset')->assertNotFound();
    $this->actingAs($this->admin)->get('/admin/data-reset')->assertNotFound();

    config(['projektrack.data_reset.company' => 'another-company']);
    $this->get('/admin/data-reset')->assertNotFound();
});

it('does not exist on an instance with several companies (S-1743)', function () {
    resetOn();
    resetGrant();
    Tenant::factory()->create();

    $this->actingAs($this->admin)->get('/admin/data-reset')->assertNotFound();
});

it('is not given by a role: the operator grants the right, audited (S-1743)', function () {
    resetOn();
    $this->actingAs($this->admin)->get('/admin/data-reset')->assertForbidden();

    resetGrant();
    $this->actingAs($this->admin)->get('/admin/data-reset')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('admin/DataReset', false)->has('areas')->has('people', 1)->where('preview', null));
    expect(AuditEntry::query()->where('action', 'data_reset.right_granted')->count())->toBe(1);
});

it('counts per area what would go and what stays, keeps what a kept area needs, and deletes nothing (S-1743)', function () {
    resetOn();
    resetGrant();
    Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);

    $this->actingAs($this->admin)->post('/admin/data-reset/preview', ['keep_areas' => ['projects'], 'keep_users' => []])->assertRedirect('/admin/data-reset');
    $preview = $this->get('/admin/data-reset')->inertiaProps('preview');
    $areas = collect($preview['areas'])->keyBy('key');

    expect($areas['projects']['reason'])->toBe('chosen')->and($areas['customers']['reason'])->toBe('needed')->and($areas['customers']['rows'])->toBeGreaterThanOrEqual(1)
        ->and($areas['time']['reason'])->toBeNull()
        // The person who asks always stays.
        ->and($preview['kept_people'])->toBe(1)
        ->and(Company::query()->count())->toBe(1)
        ->and(AuditEntry::query()->where('action', 'data_reset.previewed')->count())->toBe(1);
});

// Approved report snapshots are immutable; the query once named a column that does not exist.
it('keeps the reports area while there is an approved service report, also an outdated one (S-1743)', function () {
    resetOn();
    resetGrant();
    $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $project = Project::query()->create(['number' => 'P-00001', 'name' => 'Demo', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $report = ['number' => 'SR-2026-0001', 'version' => 1, 'project_id' => $project->id, 'period_from' => '2026-11-01', 'period_to' => '2026-11-30', 'locale' => 'en', 'with_amounts' => false, 'snapshot' => '{}', 'content_hash' => str_repeat('a', 64), 'created_by' => $this->admin->id];
    ServiceReport::query()->create($report);
    $reason = function (): ?string {
        app()->forgetScopedInstances();
        $this->actingAs($this->admin)->post('/admin/data-reset/preview', ['keep_areas' => [], 'keep_users' => []]);

        return collect($this->get('/admin/data-reset')->inertiaProps('preview')['areas'])->keyBy('key')['reports']['reason'];
    };

    expect($reason->call($this))->toBeNull();
    ServiceReport::query()->create([...$report, 'number' => 'SR-2026-0002', 'approved_at' => now(), 'approved_by' => $this->admin->id, 'outdated_at' => now()]);
    expect($reason->call($this))->toBe('legal');
});

it('gives every table of a company to exactly one area, or says it is always kept (S-1743)', function () {
    $areas = app(DataAreas::class);
    $claimed = [];
    foreach ($areas->all() as $area) {
        foreach ($area['tables'] as $table) {
            $claimed[$table][] = $area['key'];
        }
    }
    foreach (DataAreas::ALWAYS_KEPT as $table) {
        $claimed[$table][] = 'kept';
    }
    $missing = [];
    foreach (Schema::getTableListing(schemaQualified: false) as $table) {
        if (in_array('tenant_id', Schema::getColumnListing($table), true) && count($claimed[$table] ?? []) !== 1) {
            $missing[$table] = $claimed[$table] ?? [];
        }
    }

    expect($missing)->toBe([]);
});

it('is given to one active administrator with two-factor only, and ends when the account changes hands (S-1743, review)', function () {
    resetOn();
    $employee = User::factory()->withTwoFactor()->create(['email' => 'worker@example.test']);
    app(RoleManager::class)->assign($employee, Role::query()->where('key', 'employee')->firstOrFail());
    $grant = fn (string $email): int => Artisan::call('projektrack:data-reset:grant', ['email' => $email, '--company' => app(TenantContext::class)->current()->slug]);

    expect($grant('worker@example.test'))->toBe(1)->and($grant('owner@example.test'))->toBe(0);
    app()->forgetScopedInstances();
    $this->actingAs($this->admin)->get('/admin/data-reset')->assertOk();
    expect(AuditEntry::query()->where('action', 'data_reset.right_granted')->sole()->actor_id)->toBeNull();

    // Another administrator can act on the holder as on anybody else; a new password voids the right.
    $this->admin->forceFill(['password' => 'Another-Synthetic-9!'])->save();
    app()->forgetScopedInstances();
    $this->actingAs($this->admin->refresh())->get('/admin/data-reset')->assertForbidden();

    expect($grant('owner@example.test'))->toBe(0)->and(Artisan::call('projektrack:data-reset:revoke', ['--company' => app(TenantContext::class)->current()->slug]))->toBe(0);
    app()->forgetScopedInstances();
    $this->actingAs($this->admin->refresh())->get('/admin/data-reset')->assertForbidden();
});

it('takes only known areas as a choice, so no free text reaches the audit log (S-1743, review)', function () {
    resetOn();
    resetGrant();

    $this->actingAs($this->admin)->post('/admin/data-reset/preview', ['keep_areas' => ['mia@example.test'], 'keep_users' => []])->assertSessionHasErrors('keep_areas.0');
    expect(AuditEntry::query()->where('action', 'data_reset.previewed')->count())->toBe(0);
});

it('never gives the right to a portal or service user (S-1743)', function () {
    resetOn();
    foreach (['portal', 'service'] as $type) {
        $this->admin->forceFill(['user_type' => $type])->save();
        expect(Artisan::call('projektrack:data-reset:grant', ['email' => 'owner@example.test', '--company' => app(TenantContext::class)->current()->slug]))->toBe(1);
    }
});
