<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Authorization\UserType;
use App\Doctor\Doctor;
use App\Doctor\DoctorAccess;
use App\Files\FileStore;
use App\Licensing\EditionGate;
use App\Licensing\LicenseSeats;
use App\Models\AuditEntry;
use App\Models\BrandProfile;
use App\Models\Role;
use App\Models\SignUp;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\TenantModule;
use App\Models\User;
use App\Modules\Edition;
use App\Notifications\SignUpLink;
use App\Notifications\WorkspaceOpened;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Modules\Ai\Domain\ModelClient;

/*
 * S-1776: a company opens its workspace by itself.
 */

const SIGN_UP = 'http://start.example.test';

beforeEach(function () {
    config(['projektrack.sign_up.domain' => 'start.example.test']);
    Notification::fake();
});

/** @param array<string, mixed> $more */
function signUp(array $more = []): TestResponse
{
    return test()->post(SIGN_UP.'/signup', [
        'company' => 'Primjer d.o.o.', 'name' => 'Ana Primjer', 'email' => 'Ana@example.test', 'country' => 'BA', 'locale' => 'bs', ...$more,
    ]);
}

/** The address in the last mail. */
function signUpLink(): string
{
    $url = '';
    Notification::assertSentOnDemand(SignUpLink::class, function (SignUpLink $mail) use (&$url): bool {
        $url = $mail->url;

        return true;
    });

    return $url;
}

/** The workspaces but the one of the tests. */
function openedWorkspaces(): int
{
    return Tenant::query()->count() - 1;
}

it('opens a workspace only after the link in the mail was confirmed', function () {
    $this->get(SIGN_UP.'/signup')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('auth/SignUp')->where('sent', false));
    signUp()->assertSessionHasNoErrors()->assertRedirect(SIGN_UP.'/signup?language=bs');
    $this->get(SIGN_UP.'/signup')->assertInertia(fn (AssertableInertia $page) => $page->where('sent', true));
    expect(openedWorkspaces())->toBe(0)->and(SignUp::query()->sole()->email)->toBe('ana@example.test');

    $link = signUpLink();
    expect($link)->toMatch('#^http://start\.example\.test(:\d+)?/signup/#')->and(SignUp::query()->sole()->token)->not->toContain(basename((string) parse_url($link, PHP_URL_PATH)))->and($link)->toEndWith('?language=bs');
    // Programs that read mail open links: opening alone does nothing.
    $this->get($link)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('auth/SignUpConfirm')->where('valid', true)->where('company', 'Primjer d.o.o.'));
    expect(openedWorkspaces())->toBe(0);

    $answer = $this->post($link)->assertRedirect();
    $tenant = Tenant::query()->whereKeyNot($this->tenant->id)->sole();
    $host = TenantDomain::withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenant->id)->sole();
    // The address tells nothing about the company.
    expect($host->host)->toMatch('/^[a-z][a-z0-9]{11}\.start\.example\.test$/')->and($host->is_primary)->toBeTrue()
        ->and($tenant->slug)->not->toContain('primjer')
        ->and($tenant->only(['name', 'country_code', 'default_locale', 'base_currency', 'timezone', 'max_users', 'edition']))->toBe(['name' => 'Primjer d.o.o.', 'country_code' => 'BA', 'default_locale' => 'bs', 'base_currency' => 'BAM', 'timezone' => 'Europe/Sarajevo', 'max_users' => 3, 'edition' => 'community'])
        ->and(SignUp::query()->count())->toBe(0);
    $target = (string) $answer->headers->get('Location');
    expect($target)->toStartWith("http://{$host->host}:")->toContain('/reset-password/')->toContain('email=ana%40example.test');

    // The address says nothing, so nobody could guess it again: a mail keeps it.
    $admin = User::withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenant->id)->sole();
    Notification::assertSentTo($admin, WorkspaceOpened::class, function (WorkspaceOpened $mail) use ($admin, $host): bool {
        $text = (string) $mail->toMail($admin)->render();

        return str_contains($text, $host->host) && str_contains($text, '/login') && ! str_contains($text, 'reset-password');
    });

    // The password is set right there, without another mail.
    $this->get($target)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('auth/ResetPassword')->where('expired', false));
    app(TenantContext::class)->run($tenant, function (): void {
        $admin = User::query()->sole();
        expect($admin->name)->toBe('Ana Primjer')->and($admin->email_verified_at)->not->toBeNull()
            ->and(AuditEntry::query()->where('action', 'tenant.created')->sole()->contextData())->toMatchArray(['by' => 'sign_up'])
            ->and(TenantModule::query()->where('enabled', true)->count())->toBeGreaterThan(5);
    });

    // The link works once.
    $this->post($link)->assertRedirect();
    expect(openedWorkspaces())->toBe(1);
    $this->get($link)->assertInertia(fn (AssertableInertia $page) => $page->where('valid', false)->where('company', null));
});

it('is not there unless the operator has switched it on, and never on the address of a workspace', function () {
    $this->get('http://localhost/signup')->assertNotFound();
    $this->post('http://localhost/signup')->assertNotFound();
    // Nothing else is answered at the address of the sign-up.
    foreach (['/', '/login', '/dashboard', '/api/v1/me'] as $path) {
        $this->get(SIGN_UP.$path)->assertNotFound();
    }
    config(['projektrack.sign_up.domain' => '']);
    $this->get(SIGN_UP.'/signup')->assertNotFound();
    $this->get('http://localhost/signup')->assertNotFound();
});

it('lets the web server get certificates for the sign-up and for each workspace below it', function () {
    config(['projektrack.certificate_key' => 'synthetic-key']);
    $ask = fn (string $host) => $this->get('http://app/certificate?key=synthetic-key&domain='.$host)->status();
    expect([$ask('start.example.test'), $ask('abc.start.example.test')])->toBe([200, 404]);
    signUp();
    $this->post(signUpLink());
    expect($ask(TenantDomain::withoutGlobalScope(TenantScope::class)->where('host', 'like', '%.start.example.test')->sole()->host))->toBe(200);
    config(['projektrack.sign_up.domain' => '']);
    expect([$ask('start.example.test'), $ask('')])->toBe([404, 404]);
});

it('says the same for an address that is used here already', function () {
    User::factory()->create(['email' => 'ana@example.test']);
    $known = signUp();
    $unknown = signUp(['email' => 'new@example.test']);
    expect($known->getStatusCode())->toBe($unknown->getStatusCode())->and($known->headers->get('Location'))->toBe($unknown->headers->get('Location'));
    Notification::assertSentOnDemandTimes(SignUpLink::class, 2);
});

it('sends nothing to robots and only few mails to one address, and does not say so', function () {
    signUp(['website' => 'https://spam.example'])->assertRedirect(SIGN_UP.'/signup?language=bs')->assertSessionHasNoErrors();
    Notification::assertNothingSent();
    expect(SignUp::query()->count())->toBe(0);

    foreach (range(1, 5) as $i) {
        signUp()->assertRedirect(SIGN_UP.'/signup?language=bs')->assertSessionHasNoErrors();
    }
    Notification::assertSentOnDemandTimes(SignUpLink::class, 3);
    // One computer asks again and again.
    foreach (range(1, 4) as $i) {
        signUp(['email' => "a{$i}@example.test"]);
    }
    signUp(['email' => 'last@example.test'])->assertTooManyRequests();
});

it('puts nothing that was typed into the mail', function () {
    signUp(['company' => 'Buy at spam.example', 'name' => 'Click spam.example']);
    $mail = null;
    Notification::assertSentOnDemand(SignUpLink::class, function (SignUpLink $sent) use (&$mail): bool {
        $mail = $sent->toMail();

        return true;
    });
    expect((string) $mail->render())->not->toContain('spam.example')->toContain('/signup/')->and($mail->subject)->not->toContain('spam');
});

it('refuses what is no answer', function (array $wrong, string $field) {
    signUp($wrong)->assertSessionHasErrors($field);
    Notification::assertNothingSent();
})->with([
    [['email' => 'no address'], 'email'], [['company' => ''], 'company'], [['name' => ''], 'name'],
    [['country' => 'ZZ'], 'country'], [['locale' => 'qq'], 'locale'],
]);

it('asks for the consent once the operator has the texts', function () {
    config(['projektrack.sign_up.terms_url' => 'https://operator.example/terms', 'projektrack.sign_up.processing_url' => 'https://operator.example/processing']);
    signUp()->assertSessionHasErrors('accepted');
    signUp(['accepted' => true])->assertSessionHasNoErrors();
    $this->post(signUpLink());
    app(TenantContext::class)->run(Tenant::query()->whereKeyNot($this->tenant->id)->sole(), fn () => expect(AuditEntry::query()->where('action', 'tenant.created')->sole()->contextData())
        ->toMatchArray(['by' => 'sign_up', 'terms' => 'https://operator.example/terms', 'processing' => 'https://operator.example/processing']));
});

it('forgets a request nobody confirmed after 24 hours', function () {
    signUp();
    $link = signUpLink();
    $this->travel(25)->hours();
    $this->get($link)->assertInertia(fn (AssertableInertia $page) => $page->where('valid', false));
    $this->post($link);
    expect(openedWorkspaces())->toBe(0);
    $this->artisan('projektrack:sign-ups:prune')->assertSuccessful();
    expect(SignUp::query()->count())->toBe(0);
});

it('takes currency, time zone and language from the answers', function (string $country, string $currency, string $timezone) {
    config(['i18n.locales' => ['bs', 'en']]);
    signUp(['country' => $country, 'locale' => 'en']);
    $this->post(signUpLink());
    expect(Tenant::query()->whereKeyNot($this->tenant->id)->sole()->only(['base_currency', 'timezone', 'default_locale']))->toBe(['base_currency' => $currency, 'timezone' => $timezone, 'default_locale' => 'en']);
})->with([['DE', 'EUR', 'Europe/Berlin'], ['ES', 'EUR', 'Europe/Madrid'], ['US', 'USD', 'America/New_York'], ['XK', 'EUR', 'Europe/Belgrade']]);

it('holds three people until the operator allows more', function () {
    $this->tenant->update(['max_users' => 3]);
    $admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($admin, Role::query()->where('key', 'admin')->firstOrFail());
    User::factory()->create();
    $third = User::factory()->create();
    $role = Role::query()->where('key', 'employee')->sole()->id;
    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);
    $invite = fn () => $this->post('http://localhost/admin/users', ['name' => 'Fourth', 'email' => 'fourth@example.test', 'roles' => [$role]]);

    $invite()->assertSessionHasErrors(['email' => __('core:users.plan_full', ['count' => 3], 'en')]);
    expect(User::query()->count())->toBe(3);

    // Somebody who left makes room, and cannot come back into a full house.
    $this->post("http://localhost/admin/users/{$third->id}/deactivate")->assertSessionHasNoErrors();
    $invite()->assertSessionHasNoErrors();
    $this->post("http://localhost/admin/users/{$third->id}/reactivate");
    expect($third->fresh()->deactivated_at)->not->toBeNull();

    $this->artisan('projektrack:tenant:people', ['host' => 'localhost', 'count' => '4'])->assertSuccessful();
    $this->post("http://localhost/admin/users/{$third->id}/reactivate");
    expect($third->fresh()->deactivated_at)->toBeNull();
    $this->artisan('projektrack:tenant:people', ['host' => 'localhost', 'count' => 'all'])->assertSuccessful();
    expect($this->tenant->fresh()->max_users)->toBeNull();
    $this->artisan('projektrack:tenant:people', ['host' => 'unknown.test', 'count' => '4'])->assertFailed();
});

it('gives the free plan none of the commercial modules, whatever the installation has', function () {
    $gate = app(EditionGate::class);
    $before = $gate->allows(Edition::Business);
    $this->tenant->update(['max_users' => 3]);
    app(TenantContext::class)->set($this->tenant->fresh());
    expect(app(EditionGate::class)->allows(Edition::Business))->toBeFalse()->and(app(EditionGate::class)->allows(Edition::Community))->toBeTrue()->and($before)->toBeBool();
});

// Security review of S-1776.

/** The workspace of the tests becomes one a company opened itself. */
function freeWorkspace(Tenant $tenant): User
{
    $tenant->update(['max_users' => 3]);
    $admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($admin, Role::query()->where('key', 'admin')->firstOrFail());
    app(TenantContext::class)->set($tenant->refresh());

    return $admin;
}

it('lets a workspace nobody pays for send only few mails a day, in the name of the installation', function () {
    $admin = freeWorkspace($this->tenant);
    BrandProfile::query()->create(['product_name' => 'Synthetic Bank', 'email_sender_name' => 'Synthetic Bank']);
    app()->forgetScopedInstances();
    app(TenantContext::class)->set($this->tenant);
    config(['mail.default' => 'array']);
    $sent = fn (): int => app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->count();
    foreach (range(1, 52) as $i) {
        Mail::raw('x', fn ($mail) => $mail->to("p{$i}@example.test")->subject('x'));
    }
    expect($sent())->toBe(50)
        ->and(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->first()->getOriginalMessage()->getFrom()[0]->getName())->toBe(config('brand.email_sender_name') ?: config('brand.name'));

    // Who invites is told, and nobody is added.
    $role = Role::query()->where('key', 'employee')->sole()->id;
    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
        ->post('/admin/users', ['name' => 'P', 'email' => 'p@example.test', 'roles' => [$role]])->assertSessionHasErrors('email');
    expect(User::query()->where('email', 'p@example.test')->exists())->toBeFalse();

    // Another one is not limited.
    $this->tenant->update(['max_users' => null]);
    app(TenantContext::class)->set($this->tenant->refresh());
    Mail::raw('x', fn ($mail) => $mail->to('p@example.test')->subject('x'));
    expect($sent())->toBe(51);
});

it('counts a mailbox once, whatever stands behind the plus, and a subscriber by the block of addresses', function () {
    foreach (['a+1', 'a+2', 'A+3', 'a'] as $name) {
        signUp(['email' => "{$name}@example.test"])->assertSessionHasNoErrors();
    }
    expect(SignUp::query()->count())->toBe(3);
    foreach (range(1, 11) as $i) {
        $status = $this->withServerVariables(['REMOTE_ADDR' => "2001:db8:1:2::{$i}"])->post(SIGN_UP.'/signup', [])->status();
    }
    expect($status)->toBe(429);
});

it('opens only so many workspaces a day, and tells the operator', function () {
    config(['projektrack.sign_up.per_day' => 1]);
    $full = fn (): bool => collect(app(Doctor::class)->run('http://localhost', false))->firstWhere('check', 'sign_up_full')->ok;
    signUp();
    $first = signUpLink();
    signUp(['email' => 'b@example.test']);
    $second = signUpLink();
    expect($full())->toBeTrue();
    $this->post($first)->assertRedirect();
    $this->post($second)->assertStatus(429);
    expect(openedWorkspaces())->toBe(1)->and($full())->toBeFalse()->and(SignUp::query()->count())->toBe(1);
    $this->travel(25)->hours();
    expect($full())->toBeTrue();
    // Ten times as many mails.
    foreach (range(1, 12) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => "192.0.2.{$i}"]);
        signUp(['email' => "c{$i}@example.test"]);
    }
    expect(SignUp::query()->where('email', 'like', 'c%')->count())->toBe(10);
});

it('gives nobody who signed up the rights of the operator', function () {
    config(['doctor.operator_tenant' => '']);
    $access = app(DoctorAccess::class);
    expect($access->operatorTenant()?->id)->toBe($this->tenant->id);
    $free = Tenant::factory()->withDomain('free.test')->create(['max_users' => 3]);
    expect($access->operatorTenant()?->id)->toBe($this->tenant->id);
    $this->tenant->update(['max_users' => 3]);
    expect($access->operatorTenant())->toBeNull()->and($free->exists)->toBeTrue();
});

it('writes the link with the address of the settings and keeps it out of the session', function () {
    $this->call('POST', 'http://start.example.test:4444/signup', ['company' => 'P', 'name' => 'A', 'email' => 'a@example.test', 'country' => 'BA', 'locale' => 'bs']);
    $link = signUpLink();
    expect($link)->not->toContain('4444');
    $this->get($link)->assertOk();
    expect(json_encode(session()->all()))->not->toContain(explode('/', (string) parse_url($link, PHP_URL_PATH))[3]);
});

it('counts nobody of such a workspace as a user of the license, and offers it no server of the own network', function () {
    config(['ai.internal_origins' => ['http://10.0.0.5:11434']]);
    expect(ModelClient::allows('http://10.0.0.5:11434/v1'))->toBeTrue();
    User::factory()->create(['user_type' => UserType::Full]);
    $used = app(LicenseSeats::class)->used(UserType::Full);
    $this->tenant->update(['max_users' => 3]);
    app(TenantContext::class)->set($this->tenant->refresh());
    expect($used)->toBeGreaterThan(0)->and(app(LicenseSeats::class)->used(UserType::Full))->toBe(0)
        ->and(ModelClient::allows('http://10.0.0.5:11434/v1'))->toBeFalse();
});

it('warns when the domain of the sign-up is the address of a workspace', function () {
    $ok = fn (): bool => collect(app(Doctor::class)->run('http://localhost', false))->firstWhere('check', 'sign_up_host')->ok;
    expect($ok())->toBeTrue();
    config(['projektrack.sign_up.domain' => 'localhost']);
    expect($ok())->toBeFalse();
});

it('gives a workspace nobody pays for less room for files (S-1780, SGN-3)', function () {
    config(['uploads.quota_free_mb' => 1, 'uploads.quota_tenant_mb' => 100, 'uploads.quota_user_daily_mb' => 100]);
    $user = User::factory()->create();
    $room = fn (): bool => app(FileStore::class)->hasRoom($user, 2 * 1024 * 1024);
    expect($room())->toBeTrue();
    $this->tenant->update(['max_users' => 3]);
    app(TenantContext::class)->set($this->tenant->fresh());
    expect($room())->toBeFalse();
});
