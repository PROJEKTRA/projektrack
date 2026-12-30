<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Providers;

use App\Auth\NotCommonPassword;
use App\Automation\Happened;
use App\Backup\BackupKeys;
use App\Branding\Brand;
use App\Branding\SetMailSender;
use App\Console\GuardedMigrate;
use App\DataReset\DataAreas;
use App\DataReset\DataResetRight;
use App\Doctor\FindingSource;
use App\Integrations\Webhooks;
use App\Licensing\InstanceId;
use App\Licensing\InstanceLicense;
use App\Licensing\LicenseKeys;
use App\Licensing\Trial;
use App\Models\ApiToken;
use App\Models\User;
use App\Privacy\AccountRecords;
use App\Privacy\ContactLinks;
use App\Privacy\ContactRecords;
use App\Privacy\PersonalRecords;
use App\SecondLook\SecondLooks;
use App\Settings\Settings;
use App\Settings\SettingsSaving;
use App\SharedLinks\SharedLinks;
use App\SharedLinks\SharedLinkTargets;
use App\Update\Kept;
use App\Update\KeptCore;
use App\Update\Place;
use App\Update\UpdateFindings;
use App\Users\OwnApproval;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Console\Migrations\MigrateCommand;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Settings of the current tenant, read once per request (S-0912).
        $this->app->scoped(Settings::class);
        // It knows while somebody only asks.
        $this->app->scoped(SecondLooks::class);
        // Shareable object types; modules register theirs (S-0987).
        $this->app->singleton(SharedLinkTargets::class);
        // What each module holds of the company's data (S-1743); the areas of the core first.
        $this->app->singleton(DataAreas::class, function (): DataAreas {
            $areas = new DataAreas;
            $areas->add('people', ['users', 'departments', 'department_stays', 'user_identities', 'passkeys', 'invitation_tokens', 'saved_views', 'saved_view_tiles', 'notifications', 'notification_preferences', 'api_tokens', 'password_reset_tokens']);
            $areas->add('settings', ['settings', 'string_overrides', 'tenant_languages', 'brand_profiles', 'sample_records']);
            $areas->add('invoices', ['second_looks']);
            $areas->add('files', ['files', 'shared_links', 'shared_link_accesses']);
            $areas->add('automation', ['webhooks', 'webhook_calls', 'chat_webhooks', 'identity_providers', 'oauth_apps', 'oauth_grants']);

            return $areas;
        });
        // The account of a person; modules tag what they hold (S-1765, S-1766).
        $this->app->tag([AccountRecords::class], PersonalRecords::TAG);
        $this->app->tag([ContactLinks::class], ContactRecords::TAG);
        // License of this installation (S-0974).
        $this->app->bind(LicenseKeys::class, fn (): LicenseKeys => new LicenseKeys(config()->array('license-keys.keys')));
        $this->app->bind(InstanceId::class, fn (): InstanceId => new InstanceId(storage_path('app/private/instance-id')));
        $this->app->scoped(InstanceLicense::class);
        $this->app->scoped(Trial::class);
        // What the system check says about the version that runs (S-1876).
        $this->app->tag([UpdateFindings::class], FindingSource::TAG);
        $this->app->tag([KeptCore::class], Kept::TAG);
        $this->app->when(BackupKeys::class)->needs('$env')->give(fn (): string => $this->app->environmentFilePath());
        $this->app->when(Place::class)->needs('$base')->give(fn (): string => str_replace('\\', '/', base_path()));
        // Brand of the current tenant (S-0911).
        $this->app->scoped(Brand::class);
        // A migrate by hand gets the checks of projektrack:install (BL-047).
        $this->app->extend(MigrateCommand::class, fn (MigrateCommand $command, Application $app): GuardedMigrate => new GuardedMigrate($app->make('migrator'), $app->make(Dispatcher::class)));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Not a permission of a role: one person, named by the operator (S-1743).
        Gate::define('reset-company-data', fn (User $user): bool => $this->app->make(DataResetRight::class)->allows($user));
        $this->configureDefaults();
        // Links are signed and checked with the current key only: they live for minutes, and an earlier key may be known to somebody (S-1881).
        URL::setKeyResolver(fn (): string => config()->string('app.key'));

        // REST API (S-0913): tokens in their own tenant-scoped table, 60 requests a minute per token.
        Sanctum::usePersonalAccessTokenModel(ApiToken::class);
        // A token of a deactivated user is refused at use, however it was made (BL-033).
        Sanctum::authenticateAccessTokensUsing(fn (ApiToken $token, bool $valid): bool => $valid && ! ($token->tokenable instanceof User && ! $token->tokenable->canSignIn()));
        RateLimiter::for('api', function (Request $request): array {
            $user = $request->user();
            $token = $user instanceof User ? $user->currentAccessToken() : null;

            $app = $token instanceof ApiToken && is_string($token->app_id) ? $token->appLimit() : null;

            return [
                ...($app === null ? [] : [Limit::perMinute($app)->by('app:'.$token->app_id)]),
                Limit::perMinute(60)->by($token instanceof ApiToken ? 'token:'.$token->id : 'ip:'.SharedLinks::limitKey($request->ip())),
                // More tokens do not mean more requests.
                Limit::perMinute(120)->by($user instanceof User ? 'user:'.$user->id : 'ip:'.SharedLinks::limitKey($request->ip())),
            ];
        });
        RateLimiter::for('api-ip', fn (Request $request): Limit => Limit::perMinute(120)->by('ip:'.SharedLinks::limitKey($request->ip())));

        // S-1822: only a company of one person approves its own time.
        Event::listen(SettingsSaving::class, function (SettingsSaving $saving): void {
            if ($saving->component === 'core') {
                app(OwnApproval::class)->check($saving->values, $saving->actor);
            }
        });

        // S-1890, S-1891: nobody could look at what the only person with the right wrote.
        Event::listen(SettingsSaving::class, fn (SettingsSaving $saving) => app(SecondLooks::class)->check($saving));

        // Webhooks (PRD-INT-02).
        Event::listen(Happened::class, fn (Happened $happened) => app(Webhooks::class)->happened($happened));

        // Shared links (S-0987): per address and per link (by the hash, never the token).
        RateLimiter::for('shared-links', function (Request $request): array {
            $token = $request->route('token');

            return [
                Limit::perMinute(60)->by('shared-ip:'.SharedLinks::limitKey($request->ip())),
                Limit::perMinute(120)->by('shared-link:'.SharedLinks::hash(is_string($token) ? $token : '')),
            ];
        });
        RateLimiter::for('shared-links-unlock', function (Request $request): array {
            $token = $request->route('token');

            return [
                Limit::perMinute(10)->by('shared-unlock-ip:'.SharedLinks::limitKey($request->ip())),
                // The lock allows 10 wrong passwords an hour; this caps attempts from many addresses.
                Limit::perHour(30)->by('shared-unlock-link:'.SharedLinks::hash(is_string($token) ? $token : '')),
            ];
        });

        // Strangers at the sign-up (S-1776), each page on its own.
        RateLimiter::for('sign-up', fn (Request $request): Limit => Limit::perHour(10)->by('sign-up:'.$request->route()?->getName().':'.SharedLinks::limitKey($request->ip())));

        // A search with a query of its own costs the database more than a list (WRK-6).
        RateLimiter::for('work-query', function (Request $request): Limit {
            $user = $request->user();

            return ! in_array($request->query('pql'), [null, ''], true) && $user instanceof User ? Limit::perMinute(120)->by('work-query:'.$user->tenant_id.'|'.$user->id) : Limit::none();
        });

        // Audit log export and chain check (SEC-33): per tenant and user, web and API alike.
        foreach (['audit-export' => 10, 'audit-verify' => 6] as $name => $perMinute) {
            RateLimiter::for($name, function (Request $request) use ($name, $perMinute): Limit {
                $user = $request->user();

                return Limit::perMinute($perMinute)->by($name.':'.($user instanceof User ? $user->tenant_id.'|'.$user->id : 'ip:'.SharedLinks::limitKey($request->ip())));
            });
        }

        // Sender name of the tenant's brand on every e-mail (S-0911).
        Event::listen(MessageSending::class, SetMailSender::class);
        Event::listen(CommandStarting::class, GuardedMigrate::starting(...));
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        // Password policy (S-0903, security baseline section 2): length over
        // composition rules, a bundled list of common passwords, and the
        // breached-password check only when an operator switches it on,
        // because it is a request to an outside service.
        Password::defaults(function (): Password {
            $rule = Password::min(12)->max(128)->rules([new NotCommonPassword]);

            return config('auth.password_breach_check') === true ? $rule->uncompromised() : $rule;
        });
    }
}
