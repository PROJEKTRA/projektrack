<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Tenancy;

use App\Models\SignUp;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\User;
use App\Notifications\SignUpLink;
use App\Notifications\WorkspaceOpened;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * A company opens its workspace by itself (S-1776). Off unless the operator
 * names the domain: the form is at that domain, the workspaces are below it.
 */
final class SignUps
{
    /** Mails to one address in a day, so nobody can fill the mailbox of somebody else. */
    private const int MAILS = 3;

    /** Where the first zone of the country by the alphabet is not that of most people; Kosovo has none of its own. */
    private const array ZONES = [
        'AU' => 'Australia/Sydney', 'BR' => 'America/Sao_Paulo', 'CA' => 'America/Toronto', 'CL' => 'America/Santiago', 'CY' => 'Asia/Nicosia', 'ES' => 'Europe/Madrid',
        'GL' => 'America/Nuuk', 'MN' => 'Asia/Ulaanbaatar', 'MX' => 'America/Mexico_City', 'PF' => 'Pacific/Tahiti', 'PG' => 'Pacific/Port_Moresby', 'PT' => 'Europe/Lisbon',
        'RU' => 'Europe/Moscow', 'US' => 'America/New_York', 'UZ' => 'Asia/Tashkent', 'XK' => 'Europe/Belgrade',
    ];

    public function __construct(private readonly Workspaces $workspaces, private readonly TenantContext $context, private readonly TenantUrls $urls) {}

    /** Whether $host is where a workspace can be opened. */
    public static function at(string $host): bool
    {
        $domain = config()->string('projektrack.sign_up.domain', '');

        return $domain !== '' && strtolower($host) === strtolower($domain);
    }

    /** @return array<string, string> addresses of the texts a person accepts, as far as the operator has them */
    public static function texts(): array
    {
        return array_filter(['terms' => config()->string('projektrack.sign_up.terms_url', ''), 'processing' => config()->string('projektrack.sign_up.processing_url', '')]);
    }

    /**
     * Sends the link. Says nothing back: neither whether the address is known here nor that it got enough mails.
     *
     * @param  array{company: string, name: string, email: string, country: string, locale: string}  $data
     */
    public function request(array $data): void
    {
        RateLimiter::attempt('sign-up:'.hash('sha256', $data['email']), self::MAILS, function () use ($data): void {
            $token = Str::random(64);
            $signUp = SignUp::query()->create([...$data, 'token' => hash('sha256', $token), 'accepted' => self::texts()]);
            Notification::route('mail', $data['email'])->notify(new SignUpLink(route('signup.confirm', [$signUp->id, $token, 'language' => $data['locale']]), $data['locale']));
        }, 86400);
    }

    /** The request of a link, while it is valid. */
    public function find(string $id, string $token): ?SignUp
    {
        $signUp = SignUp::query()->where('created_at', '>', now()->subHours(SignUp::HOURS))->find($id);

        return $signUp !== null && hash_equals($signUp->token, hash('sha256', $token)) ? $signUp : null;
    }

    /** Opens the workspace. The address where the administrator sets the password, null when the link is not valid. */
    public function confirm(string $id, string $token): ?string
    {
        return DB::transaction(function () use ($id, $token): ?string {
            // Two clicks at once open one workspace.
            SignUp::query()->lockForUpdate()->find($id);
            $signUp = $this->find($id, $token);
            if ($signUp === null) {
                return null;
            }
            $tenant = $this->workspaces->open([
                'slug' => $label = $this->label(),
                'name' => $signUp->company,
                'domain' => $label.'.'.strtolower(config()->string('projektrack.sign_up.domain')),
                'admin_email' => $signUp->email,
                'admin_name' => $signUp->name,
                'locale' => $signUp->locale,
                'country' => $signUp->country,
                'currency' => match ($signUp->country) {
                    'BA' => 'BAM', 'US' => 'USD', default => 'EUR'
                },
                'timezone' => $this->timezone($signUp->country),
            ], ['by' => 'sign_up', ...$signUp->accepted], config()->integer('projektrack.sign_up.people', 3));
            $signUp->delete();

            return $this->context->run($tenant, function () use ($tenant): string {
                $admin = User::query()->sole();
                $admin->notify(new WorkspaceOpened($this->urls->root($tenant).route('login', [], false)));

                return $this->urls->root($tenant).route('password.reset', ['token' => Password::broker()->createToken($admin), 'email' => $admin->email], false);
            });
        });
    }

    /** A name that tells nothing about the company. */
    private function label(): string
    {
        do {
            $label = chr(random_int(97, 122)).Str::lower(Str::random(11));
        } while (Tenant::query()->where('slug', $label)->exists() || TenantDomain::withoutGlobalScope(TenantScope::class)->where('host', 'like', $label.'.%')->exists());

        return $label;
    }

    private function timezone(string $country): string
    {
        return self::ZONES[$country] ?? DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, $country)[0] ?? 'UTC';
    }
}
