<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Authorization\UserType;
use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\KeepToPortal;
use App\Http\Middleware\ThrottleRequests;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;

/*
 * S-1970: an account of a customer reaches the portal and nothing else. Whatever is not marked for it is 404, also
 * what is added later.
 */

/** What an account of the portal reaches besides the pages of the portal and what is open to everybody. */
const PORTAL_OWN = [
    'logout', 'security.edit', 'user-password.update', 'password.confirm', 'password.confirm.store', 'password.confirmation',
    'two-factor.enable', 'two-factor.disable', 'two-factor.confirm', 'two-factor.qr-code', 'two-factor.secret-key',
    'two-factor.recovery-codes', 'two-factor.regenerate-recovery-codes', 'two-factor.new-app.store', 'two-factor.new-app.show', 'two-factor.new-app.update',
];

/** An address the route answers to, with a value of the right form for each part. */
function gateAddress(RouteDefinition $route): string
{
    $values = ['01kkkkkkkkkkkkkkkkkkkkkkkk', '1', 'en', 'core', '2026-01-01', '2026', 'pdf', 'ab.cd', str_repeat('a', 16), str_repeat('a', 64), str_repeat('A', 43)];
    $uri = preg_replace_callback('/\{(\w+)(?::\w+)?\??\}/', function (array $part) use ($route, $values): string {
        $rule = $route->wheres[$part[1]] ?? '[^/]+';

        // A rule that is a list of words is met by its first word.
        return array_find([...$values, ...explode('|', $rule)], fn (string $value): bool => preg_match('#\A(?:'.str_replace('#', '\#', $rule).')\z#', $value) === 1) ?? throw new RuntimeException("No value for {$part[1]} of {$route->uri()}");
    }, $route->uri());

    return '/'.ltrim((string) $uri, '/');
}

/** @return array<string, RouteDefinition> every route an account of the portal must not reach */
function gateClosed(): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->reject(fn (RouteDefinition $r): bool => array_intersect(['access:portal', 'access:public', 'guest:web'], $r->gatherMiddleware()) !== [])
        ->reject(fn (RouteDefinition $r): bool => in_array($r->getName(), PORTAL_OWN, true) || str_starts_with($r->uri(), '_inertia/devtools/'))
        ->keyBy(fn (RouteDefinition $r): string => "{$r->methods()[0]} {$r->uri()}")->all();
}

beforeEach(function () {
    $this->lena = User::factory()->portal()->create(['name' => 'Lena', 'email' => 'lena@example.com', 'locale' => 'en', 'password' => 'a-long-password-of-lena']);
    app(RoleManager::class)->assign($this->lena, Role::query()->where('key', 'customer')->sole());
});

it('answers 404 to an account of the portal on every route of the installation that is not marked for it', function () {
    $this->withoutMiddleware(ThrottleRequests::class);
    // Every module that can be on: a page that is off would be 404 for everybody.
    foreach (['timesheets', 'work', 'quotes', 'service_reports', 'absences', 'automation', 'expenses', 'bank', 'ai'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    $this->actingAs($this->lena)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    // The API knows tokens only: one that was made for the account all the same.
    $token = ['Authorization' => 'Bearer '.app(ApiTokens::class)->create($this->lena, 'App', ['crm:read'])['secret']];
    $closed = gateClosed();
    expect(count($closed))->toBeGreaterThan(300);

    $open = [];
    foreach ($closed as $id => $route) {
        // By the gate, not because the record of the address is missing.
        $guarded = array_intersect([KeepToPortal::class, GuardApiRequest::class], app('router')->gatherRouteMiddleware($route)) !== [];
        foreach (str_starts_with($route->uri(), 'api/') ? [true] : [false, true] as $json) {
            $address = gateAddress($route);
            $status = ($json || str_starts_with($route->uri(), 'api/')
                ? $this->json($route->methods()[0], $address, [], str_starts_with($route->uri(), 'api/') ? $token : [])
                : $this->call($route->methods()[0], $address))->getStatusCode();
            if ($status !== 404 || ! $guarded) {
                $open[] = "{$id}: {$status}".($guarded ? '' : ' without a gate');
            }
        }
    }

    expect($open)->toBe([]);
});

it('closes a page that is added later, without a line written for it', function () {
    Route::middleware(['web', 'auth', 'access:self'])->get('/_test/new-page', fn (): string => 'new');
    Route::middleware(['web', 'auth', 'access:portal'])->get('/_test/portal-page', fn (): string => 'portal');

    $this->actingAs(User::factory()->create())->get('/_test/new-page')->assertOk();
    $this->get('/_test/portal-page')->assertNotFound();
    $this->actingAs($this->lena)->get('/_test/new-page')->assertNotFound();
    $this->get('/_test/portal-page')->assertOk();
});

it('answers 404 to a token that was made for an account of the portal in the database', function () {
    $secret = app(ApiTokens::class)->create($this->lena, 'App', ['crm:read'])['secret'];

    $this->getJson(route('api.v1.me'), ['Authorization' => "Bearer {$secret}"])->assertNotFound();
    $this->getJson(route('api.v1.crm.companies.index'), ['Authorization' => "Bearer {$secret}"])->assertNotFound();
});

it('keeps an account in the portal that holds the role of an employee by mistake', function () {
    DB::table('user_roles')->insert(['tenant_id' => $this->tenant->id, 'user_id' => $this->lena->id, 'role_id' => Role::query()->where('key', 'admin')->sole()->id, 'created_at' => now()]);

    $this->actingAs($this->lena)->get('/dashboard')->assertNotFound();
    $this->get('/admin/users')->assertNotFound();
    expect($this->lena->can('core.users.manage'))->toBeFalse();
});

it('says 404 with nothing about the program', function () {
    $page = $this->actingAs($this->lena)->get('/dashboard')->assertNotFound()->getContent();

    expect($page)->not->toContain('Projektrack')->and($page)->not->toContain(config('app.version', '0.'));
});

it('opens own password and second factor, with nothing about rights, modules or the version in the data', function () {
    $this->actingAs($this->lena)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])
        ->get(route('security.edit'))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('settings/Security')
            ->where('portal', true)
            ->where('auth', ['user' => ['name' => 'Lena', 'email' => 'lena@example.com', 'compact' => false], 'permissions' => [], 'permissionsAnywhere' => []])
            ->where('sessions', null)->where('otherSessions', null)->where('passkeys', [])
            ->missing('country')->missing('licenseAccess')->missing('licenseWarning')->missing('doctorAlerts')->missing('auditWarning')->missing('commandWindow')->missing('unreadNotifications')->missing('modules'));
});

it('hands out texts of the portal only, and none of another module', function () {
    $url = '';
    $this->actingAs($this->lena)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->get(route('security.edit'))
        ->assertInertia(function (AssertableInertia $page) use (&$url) {
            $url = $page->toArray()['props']['strings']['url'];

            return $page;
        });
    $texts = array_keys($this->get($url)->assertOk()->json('messages'));

    expect($texts)->toContain('core:settings.security.password.title')
        ->and(array_filter($texts, fn (string $id): bool => ! str_starts_with($id, 'core:') && ! str_contains($id, ':portal.')))->toBe([])
        ->and(array_filter($texts, fn (string $id): bool => str_starts_with($id, 'core:audit.') || str_starts_with($id, 'core:doctor.')))->toBe([]);
    $this->get(str_replace('/portal/', '/signed-in/', $url))->assertNotFound();
    // Nobody without an account learns that there is a portal.
    auth()->logout();
    $this->get($url)->assertRedirect(route('login'));
});

it('never lets an account of the type Service sign in', function () {
    $robot = User::factory()->create(['email' => 'robot@example.com', 'password' => 'a-long-password-of-it', 'user_type' => UserType::Service]);

    $this->post(route('login.store'), ['email' => 'robot@example.com', 'password' => 'a-long-password-of-it'])->assertSessionHasErrors('email');
    $this->assertGuest();
    // Nor with a session that somebody made for it.
    $this->actingAs($robot)->get('/dashboard')->assertRedirect(route('login'));
});

it('has a value for the parts of every address', function () {
    foreach (gateClosed() as $route) {
        expect($route->matches(Request::create(gateAddress($route), $route->methods()[0]), false))->toBeTrue($route->uri());
    }
});
