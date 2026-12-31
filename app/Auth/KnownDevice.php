<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Auth;

use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * A device an account signed in from before (BL-008). Its cookie holds the
 * user, the user's session version and a random id, encrypted by itself, so it
 * also counts for nothing on routes that do not decrypt cookies. It gives no
 * access: only an attempt counter of its own in LoginThrottle. Whatever ends
 * every session (new password, reset, deactivation) ends it too.
 */
final class KnownDevice
{
    public const int DAYS = 90;

    /** Remember this device for the user; it keeps its id when it has one. */
    public function remember(User $user, ?string $device = null): void
    {
        $value = Crypt::encryptString((string) json_encode([
            'user' => $user->id, 'version' => $user->session_version, 'device' => $device ?? $this->idFor($user->email) ?? Str::random(40),
        ]));

        Cookie::queue(Cookie::make(self::cookie(), $value, self::DAYS * 24 * 60, '/', null, config()->boolean('session.secure'), true, false, 'lax'));
    }

    /** The id of the device of this request, when it signed in to this address before. */
    public function idFor(string $email): ?string
    {
        $request = app()->bound('request') ? app('request') : null;
        $value = $request instanceof Request ? $request->cookie(self::cookie()) : null;
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            // Only the current key: who knows an earlier one could make such a cookie (S-1881).
            $data = json_decode(new Encrypter(Crypt::getKey(), config()->string('app.cipher'))->decryptString($value), true);
        } catch (DecryptException) {
            return null;
        }
        if (! is_array($data) || ! is_string($data['user'] ?? null) || ! is_string($data['device'] ?? null)) {
            return null;
        }

        // Only in the user's own tenant.
        $user = User::query()->find($data['user']);

        return $user !== null && $user->deactivated_at === null && $user->session_version === ($data['version'] ?? null)
            && Str::lower($user->email) === Str::lower(trim($email))
            ? $data['device']
            : null;
    }

    private static function cookie(): string
    {
        return config()->boolean('session.secure') ? '__Host-device' : 'device';
    }
}
