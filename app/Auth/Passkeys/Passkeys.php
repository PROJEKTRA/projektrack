<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Auth\Passkeys;

use App\Audit\AuditLog;
use App\Auth\LoginThrottle;
use App\Models\User;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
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

        return DB::transaction(function () use ($request, $user, $record, $id, $name): UserPasskey {
            // One after the other for a person, so the limit holds.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $taken = UserPasskey::query()->where('credential_hash', hash('sha256', $id))->exists();
            if ($taken || UserPasskey::query()->where('user_id', $user->id)->count() >= self::LIMIT) {
                throw ValidationException::withMessages(['credential' => __('core:passkeys.not_registered')]);
            }
            $passkey = UserPasskey::query()->create([
                'user_id' => $user->id, 'name' => $name, 'address' => $request->getHost(),
                'credential_id' => $id, 'credential_hash' => hash('sha256', $id), 'credential' => self::stored($record),
            ]);
            $this->audit->record('auth.passkey_registered', $user, ['name' => $name, 'address' => $passkey->address], $user);

            return $passkey;
        });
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
        $request->session()->reflash();

        return WebAuthn::toBrowserArray($options);
    }

    /**
     * Whose passkey answered. Every refusal says the same, as a wrong password does, and counts for the lock.
     *
     * @param  'sign_in'|'confirm'  $for
     */
    public function verify(Request $request, string $for, ?User $user = null): User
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
        if ($owner->deactivated_at !== null || ! $this->holds($request, $passkey, $answer, $options)) {
            $this->refuse($owner, $for);
        }

        return $owner;
    }

    private function holds(Request $request, UserPasskey $passkey, PublicKeyCredential $answer, PublicKeyCredentialRequestOptions $options): bool
    {
        return DB::transaction(function () use ($request, $passkey, $answer, $options): bool {
            $locked = UserPasskey::query()->whereKey($passkey->id)->lockForUpdate()->first();
            if ($locked === null || $locked->address !== $request->getHost() || ! $answer->response instanceof AuthenticatorAssertionResponse) {
                return false;
            }
            try {
                $before = WebAuthn::fromJson((string) json_encode($locked->credential), CredentialRecord::class);
                $record = WebAuthn::assertionValidator()->check($before, $answer->response, $options, $request->getHost(), $before->userHandle);
            } catch (Throwable) {
                return false;
            }
            $locked->update(['credential' => self::stored($record), 'last_used_at' => now()]);

            return true;
        });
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
            return is_array($given) ? WebAuthn::fromJson((string) json_encode($given), PublicKeyCredential::class) : null;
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
     * @template T of PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions
     *
     * @param  class-string<T>  $type
     * @return array{T, string}
     */
    private function question(Request $request, string $for, ?User $user, string $type): array
    {
        $kept = $request->session()->pull(self::QUESTION);
        if (! is_array($kept) || $kept['for'] !== $for || $kept['user'] !== $user?->id || ! is_int($kept['at'])
            || now()->getTimestamp() - $kept['at'] > self::MINUTES * 60 || ! is_string($kept['options']) || ! is_string($kept['name'])
            || ! Cache::add('passkey.answered:'.hash('sha256', $kept['options']), true, self::MINUTES * 60)) {
            throw ValidationException::withMessages(['credential' => __('core:passkeys.expired')]);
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
