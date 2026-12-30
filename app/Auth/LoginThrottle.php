<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Auth;

use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Str;

/**
 * Progressive lockout per account (S-0903, security baseline section 2):
 * 5 failed attempts within 15 minutes lock the account name for 15 minutes,
 * every further lock doubles up to 24 hours.
 *
 * Keyed by tenant and submitted e-mail address, not by the user, so an unknown
 * address is locked exactly like a known one and the lock reveals nothing; a
 * lock in one tenant never locks the same address in another. The address
 * itself never reaches the cache (hashed key).
 *
 * A device that signed in to the account before has a counter of its own, so
 * strangers cannot lock the owner out (BL-008). Once it is used up, the device
 * counts like any other until its own wait is over.
 */
final class LoginThrottle
{
    public const int ATTEMPTS = 5;

    public const int WINDOW = 15 * 60;

    public const int FIRST_LOCK = 15 * 60;

    public const int MAX_LOCK = 24 * 60 * 60;

    private const string OUTSIDE = '.outside';

    public function __construct(
        private readonly Repository $cache,
        private readonly TenantContext $tenant,
        private readonly KnownDevice $devices,
    ) {}

    /** Seconds until the next attempt from here is allowed; 0 when not locked. */
    public function availableIn(string $email): int
    {
        return $this->wait($this->counter($email));
    }

    /** The lock of the account for devices it does not know, as administrators see it. */
    public function accountLock(string $email): int
    {
        return $this->accountLocks([$email])[$email];
    }

    /**
     * The same for a whole list, read at once.
     *
     * @param  list<string>  $emails
     * @return array<string, int>
     */
    public function accountLocks(array $emails): array
    {
        $keys = array_combine($emails, array_map($this->key(...), $emails));
        $states = $this->cache->many([...array_values($keys), ...array_map(fn (string $key): string => $key.self::OUTSIDE, array_values($keys))]);
        $wait = fn (string $key): int => is_array($states[$key] ?? null) && is_int($states[$key]['until'] ?? null) ? max(0, $states[$key]['until'] - now()->getTimestamp()) : 0;

        return array_map(fn (string $key): int => max($wait($key), $wait($key.self::OUTSIDE)), $keys);
    }

    /**
     * Count a failed attempt (wrong password, unknown address, wrong second
     * factor or confirmation). Returns the lock in seconds when this attempt
     * locked the counter it used (of the account or of a known device), else 0.
     */
    public function failed(string $email): int
    {
        $store = $this->cache->getStore();

        // Attempts at the same moment are all counted.
        if (! $store instanceof LockProvider) {
            return $this->count($email);
        }

        $lock = $store->lock($this->key($email).'.lock', 10);
        try {
            $lock->block(5);
        } catch (LockTimeoutException) {
            return $this->count($email);
        }
        try {
            return $this->count($email);
        } finally {
            $lock->release();
        }
    }

    private function count(string $email): int
    {
        $key = $this->counter($email);
        $now = now()->getTimestamp();
        $state = $this->state($key);

        if ($now - $state['first'] > self::WINDOW) {
            $state['failures'] = 0;
            $state['first'] = $now;
        }

        $state['failures']++;
        $lock = 0;

        if ($state['failures'] >= self::ATTEMPTS) {
            $lock = min(self::FIRST_LOCK * 2 ** $state['locks'], self::MAX_LOCK);
            $state['locks']++;
            $state['until'] = $now + $lock;
            $state['failures'] = 0;
            $state['first'] = $now;
        }

        // Locks are remembered for a day after the last one, so they keep doubling.
        $this->cache->put($key, $state, max($state['until'] - $now, 0) + self::MAX_LOCK);

        // Also for the counter of a known device, so the caller audits it; the
        // device then goes on with the counter of the account.
        return $lock;
    }

    /**
     * An administrator lifts the running lock (BL-005, SEC-31): the lock and
     * the failures end, the count of earlier locks stays and decays as usual,
     * so the next lock still doubles.
     */
    public function lift(string $email): void
    {
        foreach ([$this->key($email), $this->key($email).self::OUTSIDE] as $key) {
            $state = $this->state($key);
            if ($state['locks'] === 0) {
                $this->cache->forget($key);

                continue;
            }
            $state['until'] = 0;
            $state['failures'] = 0;
            $state['first'] = now()->getTimestamp();
            $this->cache->put($key, $state, self::MAX_LOCK);
        }
    }

    /**
     * A successful sign-in clears the failures and earlier locks of the counter
     * it used; a lock that strangers caused stays. The device is known from now on.
     */
    public function signedIn(User $user): void
    {
        $this->cache->forget($this->counter($user->email));
        $this->devices->remember($user);
    }

    /** Ends every failure and lock of the account: a reset password or the operator. */
    public function clear(string $email): void
    {
        $this->cache->forget($this->key($email));
        $this->cache->forget($this->key($email).self::OUTSIDE);
    }

    /** The counter this request uses: the one of its known device, unless that is used up. */
    private function counter(string $email): string
    {
        // From outside the allowed networks only customers get in. A counter of its own keeps strangers from locking
        // the office out, and counts every address alike, so it does not tell a right password (S-1883).
        $account = $this->key($email).(app(AllowedNetworks::class)->outside(request()) ? self::OUTSIDE : '');
        $device = $this->devices->idFor($email);
        if ($device === null) {
            return $account;
        }
        $own = $this->key($email).'.device.'.hash('sha256', $device);

        return $this->wait($own) > 0 ? $account : $own;
    }

    private function wait(string $key): int
    {
        return max(0, $this->state($key)['until'] - now()->getTimestamp());
    }

    /**
     * @return array{failures: int, first: int, locks: int, until: int}
     */
    private function state(string $key): array
    {
        $state = $this->cache->get($key);

        if (! is_array($state)) {
            return ['failures' => 0, 'first' => now()->getTimestamp(), 'locks' => 0, 'until' => 0];
        }

        return [
            'failures' => is_int($state['failures'] ?? null) ? $state['failures'] : 0,
            'first' => is_int($state['first'] ?? null) ? $state['first'] : now()->getTimestamp(),
            'locks' => is_int($state['locks'] ?? null) ? $state['locks'] : 0,
            'until' => is_int($state['until'] ?? null) ? $state['until'] : 0,
        ];
    }

    private function key(string $email): string
    {
        $tenant = $this->tenant->has() ? (string) $this->tenant->id() : '-';

        return 'auth.login-throttle.'.hash('sha256', $tenant.'|'.Str::lower(trim($email)));
    }
}
