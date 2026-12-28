<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Auth\Passkeys;

use App\Audit\AuditLog;
use App\Auth\AllowedNetworks;
use App\Auth\LoginThrottle;
use App\Models\User;
use App\Notifications\PasskeyChanged;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Support\WebAuthn;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Throwable;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\CredentialRecord;
use Webauthn\Exception\CounterException;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * Passkeys (S-1802): registering one, and signing in or confirming with it. The device checks the
 * person (finger, face, PIN), so a passkey stands for the password and the code. Each question is
 * asked for one purpose, answered once and within MINUTES; an answer counts only at the address of
 * the company it was given at.
 */
final class Passkeys
{
    public const int MINUTES = 5;

    /** Passkeys of one person. */
    public const int LIMIT = 10;

    /** The longest answer that is read: anybody may send one before the sign-in. */
    private const int BYTES = 64 * 1024;

    private const string QUESTION = 'passkey.question';

    public function __construct(private readonly LoginThrottle $throttle, private readonly AuditLog $audit) {}

    /** @return array<array-key, mixed> what the browser needs to make a passkey */
    public function askToRegister(Request $request, User $user, string $name): array
    {
        if (UserPasskey::query()->where('user_id', $user->id)->count() >= self::LIMIT) {
            throw ValidationException::withMessages(['name' => __('core:passkeys.too_many', ['count' => self::LIMIT])]);
        }
        $this->at($request);
        $options = app(GenerateRegistrationOptions::class)($user);
        $this->keep($request->session(), 'register', $user, $options, $name);

        return WebAuthn::toBrowserArray($options);
    }

    public function register(Request $request, User $user): UserPasskey
    {
        [$options, $name] = $this->question($request, 'register', $user, PublicKeyCredentialCreationOptions::class);
        $response = $this->answer($request)?->response;
        try {
            $record = $response instanceof AuthenticatorAttestationResponse
                ? WebAuthn::attestationValidator()->check($response, $options, $request->getHost())
                : null;
        } catch (Throwable) {
            $record = null;
        }
        if ($record === null) {
            throw ValidationException::withMessages(['credential' => __('core:passkeys.not_registered')]);
        }
        $id = Base64UrlSafe::encodeUnpadded($record->publicKeyCredentialId);

        $made = DB::transaction(function () use ($request, $user, $record, $id, $name): UserPasskey {
            // One after the other for a person, so the limit holds; a reset at the same moment wins (SEC-64).
            $current = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $gone = $current->session_version !== $user->session_version || $current->deactivated_at !== null;
            $taken = UserPasskey::query()->where('credential_hash', hash('sha256', $id))->exists();
            if ($gone || $taken || UserPasskey::query()->where('user_id', $user->id)->count() >= self::LIMIT) {
                throw ValidationException::withMessages(['credential' => __('core:passkeys.not_registered')]);
            }
            $passkey = UserPasskey::query()->create([
                'user_id' => $user->id, 'name' => $name, 'address' => $request->getHost(),
                'credential_id' => $id, 'credential_hash' => hash('sha256', $id), 'credential' => self::stored($record),
            ]);
            $this->audit->record('auth.passkey_registered', $user, ['name' => $name, 'address' => $passkey->address], $user);

            return $passkey;
        });
        $this->tell($user, $made, 'added');

        return $made;
    }

    /**
     * The person hears of every passkey that comes or goes; a mail server that fails changes nothing.
     *
     * @param  'added'|'removed'|'copied'  $what
     */
    public function tell(User $user, UserPasskey $passkey, string $what): void
    {
        try {
            $user->notify(new PasskeyChanged($what, $passkey->name, $passkey->address));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** A new password or app changes nothing for the passkeys, so the message says that they are there. */
    public static function remind(string $message, User $user): string
    {
        $count = self::count($user);

        return $count === 0 ? $message : $message.' '.__('core:passkeys.stay', ['count' => $count]);
    }

    /** How many open the account. */
    public static function count(User $user): int
    {
        return UserPasskey::query()->where('user_id', $user->id)->count();
    }

    /**
     * Whether it does for password and code together. A store may have copied it to another device: then it
     * stands for the password only, and who has set up the app gives the code as well (PK-1).
     */
    public static function isBoth(UserPasskey $passkey, User $user): bool
    {
        return ! $passkey->copied() || ! $user->hasEnabledTwoFactorAuthentication();
    }

    /** Whether the person can confirm who they are with a passkey at this address. */
    public static function canConfirm(User $user, string $address): bool
    {
        return UserPasskey::query()->where('user_id', $user->id)->where('address', $address)->get()->contains(fn (UserPasskey $p): bool => self::isBoth($p, $user));
    }

    /**
     * @param  'sign_in'|'confirm'  $for
     * @return array<array-key, mixed>
     */
    public function ask(Request $request, string $for, ?User $user = null): array
    {
        $this->at($request);
        // Signing in names nobody: which passkeys there are is not told to a stranger.
        $options = app(GenerateVerificationOptions::class)($user);
        $this->keep($request->session(), $for, $user, $options);
        // Asked beside what the person does: a notice or refusal stays for the next page.
        $session = $request->session();
        if ($session instanceof Store) {
            $session->reflash();
        }

        return WebAuthn::toBrowserArray($options);
    }

    /**
     * Whose passkey answered, as read before the check, and which one it was. A refusal says the same as a wrong password does and counts for the
     * lock of the account, once it is known which one.
     *
     * @param  'sign_in'|'confirm'  $for
     * @return array{User, UserPasskey}
     */
    public function verify(Request $request, string $for, ?User $user = null): array
    {
        [$options] = $this->question($request, $for, $user, PublicKeyCredentialRequestOptions::class);
        $answer = $this->answer($request);
        $passkey = $answer === null ? null : UserPasskey::query()->where('credential_hash', hash('sha256', Base64UrlSafe::encodeUnpadded($answer->rawId)))->first();
        $owner = $passkey === null ? null : User::query()->find($passkey->user_id);
        if ($owner === null || ($user !== null && $owner->id !== $user->id)) {
            $this->refuse($user, $for);
        }
        $seconds = $this->throttle->availableIn($owner->email);
        if ($seconds > 0) {
            throw ValidationException::withMessages(['credential' => __('core:auth.locked', ['minutes' => (int) ceil($seconds / 60)])]);
        }
        if ($owner->deactivated_at !== null || ! $this->holds($request, $passkey, $answer, $options, $for)) {
            $this->refuse($owner, $for);
        }
        if (! app(AllowedNetworks::class)->admits($owner, $request)) {
            $request->attributes->set(AllowedNetworks::REFUSED, $owner->id);
            $this->refuse($owner, $for);
        }

        return [$owner, $passkey];
    }

    /** @param  'sign_in'|'confirm'  $for */
    private function holds(Request $request, UserPasskey $passkey, PublicKeyCredential $answer, PublicKeyCredentialRequestOptions $options, string $for): bool
    {
        $copied = false;
        $holds = DB::transaction(function () use ($request, $passkey, $answer, $options, $for, &$copied): bool {
            $locked = UserPasskey::query()->whereKey($passkey->id)->lockForUpdate()->first();
            if ($locked === null || $locked->address !== $request->getHost() || ! $answer->response instanceof AuthenticatorAssertionResponse) {
                return false;
            }
            try {
                $before = WebAuthn::fromJson((string) json_encode($locked->credential), CredentialRecord::class);
                $record = WebAuthn::assertionValidator()->check($before, $answer->response, $options, $request->getHost(), $for === 'sign_in' ? null : $before->userHandle);
            } catch (CounterException) {
                // The passkey was used elsewhere in between: perhaps there is a copy.
                $this->audit->record('auth.passkey_refused', ['users', $locked->user_id], ['name' => $locked->name, 'reason' => 'counter'], null);
                $copied = true;

                return false;
            } catch (Throwable) {
                return false;
            }
            $locked->update(['credential' => self::stored($record), 'last_used_at' => now()]);

            return true;
        });
        if ($copied) {
            // The device of the person may be the one that is refused from now on.
            $this->tell(User::query()->findOrFail($passkey->user_id), $passkey, 'copied');
        }

        return $holds;
    }

    /** @param  'sign_in'|'confirm'  $for */
    private function refuse(?User $user, string $for): never
    {
        if ($for === 'sign_in') {
            // The log and the lock of the account listen to it.
            event(new Failed('web', $user, $user === null ? [] : ['email' => $user->email]));
        } elseif ($user !== null && $this->throttle->failed($user->email) > 0) {
            event(new Lockout(request()));
        }
        throw ValidationException::withMessages(['credential' => __('core:passkeys.failed')]);
    }

    private function answer(Request $request): ?PublicKeyCredential
    {
        $given = $request->input('credential');
        try {
            return is_array($given) && strlen((string) json_encode($given)) <= self::BYTES ? WebAuthn::fromJson((string) json_encode($given), PublicKeyCredential::class) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function keep(Session $session, string $for, ?User $user, PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $options, string $name = ''): void
    {
        $session->put(self::QUESTION, ['for' => $for, 'user' => $user?->id, 'at' => now()->getTimestamp(), 'name' => $name, 'options' => WebAuthn::toJson($options)]);
    }

    /**
     * The question the answer belongs to; it is gone after that, also for a request at the same moment.
     *
     * @param  'sign_in'|'confirm'|'register'  $for
     *
     * @template T of PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions
     *
     * @param  class-string<T>  $type
     * @return array{T, string}
     */
    private function question(Request $request, string $for, ?User $user, string $type): array
    {
        $kept = $request->session()->pull(self::QUESTION);
        if (! is_array($kept) || $kept['for'] !== $for || $kept['user'] !== $user?->id || ! is_int($kept['at'])
            || now()->getTimestamp() - $kept['at'] > self::MINUTES * 60 || ! is_string($kept['options']) || ! is_string($kept['name'])) {
            throw ValidationException::withMessages(['credential' => __('core:passkeys.expired')]);
        }
        // Answered before, with a copy of the session: written down like a wrong password.
        if (! Cache::add('passkey.answered:'.hash('sha256', $kept['options']), true, self::MINUTES * 60)) {
            $for === 'register'
                ? throw ValidationException::withMessages(['credential' => __('core:passkeys.expired')])
                : $this->refuse($user, $for);
        }
        $this->at($request);

        return [WebAuthn::fromJson($kept['options'], $type), $kept['name']];
    }

    /** A passkey belongs to the address the company is used at; it is always encrypted, except on the own computer. */
    private function at(Request $request): void
    {
        $host = $request->getHost();
        $own = $host === 'localhost' || str_ends_with($host, '.localhost');
        config(['passkeys.relying_party_id' => $host, 'passkeys.allowed_origins' => [$own ? $request->getSchemeAndHttpHost() : 'https://'.$request->getHttpHost()]]);
    }

    /** @return array<string, mixed> */
    private static function stored(CredentialRecord $record): array
    {
        /** @var array<string, mixed> $data */
        $data = json_decode(WebAuthn::toJson($record), true, flags: JSON_THROW_ON_ERROR);

        return $data;
    }
}
