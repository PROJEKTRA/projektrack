<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Models;

use App\Auth\PasswordTokens;
use App\Auth\TwoFactor\RecoveryCodeUsed;
use App\Authorization\UserType;
use App\Branding\Brand;
use App\I18n\Strings;
use App\Notifications\ResetPasswordLink;
use App\Support\Words;
use App\Tenancy\BelongsToTenant;
use App\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * A person's account in one tenant (ADR-0006, decision 5).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property UserType $user_type
 * @property string|null $locale
 * @property string|null $timezone
 * @property string|null $format_locale
 * @property bool $compact lists and forms closer together (S-1816)
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property int $session_version
 * @property Carbon|null $deactivated_at
 * @property bool $must_change_password
 * @property bool $asks_profile
 * @property Carbon|null $tour_seen_at
 * @property Carbon|null $anonymized_at
 * @property list<string> $skills
 * @property list<string> $languages
 * @property string|null $department_id gives no right (S-1855)
 * @property Carbon|null $first_day in the company (S-2034), only for who manages people
 * @property Carbon|null $last_day
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password', 'locale', 'format_locale', 'timezone'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'first_day', 'last_day'])]
class User extends Authenticatable implements HasLocalePreference, MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use BelongsToTenant, HasApiTokens, HasFactory, HasUlids, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * Internal users start as Light; the type follows their permissions.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['user_type' => 'light', 'session_version' => 1, 'compact' => false];

    /**
     * A new password, a new address or a deactivation ends every open
     * invitation and reset link of the account (SEC-40, SEC-41).
     */
    protected static function booted(): void
    {
        static::updated(function (User $user): void {
            if ($user->wasChanged(['password', 'email']) || ($user->wasChanged('deactivated_at') && $user->deactivated_at !== null)) {
                $former = $user->getOriginal('email');
                app(PasswordTokens::class)->forget($user, ...(is_string($former) ? [$former] : []));
            }
        });
    }

    /** The product tour was finished or skipped: it no longer starts by itself (S-1714). */
    public function rememberTour(): CarbonInterface
    {
        $seen = $this->tour_seen_at;
        if ($seen === null) {
            $this->forceFill(['tour_seen_at' => $seen = now()])->save();
        }

        return $seen;
    }

    /**
     * Global roles. Assign and revoke through RoleManager only, which keeps the
     * user type and the permission cache in step.
     *
     * @return BelongsToMany<Role, $this>
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_roles');
    }

    /**
     * Language for mails and notifications to this user (S-0916): their own
     * language, else the tenant language, else bs.
     */
    public function preferredLocale(): string
    {
        $tenants = app(TenantContext::class);
        $tenantLocale = $tenants->has() ? $tenants->current()->default_locale : null;

        return app(Strings::class)->chain($this->locale ?? $tenantLocale)[0];
    }

    /** Neither somebody who left nor an account that belongs to nobody (ADR-0003, S-2006). */
    public function canSignIn(): bool
    {
        return $this->deactivated_at === null && $this->user_type !== UserType::Service;
    }

    /** An account that belongs to nobody has no address to write to. */
    public function routeNotificationForMail(): ?string
    {
        return $this->user_type === UserType::Service ? null : $this->email;
    }

    /**
     * Reset links go out from the queue (S-0903), so the request takes as long
     * for a known address as for an unknown one. A deactivated user (BL-033)
     * gets none, and the token is dropped: the answer stays the same.
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        if (! $this->canSignIn()) {
            $broker = config('fortify.passwords');
            Password::broker(is_string($broker) ? $broker : null)->deleteToken($this);

            return;
        }
        $this->notify(new ResetPasswordLink($token));
    }

    /**
     * The authenticator app shows the tenant's brand, not the framework's
     * APP_NAME, as the issuer of the code (QA-30).
     */
    public function twoFactorQrCodeUrl(): string
    {
        $secret = Fortify::currentEncrypter()->decrypt((string) $this->two_factor_secret);

        return app(TwoFactorAuthenticationProvider::class)->qrCodeUrl(
            app(Brand::class)->name(),
            $this->email,
            is_string($secret) ? $secret : '',
        );
    }

    /**
     * Hashes of the unused recovery codes (S-0904). Plain codes are never stored.
     *
     * @return list<string>
     */
    public function recoveryCodes(): array
    {
        $decoded = is_string($this->two_factor_recovery_codes) ? json_decode($this->two_factor_recovery_codes, true) : null;

        return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
    }

    /**
     * Called by Fortify after a successful recovery-code sign-in with the
     * matching hash: the code is used up, not replaced. The row is locked and
     * read again, so two requests at the same time cannot use one code (SEC-60).
     *
     * @param  string  $code
     *
     * @throws ValidationException when another request was faster
     */
    public function replaceRecoveryCode($code): void
    {
        $remaining = DB::transaction(function () use ($code): array {
            $codes = self::query()->whereKey($this->getKey())->lockForUpdate()->firstOrFail()->recoveryCodes();
            if (! in_array($code, $codes, true)) {
                throw ValidationException::withMessages(['recovery_code' => __('core:two_factor.recovery_code_invalid')]);
            }
            $remaining = array_values(array_diff($codes, [$code]));
            $this->forceFill(['two_factor_recovery_codes' => json_encode($remaining, JSON_THROW_ON_ERROR)])->save();

            return $remaining;
        });

        event(new RecoveryCodeUsed($this->tenant_id, $this->id, count($remaining)));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'user_type' => UserType::class,
            'two_factor_confirmed_at' => 'datetime',
            'session_version' => 'integer',
            'deactivated_at' => 'datetime',
            'must_change_password' => 'boolean',
            'asks_profile' => 'boolean',
            'tour_seen_at' => 'datetime',
            'anonymized_at' => 'datetime',
            'compact' => 'boolean',
            'skills' => Words::class,
            'languages' => Words::class,
            'first_day' => 'date',
            'last_day' => 'date',
        ];
    }
}
