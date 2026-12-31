<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Api\OpenApiDocument;
use App\Auth\LoginThrottle;
use App\Auth\Sessions;
use App\Auth\TwoFactor\ResetTwoFactor;
use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Http\Middleware\GuardApiRequest;
use App\Models\ApiToken;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\StoredFile;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Notifications\IssueTokenCreated;
use App\Notifications\TwoFactorWasReset;
use App\Tenancy\TenantContext;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use PragmaRX\Google2FA\Google2FA;

/*
 * S-0913: REST API with personal access tokens and an OpenAPI document.
 */

function apiUser(string $role = 'employee'): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    $model = Role::query()->where('key', $role)->firstOrFail();
    // An integration user: the role may use API tokens (admins grant this).
    app(RoleManager::class)->grant($model, ['core.api_tokens.manage']);
    app(RoleManager::class)->assign($user, $model);

    return $user;
}

/** @param list<string> $scopes */
function tokenFor(User $user, array $scopes, int $days = 90): string
{
    return app(ApiTokens::class)->create($user, 'test', $scopes, $days)['secret'];
}

/** The scope invoices:issue exists only with its module. */
function issuingModules(): void
{
    foreach (['crm', 'projects', 'rates', 'timesheets', 'service_reports', 'invoices'] as $module) {
        app(TenantModules::class)->enable($module);
    }
}

describe('tokens', function () {
    it('creates a scoped token in the settings, shows it once and stores only its hash', function () {
        $admin = apiUser('admin');

        $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->from('/settings/api-tokens')
            ->post('/settings/api-tokens', ['name' => 'Payroll export', 'scopes' => ['core:read'], 'days' => 30])
            ->assertSessionHasNoErrors();

        $token = ApiToken::query()->sole();
        // The secret travels once, in the flash data of the next page.
        $page = $this->actingAs($admin)->get('/settings/api-tokens');
        preg_match('/[0-9a-z]{26}\|ptk_[A-Za-z0-9]+/', (string) $page->getContent(), $found);
        $secret = $found[0] ?? null;

        expect($secret)->toBeString()->toStartWith($token->id.'|ptk_')
            ->and($token->token)->toBe(hash('sha256', explode('|', $secret, 2)[1]))
            ->and($token->token)->not->toContain('ptk_')
            ->and($token->abilities)->toBe(['core:read'])
            ->and($token->expires_at->isSameDay(now()->addDays(30)))->toBeTrue()
            ->and(json_encode(AuditEntry::query()->where('action', 'api_tokens.created')->sole()->contextData()))->not->toContain('ptk_');

        // Never again, and the page is not kept in caches.
        $plain = explode('|', $secret, 2)[1];
        expect($page->headers->get('Cache-Control'))->toContain('no-store');
        $page = $this->actingAs($admin)->get('/settings/api-tokens');
        expect((string) $page->getContent())->not->toContain($plain);
        $page->assertInertia(fn (AssertableInertia $p) => $p->component('settings/ApiTokens')->where('tokens.0.name', 'Payroll export'));
    });

    it('needs a recent confirmation, the permission, known scopes and at most a year', function () {
        $admin = apiUser('admin');

        $this->actingAs($admin)->post('/settings/api-tokens', ['name' => 'x', 'scopes' => ['core:read'], 'days' => 30])
            ->assertRedirect(route('password.confirm'));

        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
            ->post('/settings/api-tokens', ['name' => 'x', 'scopes' => ['core:everything'], 'days' => 400])
            ->assertSessionHasErrors(['scopes.0', 'days']);

        $light = User::factory()->create();
        $this->actingAs($light)->get('/settings/api-tokens')->assertForbidden();
    });

    it('makes a token that may issue documents only with a fresh authenticator code, and mails the owner (BL-076)', function () {
        Notification::fake();
        issuingModules();
        $admin = apiUser('admin');
        $admin->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP')])->save();
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);
        $issue = ['name' => 'ERP', 'scopes' => ['invoices:read', 'invoices:issue'], 'days' => 365];

        $this->post('/settings/api-tokens', $issue)->assertSessionHasErrors('code');
        // The password does not stand in for the code here.
        $this->post('/settings/api-tokens', [...$issue, 'code' => 'password'])->assertSessionHasErrors('code');
        expect(ApiToken::query()->count())->toBe(0);
        Notification::assertNothingSent();

        $code = (new Google2FA)->getCurrentOtp('JBSWY3DPEHPK3PXP');
        $this->post('/settings/api-tokens', [...$issue, 'code' => $code])->assertSessionHasNoErrors();
        expect(ApiToken::query()->sole()->expires_at->isSameDay(now()->addDays(30)))->toBeTrue();
        Notification::assertSentTo($admin, IssueTokenCreated::class, function (IssueTokenCreated $notice): bool {
            $mail = (string) $notice->toMail()->render();

            return str_contains($mail, 'ERP') && ! str_contains($mail, 'ptk_');
        });

        // A code works once; other scopes need none and send nothing.
        $this->post('/settings/api-tokens', [...$issue, 'code' => $code])->assertSessionHasErrors('code');
        $this->post('/settings/api-tokens', ['name' => 'x', 'scopes' => ['invoices:read'], 'days' => 30])->assertSessionHasNoErrors();
        Notification::assertSentTimes(IssueTokenCreated::class, 1);
    });

    it('makes no issuing token without two-factor sign-in and counts wrong codes towards the lock (BL-076)', function () {
        issuingModules();
        $user = apiUser();
        $issue = ['name' => 'ERP', 'scopes' => ['invoices:issue'], 'days' => 30, 'code' => '000000'];
        $user->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
            ->post('/settings/api-tokens', $issue)->assertRedirect(route('security.edit'));
        expect(ApiToken::query()->count())->toBe(0);

        $user->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        foreach (range(1, 5) as $attempt) {
            $this->post('/settings/api-tokens', $issue)->assertSessionHasErrors('code');
        }
        expect(app(LoginThrottle::class)->availableIn($user->email))->toBeGreaterThan(0);
        $this->post('/settings/api-tokens', [...$issue, 'code' => (new Google2FA)->getCurrentOtp('JBSWY3DPEHPK3PXP')])->assertSessionHasErrors('code');
        expect(ApiToken::query()->count())->toBe(0);
    });

    it('revokes a token, which then stops working', function () {
        $user = apiUser('admin');
        $secret = tokenFor($user, ['core:read']);
        $id = ApiToken::query()->sole()->id;

        $this->actingAs($user)->delete("/settings/api-tokens/{$id}")->assertRedirect();
        auth()->forgetGuards();

        $this->withToken($secret)->getJson('/api/v1/me')->assertUnauthorized();
    });
});

describe('scopes and permissions', function () {
    it('reads with a read token and nothing more', function () {
        $user = apiUser();
        $user->notify(new TwoFactorWasReset);
        $secret = tokenFor($user, ['core:read']);

        $this->withToken($secret)->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('id', $user->id)
            ->assertJsonPath('scopes', ['core:read']);
        $this->withToken($secret)->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('data.0.message', __('core:two_factor.reset_notice', [], 'en'));

        $this->withToken($secret)->postJson('/api/v1/notifications/read')->assertForbidden();
        $this->withToken($secret)->getJson('/api/v1/settings/core')->assertForbidden();
    });

    it('applies the same permissions as the UI, whatever the token scope', function () {
        // core:admin scope, but the user may not manage settings.
        $secret = tokenFor(apiUser(), ['core:admin']);
        $this->withToken($secret)->getJson('/api/v1/settings/core')->assertForbidden();
        auth()->forgetGuards();

        $admin = apiUser('admin');
        $this->withToken(tokenFor($admin, ['core:admin']))->getJson('/api/v1/settings/core')
            ->assertOk()
            ->assertJsonPath('component', 'core')
            ->assertJsonPath('values.email_notifications', true);
    });

    it('refuses expired tokens, session cookies and missing tokens', function () {
        $user = apiUser();
        $secret = tokenFor($user, ['core:read'], 1);

        $this->travel(2)->days();
        $this->withToken($secret)->getJson('/api/v1/me')->assertUnauthorized();

        // A signed-in browser session is not an API client.
        $this->actingAs($user)->getJson('/api/v1/me')->assertUnauthorized();
        auth()->forgetGuards();
        $this->getJson('/api/v1/me')->assertUnauthorized();
    });

    it('keeps a token inside its tenant', function () {
        $secret = tokenFor(apiUser(), ['core:read']);
        Tenant::factory()->withDomain('other.test')->create();

        $this->withToken($secret)->getJson('http://other.test/api/v1/me')->assertUnauthorized();
    });

    it('uploads and downloads files with the same rules as the UI', function () {
        Storage::fake('local');
        $user = apiUser();
        $write = tokenFor($user, ['core:write', 'core:read']);

        $id = $this->withToken($write)->post('/api/v1/files', ['file' => UploadedFile::fake()->createWithContent('a.txt', 'hello'), 'context' => 'attachments'], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('id');
        $this->withToken($write)->post('/api/v1/files', ['file' => UploadedFile::fake()->createWithContent('x.svg', '<svg/>'), 'context' => 'attachments'], ['Accept' => 'application/json'])
            ->assertUnprocessable();

        expect($this->withToken($write)->get("/api/v1/files/{$id}")->assertOk()->streamedContent())->toBe('hello');

        // Another user's token: the file is not theirs to read.
        auth()->forgetGuards();
        $this->withToken(tokenFor(apiUser(), ['core:read']))->getJson("/api/v1/files/{$id}")->assertForbidden();
        expect(StoredFile::query()->count())->toBe(1);
    });

    it('limits each token to 60 requests a minute', function () {
        $secret = tokenFor(apiUser(), ['core:read']);

        foreach (range(1, 60) as $request) {
            $this->withToken($secret)->getJson('/api/v1/me')->assertOk();
        }

        $this->withToken($secret)->getJson('/api/v1/me')->assertTooManyRequests();
    });
});

describe('OpenAPI', function () {
    it('documents every API route and the committed document is current', function () {
        $document = app(OpenApiDocument::class);

        expect($document->undocumented())->toBe([])
            ->and((string) file_get_contents(base_path(OpenApiDocument::PATH)))->toBe($document->json());

        $spec = $document->build();
        expect($spec['openapi'])->toBe('3.1.0')
            ->and($spec['paths']['/api/v1/me']['get']['x-scope'])->toBe('core:read')
            ->and($spec['paths']['/api/v1/settings/{component}']['get']['x-permission'])->toBe('core.settings.manage');
    });

    it('fails the check for an undocumented route', function () {
        Route::middleware('api')->get('api/v1/_test/undocumented', fn () => 'x');

        expect(app(OpenApiDocument::class)->undocumented())->toContain('GET api/v1/_test/undocumented');
        $this->artisan('projektrack:api:openapi', ['--check' => true])->assertFailed();
    });
});

it('keeps tokens of another tenant out of reach in the database layer', function () {
    $foreign = Tenant::factory()->create();
    app(TenantContext::class)->run($foreign, fn () => tokenFor(User::factory()->create(), ['core:read']));

    expect(ApiToken::query()->count())->toBe(0);
});

describe('security review findings', function () {
    it('ends every token when the account is recovered', function (Closure $recover) {
        $user = apiUser('admin');
        $secret = tokenFor($user, ['core:read']);

        $recover($user);
        auth()->forgetGuards();

        expect(ApiToken::query()->count())->toBe(0);
        $this->withToken($secret)->getJson('/api/v1/me')->assertUnauthorized();
        expect(AuditEntry::query()->where('action', 'api_tokens.revoked_all')->exists())->toBeTrue();
    })->with([
        'password reset or other sessions ended' => [fn (User $user) => app(Sessions::class)->endAll($user)],
        'two-factor reset by an admin' => [fn (User $user) => app(ResetTwoFactor::class)($user, apiUser('admin'))],
    ]);

    it('refuses tokens of users who lost the right to use tokens or lack required two-factor', function () {
        $user = apiUser('admin');
        $secret = tokenFor($user, ['core:read']);

        // The role now requires two-factor and the user has none.
        $user->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
        $this->withToken($secret)->getJson('/api/v1/me')->assertForbidden();

        // Roles removed: no core.api_tokens.manage any more.
        auth()->forgetGuards();
        $employee = apiUser();
        $other = tokenFor($employee, ['core:read']);
        DB::table('user_roles')->where('user_id', $employee->id)->delete();
        app(Permissions::class)->flush();
        $this->withToken($other)->getJson('/api/v1/me')->assertForbidden();
    });

    it('refuses a route that declares no scope, and every route declares what the document says', function () {
        Route::middleware(['auth:sanctum', 'access:self', GuardApiRequest::class])->get('api/v1/_test/no-scope', fn () => 'open');
        $this->withToken(tokenFor(apiUser(), ['core:read']))->get('/api/v1/_test/no-scope')->assertForbidden();

        $spec = app(OpenApiDocument::class)->build();
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/') || str_contains($route->uri(), '_test')) {
                continue;
            }
            $operation = $spec['paths']['/'.$route->uri()][strtolower(array_values(array_diff($route->methods(), ['HEAD']))[0])];
            expect($route->gatherMiddleware())->toContain('scope:'.$operation['x-scope']);
            // A right in single projects cannot stand at the route: these modules ask for it themselves (CrossTenantHttpTest and the tests of the module).
            $inside = array_filter($route->gatherMiddleware(), fn (mixed $m): bool => in_array($m, ['module:work', 'module:automation', 'module:automation_pro', 'module:signoff', 'module:signoff,ending'], true)) !== [];
            if (isset($operation['x-permission']) && ! $inside) {
                // "anywhere": in one project at least.
                expect(array_intersect($route->gatherMiddleware(), ['permission:'.$operation['x-permission'], 'permission:'.$operation['x-permission'].',anywhere']))->not->toBe([], $route->uri());
            }
        }
    });

    it('answers unknown records without naming models', function () {
        $response = $this->withToken(tokenFor(apiUser(), ['core:read']))->getJson('/api/v1/files/'.Str::ulid())->assertNotFound();

        expect($response->json('message'))->toBe(__('core:errors.404.title'))
            ->and((string) $response->getContent())->not->toContain('App\\Models');
    });

    it('gives other sites no cross-origin access', function () {
        $response = $this->withToken(tokenFor(apiUser(), ['core:read']))
            ->getJson('/api/v1/me', ['Origin' => 'https://evil.example'])
            ->assertOk();

        expect($response->headers->has('Access-Control-Allow-Origin'))->toBeFalse();
    });

    it('never treats a wildcard as a scope', function () {
        $user = apiUser();
        $secret = $user->createToken('wild', ['*'], now()->addDay())->plainTextToken;

        $this->withToken($secret)->getJson('/api/v1/me')->assertForbidden();
    });
});

describe('token housekeeping (BL-012)', function () {
    it('writes last_used_at at most once a minute per token', function () {
        // The column keeps whole seconds; a running clock would make 59 seconds 60 under load.
        $this->freezeSecond();
        $secret = tokenFor(apiUser(), ['core:read']);
        $writes = 0;
        DB::listen(function (QueryExecuted $query) use (&$writes): void {
            if (str_starts_with(strtolower(ltrim($query->sql)), 'update') && str_contains($query->sql, 'api_tokens')) {
                $writes++;
            }
        });

        $this->withToken($secret)->getJson('/api/v1/me')->assertOk();
        auth()->forgetGuards();
        $this->travel(59)->seconds();
        $this->withToken($secret)->getJson('/api/v1/me')->assertOk();
        expect($writes)->toBe(1);

        auth()->forgetGuards();
        $this->travel(2)->seconds();
        $this->withToken($secret)->getJson('/api/v1/me')->assertOk();
        expect($writes)->toBe(2)
            ->and(ApiToken::query()->sole()->last_used_at?->getTimestamp())->toBe(now()->getTimestamp());
    });

    it('prunes tokens expired longer than the configured days, in every tenant on its own, and logs the count', function () {
        config(['sanctum.prune_expired_after_days' => 30]);
        Log::spy();
        $user = apiUser();
        tokenFor($user, ['core:read'], 1);
        tokenFor($user, ['core:read'], 40);
        $other = Tenant::factory()->create();
        app(TenantContext::class)->run($other, fn () => tokenFor(User::factory()->create(), ['core:read'], 1));

        // The 1 day tokens expired 48 days ago, the 40 day token 9 days ago.
        $this->travel(49)->days();
        $this->artisan('projektrack:api-tokens:prune')->assertSuccessful();

        expect(ApiToken::query()->pluck('name')->all())->toHaveCount(1)
            ->and(ApiToken::query()->sole()->expires_at->isPast())->toBeTrue()
            ->and(app(TenantContext::class)->run($other, fn (): int => ApiToken::query()->count()))->toBe(0);
        Log::shouldHaveReceived('info')->with('Expired API tokens pruned', ['tenant_id' => $this->tenant->id, 'count' => 1])->once();
        Log::shouldHaveReceived('info')->with('Expired API tokens pruned', ['tenant_id' => $other->id, 'count' => 1])->once();
        expect(AuditEntry::query()->where('action', 'like', 'api_tokens.%')->where('action', '!=', 'api_tokens.created')->count())->toBe(0);
    });

    it('runs the pruning every day', function () {
        $event = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => str_contains((string) $event->command, 'projektrack:api-tokens:prune'));

        expect($event)->not->toBeNull()
            ->and($event->expression)->toMatch('/^\d+ \d+ \* \* \*$/');
    });
});
