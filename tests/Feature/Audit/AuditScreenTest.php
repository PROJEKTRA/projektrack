<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Audit\AuditBrowser;
use App\Audit\AuditLog;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpFoundation\StreamedResponse;

/*
 * BL-004: Admin > Security > Audit: browse, filter, export and check the audit log.
 */

beforeEach(function () {
    // People and roles are set up (and audited) days before the entries of the tests.
    $this->travelTo('2026-11-20 10:00:00');
    $this->tenant->update(['timezone' => 'Europe/Sarajevo']);
    $this->admin = User::factory()->withTwoFactor()->create(['name' => 'Ana Admin', 'locale' => 'en', 'timezone' => 'Europe/Sarajevo']);
    app(RoleManager::class)->assign($this->admin, Role::query()->where('key', 'admin')->firstOrFail());
    $this->worker = User::factory()->create(['name' => 'Edin Worker']);
    $this->travelTo('2026-12-01 10:00:00');
    $log = app(AuditLog::class);
    $log->record('users.invited', $this->worker, [], $this->admin);
    $this->travel(1)->days();
    $log->record('auth.login', $this->worker, [], $this->worker);
    $this->travel(1)->days();
    $log->record('backup.created', null, ['file' => 'x.bin']);
    $this->travel(1)->hours();
});

/** @param list<string> $permissions */
function auditUser(array $permissions): User
{
    $role = Role::query()->where('key', 'employee')->firstOrFail();
    app(RoleManager::class)->grant($role, $permissions);
    $user = User::factory()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, $role);

    return $user;
}

it('lists the entries of the tenant newest first, with actor, action and object, paged', function () {
    $this->actingAs($this->admin)->get('/admin/audit')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/Audit')
            ->where('entries.data.0.action', 'backup.created')
            ->where('entries.data.0.actor', ['type' => 'system', 'id' => null, 'name' => null])
            ->where('entries.data.0.occurred_at', '2026-12-03T10:00:00Z')
            ->where('entries.data.1.action', 'auth.login')
            ->where('entries.data.1.actor.name', 'Edin Worker')
            ->where('entries.data.1.subject', ['type' => 'users', 'id' => $this->worker->id])
            ->where('entries.data.2.action', 'users.invited')
            ->where('entries.data.2.actor.name', 'Ana Admin')
            ->where('entries.per_page', 50)
            ->where('actions', fn ($actions): bool => collect($actions)->intersect(['auth.login', 'backup.created', 'users.invited'])->count() === 3)
            ->where('actors', fn ($actors): bool => collect($actors)->contains(['id' => $this->admin->id, 'name' => 'Ana Admin']))
            ->where('canExport', true));
});

it('filters by period in the time zone of the user, actor and action', function () {
    $this->actingAs($this->admin);
    // 2.12. in Sarajevo is 1.12. 23:00 to 2.12. 23:00 UTC: only the sign-in.
    $this->get('/admin/audit?from=2026-12-02&to=2026-12-02')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('entries.total', 1)->where('entries.data.0.action', 'auth.login'));
    $this->get("/admin/audit?from=2026-12-01&to=2026-12-03&actor={$this->admin->id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('entries.total', 1)->where('entries.data.0.action', 'users.invited'));
    $this->get('/admin/audit?from=2026-12-01&to=2026-12-03&actor=system')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('entries.total', 1)->where('entries.data.0.action', 'backup.created'));
    $this->get('/admin/audit?action=auth.login')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('entries.total', 1)->where('filters.action', 'auth.login'));
    $this->get('/admin/audit?from=not-a-date')->assertSessionHasErrors('from');
});

it('exports the filtered list as CSV and XLSX in the time zone of the user, and audits the export', function () {
    $this->actingAs($this->admin);

    $csv = $this->post('/admin/audit/export', ['format' => 'csv', 'action' => 'auth.login'])->assertOk();
    expect($csv->headers->get('Content-Type'))->toBe('text/csv; charset=UTF-8')
        ->and($csv->headers->get('Content-Disposition'))->toContain('attachment')
        ->and($csv->headers->get('Cache-Control'))->toContain('no-store');
    $lines = explode("\r\n", trim(substr($csv->streamedContent(), 3)));
    expect($lines)->toHaveCount(2)
        ->and($lines[1])->toContain('2026-12-02T11:00:00+01:00')->toContain('auth.login')->toContain('Edin Worker')->not->toContain('backup.created');

    $xlsx = $this->post('/admin/audit/export', ['format' => 'xlsx', 'from' => '2026-12-01', 'to' => '2026-12-03'])->assertOk();
    expect($xlsx->headers->get('Content-Type'))->toBe('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    $file = tempnam(sys_get_temp_dir(), 'audit');
    file_put_contents((string) $file, (string) $xlsx->getContent());
    $sheet = IOFactory::load((string) $file)->getActiveSheet();
    @unlink((string) $file);
    // Header, the CSV export just recorded and the three entries.
    expect($sheet->getHighestRow())->toBe(5)
        ->and($sheet->getCell('C2')->getValue())->toBe('audit.exported')
        ->and($sheet->getCell('C3')->getValue())->toBe('backup.created')
        ->and($sheet->getCell('A3')->getValue())->toBe('2026-12-03T11:00:00+01:00');

    $exports = AuditEntry::query()->where('action', 'audit.exported')->orderBy('seq')->get();
    expect($exports)->toHaveCount(2)
        ->and($exports[0]->actor_id)->toBe($this->admin->id)
        ->and($exports[0]->contextData())->toBe(['action' => 'auth.login', 'actor' => null, 'count' => 1, 'format' => 'csv', 'from' => null, 'to' => null])
        ->and($exports[1]->contextData()['count'])->toBe(4);
});

it('refuses the list without core.audit.view and the export without core.audit.export', function () {
    $this->actingAs(auditUser([]))->get('/admin/audit')->assertForbidden();
    $this->post('/admin/audit/verify')->assertForbidden();

    $viewer = auditUser(['core.audit.view']);
    $this->actingAs($viewer)->get('/admin/audit')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('canExport', false));
    $this->post('/admin/audit/export', ['format' => 'csv'])->assertForbidden();
    expect(AuditEntry::query()->where('action', 'audit.exported')->exists())->toBeFalse();
});

it('checks the chain of this tenant only and the warning clears or stays', function () {
    $this->actingAs($this->admin);
    $other = Tenant::factory()->create();
    app(TenantContext::class)->run($other, fn () => app(AuditLog::class)->record('backup.created'));
    // The other tenant's chain is broken; checking this one must not look at it.
    DB::table('audit_log')->where('tenant_id', $other->id)->update(['context' => '{"x":1}']);

    // A warning from an earlier check that no longer holds is cleared ...
    DB::table('audit_chain_heads')->where('tenant_id', $this->tenant->id)->update(['broken_at_seq' => 2]);
    $this->get('/admin/audit')->assertInertia(fn (AssertableInertia $page) => $page->whereNot('auditWarning', null));
    $entries = DB::table('audit_log')->where('tenant_id', $this->tenant->id)->count();
    $this->from('/admin/audit')->post('/admin/audit/verify')->assertRedirect('/admin/audit');
    $this->get('/admin/audit')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('auditWarning', null)
        ->where('integrity.intact', true)
        ->where('integrity.checked', $entries)
        ->where('integrity.broken_at_seq', null));
    expect(DB::table('audit_chain_heads')->where('tenant_id', $other->id)->value('verified_at'))->toBeNull();

    // ... and a changed entry is found and named.
    DB::table('audit_log')->where('tenant_id', $this->tenant->id)->where('seq', 2)->update(['action' => 'auth.logout']);
    $this->travel(2)->minutes();
    $this->post('/admin/audit/verify');
    $this->get('/admin/audit')->assertInertia(fn (AssertableInertia $page) => $page
        ->whereNot('auditWarning', null)
        ->where('integrity.intact', false)
        ->where('integrity.broken_at_seq', 2));
});

it('exports on the web only by a form post with the CSRF token (SEC-34)', function () {
    $route = Route::getRoutes()->getByName('admin.audit.export');
    expect($route?->methods())->toBe(['POST'])
        ->and($route?->gatherMiddleware())->toContain('web');
    $this->actingAs($this->admin)->get('/admin/audit/export?format=csv')->assertNotFound();
    expect(AuditEntry::query()->where('action', 'audit.exported')->exists())->toBeFalse();
});

it('audits every manual check with its result, on the web and over the API (SEC-34)', function () {
    $this->actingAs($this->admin)->from('/admin/audit')->post('/admin/audit/verify');
    $web = AuditEntry::query()->where('action', 'audit.verified')->sole();
    expect($web->actor_id)->toBe($this->admin->id)
        ->and($web->contextData())->toBe(['broken_at_seq' => null, 'checked' => $web->seq - 1, 'intact' => true]);

    $this->travel(2)->minutes();
    $secret = app(ApiTokens::class)->create($this->admin, 'audit', ['core:admin'], 30)['secret'];
    auth()->forgetGuards();
    $this->withToken($secret)->postJson('/api/v1/audit/verify')->assertOk();
    expect(AuditEntry::query()->where('action', 'audit.verified')->count())->toBe(2);
});

it('runs one check per tenant at a time and at most once a minute (SEC-33)', function () {
    $secret = app(ApiTokens::class)->create($this->admin, 'audit', ['core:admin'], 30)['secret'];
    auth()->forgetGuards();

    $running = Cache::lock('audit-verify:'.$this->tenant->id, 60);
    expect($running->get())->toBeTrue();
    $this->withToken($secret)->postJson('/api/v1/audit/verify')->assertStatus(409);
    $this->actingAs($this->admin)->from('/admin/audit')->post('/admin/audit/verify')->assertRedirect('/admin/audit')
        ->assertInertiaFlash('toast.type', 'warning');
    expect(AuditEntry::query()->where('action', 'audit.verified')->exists())->toBeFalse();
    $running->release();

    auth()->forgetGuards();
    $this->withToken($secret)->postJson('/api/v1/audit/verify')->assertOk();
    auth()->forgetGuards();
    $this->withToken($secret)->postJson('/api/v1/audit/verify')->assertStatus(429);
    $this->travel(61)->seconds();
    auth()->forgetGuards();
    $this->withToken($secret)->postJson('/api/v1/audit/verify')->assertOk();
    expect(AuditEntry::query()->where('action', 'audit.verified')->count())->toBe(2);
});

it('limits export and check per tenant and user, and streams the CSV from the needed columns only (SEC-33)', function () {
    foreach (['admin.audit.export' => 'throttle:audit-export', 'admin.audit.verify' => 'throttle:audit-verify', 'api.v1.audit.export' => 'throttle:audit-export', 'api.v1.audit.verify' => 'throttle:audit-verify'] as $name => $limiter) {
        expect(Route::getRoutes()->getByName($name)?->gatherMiddleware())->toContain($limiter);
    }
    $request = Request::create('/admin/audit/export', 'POST');
    $request->setUserResolver(fn () => $this->admin);
    $limit = RateLimiter::limiter('audit-export')($request);
    expect($limit->key)->toContain((string) $this->tenant->id)->toContain($this->admin->id);

    $selects = [];
    DB::listen(function ($query) use (&$selects): void {
        if (str_contains($query->sql, 'audit_log') && str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
            $selects[] = $query->sql;
        }
    });
    $response = $this->actingAs($this->admin)->post('/admin/audit/export', ['format' => 'csv', 'action' => 'auth.login'])->assertOk();
    expect($response->baseResponse)->toBeInstanceOf(StreamedResponse::class)
        ->and($response->streamedContent())->toContain('auth.login')
        ->and(collect($selects)->filter(fn (string $sql): bool => str_contains($sql, '*') && ! str_contains($sql, 'count(*)')))->toBeEmpty()
        ->and(implode(' ', $selects))->not->toContain('"context"')
        ->and(AuditBrowser::XLSX_LIMIT)->toBe(10_000);
});

it('shows nothing of another tenant, also not in the export', function () {
    $other = Tenant::factory()->withDomain('other.test')->create();
    $intruder = app(TenantContext::class)->run($other, function (): User {
        $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
        app(RoleManager::class)->assign($user, Role::query()->where('key', 'admin')->firstOrFail());

        return $user;
    });

    $page = $this->actingAs($intruder)->get('http://other.test/admin/audit')->assertOk();
    $page->assertInertia(fn (AssertableInertia $p) => $p->where('actors', fn ($actors): bool => collect($actors)->pluck('id')->doesntContain($this->worker->id)));
    expect((string) $page->getContent())->not->toContain('Edin Worker')->not->toContain($this->worker->id);
    $csv = (string) $this->post('http://other.test/admin/audit/export', ['format' => 'csv', 'actor' => $this->worker->id])->assertOk()->streamedContent();
    expect(explode("\r\n", trim($csv)))->toHaveCount(1)->and($csv)->not->toContain('Edin');
});

it('offers the list, the export and the check over the API with the admin scope', function () {
    $secret = app(ApiTokens::class)->create($this->admin, 'audit', ['core:admin'], 30)['secret'];
    auth()->forgetGuards();

    $this->withToken($secret)->getJson('/api/v1/audit?action=auth.login')->assertOk()
        ->assertJsonPath('data.0.action', 'auth.login')
        ->assertJsonPath('data.0.actor.name', 'Edin Worker')
        ->assertJsonPath('total', 1);
    expect((string) $this->withToken($secret)->get('/api/v1/audit/export?format=csv')->assertOk()->streamedContent())->toContain('users.invited');
    $this->withToken($secret)->postJson('/api/v1/audit/verify')->assertOk()->assertJsonPath('intact', true)->assertJsonPath('broken_at_seq', null);

    $reader = auditUser(['core.audit.view', 'core.api_tokens.manage']);
    $readerSecret = app(ApiTokens::class)->create($reader, 'audit', ['core:admin'], 30)['secret'];
    auth()->forgetGuards();
    $this->withToken($readerSecret)->get('/api/v1/audit/export?format=csv')->assertForbidden();
});
