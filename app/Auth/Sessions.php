<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Auth;

use App\Api\ApiTokens;
use App\Audit\AuditLog;
use App\Auth\Passkeys\UserPasskey;
use App\Models\User;
use App\Notifications\PasskeyChanged;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Session lifetime rules (S-0903, security baseline section 1, V7):
 * - a session belongs to one `session_version` of its user; moving the
 *   version on ends every older session, whatever the session driver;
 * - a session ends at the latest after `session.absolute_lifetime` minutes
 *   since sign-in, however active it is (idle timeout: `session.lifetime`).
 */
final class Sessions
{
    public const string VERSION = 'auth.session_version';

    public const string STARTED = 'auth.started_at';

    /** Bind a session to the user's current version at sign-in. */
    public function start(Session $session, User $user): void
    {
        $session->put(self::VERSION, $user->session_version);
        $session->put(self::STARTED, now()->getTimestamp());
    }

    /** Whether the session may go on; a session without the keys is adopted. */
    public function isValid(Session $session, User $user): bool
    {
        // A deactivated user (BL-033) keeps no session, also one started just before.
        if ($user->deactivated_at !== null) {
            return false;
        }

        $version = $session->get(self::VERSION);
        $started = $session->get(self::STARTED);

        if (! is_int($version) || ! is_int($started)) {
            $this->start($session, $user);

            return true;
        }

        $absolute = config()->integer('session.absolute_lifetime', 720) * 60;

        return $version === $user->session_version && now()->getTimestamp() - $started <= $absolute;
    }

    /**
     * End every session of the user except the given one, which moves to the
     * new version and gets a new ID. Returns the number of other sessions
     * deleted from the session table (database driver only, else null).
     */
    public function endOthers(User $user, Session $current): ?int
    {
        $devices = app(KnownDevice::class);
        $device = $devices->idFor($user->email);
        $this->moveOn($user);
        // Other devices are no longer known (BL-008); this one stays.
        if ($device !== null) {
            $devices->remember($user, $device);
        }
        app(ApiTokens::class)->revokeAll($user, 'sessions_ended');
        $this->keepRememberMe($user);
        $current->put(self::VERSION, $user->session_version);
        $current->migrate(true);

        if (config('session.driver') !== 'database') {
            return null;
        }

        return $this->table()
            ->where('user_id', $user->getKey())
            ->where('id', '!=', $current->getId())
            ->delete();
    }

    /**
     * End every session of the user, also "remember me" on other devices. Whoever got into the account
     * may have left a passkey, and a lost phone holds one: they go as well (S-1802).
     *
     * @param  bool  $told  another mail already says that the passkeys are gone
     */
    public function endAll(User $user, bool $told = false): void
    {
        $this->moveOn($user);
        $this->endPasskeys($user, $told);
        app(ApiTokens::class)->revokeAll($user, 'sessions_ended');
    }

    /**
     * All passkeys of the person go; after the version of the sessions moved on, so one that is being made at
     * this moment does not stay. Written down once, and the person hears of it while they still use the account.
     */
    public function endPasskeys(User $user, bool $told = false): void
    {
        $count = UserPasskey::query()->where('user_id', $user->id)->delete();
        if (! is_int($count) || $count === 0) {
            return;
        }
        app(AuditLog::class)->record('auth.passkeys_ended', $user, ['count' => $count]);
        if ($told || $user->deactivated_at !== null) {
            return;
        }
        // Not while the change is still open: a slow mail server would hold it, and it may still be taken back.
        DB::afterCommit(function () use ($user, $count): void {
            try {
                $user->notify(new PasskeyChanged('all_removed', count: $count));
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /** Other sessions in the session table (database driver only, else null). */
    public function countOthers(User $user, Session $current): ?int
    {
        if (config('session.driver') !== 'database') {
            return null;
        }

        return $this->table()
            ->where('user_id', $user->getKey())
            ->where('id', '!=', $current->getId())
            ->count();
    }

    /**
     * The name of a session the browser may see (BL-006): a keyed hash, so
     * the page never holds a session id that could be used as a cookie.
     */
    public function key(string $sessionId): string
    {
        // A subkey for this purpose only, from the decoded application key (SEC-35).
        $appKey = config()->string('app.key');
        $raw = str_starts_with($appKey, 'base64:') ? base64_decode(substr($appKey, 7), true) : $appKey;
        $subkey = hash_hmac('sha256', 'projektrack.session-list.v1', $raw === false ? $appKey : $raw, true);

        return hash_hmac('sha256', 'session|'.$sessionId, $subkey);
    }

    /**
     * The user's sessions, this device first, then by last activity (BL-006).
     * Null when the session driver keeps no table of them.
     *
     * @return list<array{key: string, browser: string|null, os: string|null, ip: string|null, last_active_at: string, current: bool}>|null
     */
    public function list(User $user, Session $current, ?string $agent, ?string $ip): ?array
    {
        if (config('session.driver') !== 'database') {
            return null;
        }

        $rows = $this->table()->where('user_id', $user->getKey())->orderByDesc('last_activity')->limit(50)
            ->get(['id', 'ip_address', 'user_agent', 'last_activity']);
        $sessions = [];
        $seen = false;
        foreach ($rows as $row) {
            /** @var object{id: string, ip_address: string|null, user_agent: string|null, last_activity: int|string} $row */
            $isCurrent = hash_equals($current->getId(), (string) $row->id);
            $seen = $seen || $isCurrent;
            $entry = $this->describe((string) $row->id, $row->user_agent, $row->ip_address, (int) $row->last_activity, $isCurrent);
            if ($isCurrent) {
                array_unshift($sessions, $entry);
            } else {
                $sessions[] = $entry;
            }
        }
        // The first request of a session is written to the table only after it.
        if (! $seen) {
            array_unshift($sessions, $this->describe($current->getId(), $agent, $ip, now()->getTimestamp(), true));
        }

        return $sessions;
    }

    /**
     * End one other session of the user (BL-006). The remember-me token moves
     * on, so the ended device cannot sign in again by it; this device keeps
     * its own. False when the key names no other session of the user.
     */
    public function endOne(User $user, Session $current, string $key): bool
    {
        if (config('session.driver') !== 'database') {
            return false;
        }

        $id = null;
        foreach ($this->table()->where('user_id', $user->getKey())->pluck('id') as $candidate) {
            if (is_string($candidate) && hash_equals($this->key($candidate), $key) && ! hash_equals($current->getId(), $candidate)) {
                $id = $candidate;
            }
        }
        if ($id === null) {
            return false;
        }

        $this->table()->where('user_id', $user->getKey())->where('id', $id)->delete();
        User::query()->whereKey($user->getKey())->update(['remember_token' => Str::random(60)]);
        $user->refresh();
        $this->keepRememberMe($user);

        return true;
    }

    /** @return array{key: string, browser: string|null, os: string|null, ip: string|null, last_active_at: string, current: bool} */
    private function describe(string $id, ?string $agent, ?string $ip, int $lastActivity, bool $current): array
    {
        return [
            'key' => $this->key($id),
            ...UserAgent::describe($agent),
            'ip' => UserAgent::shortIp($ip),
            'last_active_at' => CarbonImmutable::createFromTimestampUTC($lastActivity)->toIso8601ZuluString(),
            'current' => $current,
        ];
    }

    private function table(): Builder
    {
        $connection = config('session.connection');

        return DB::connection(is_string($connection) ? $connection : null)
            ->table(config()->string('session.table', 'sessions'));
    }

    /**
     * Move the version on inside a locked row, so two revocations at the same
     * time cannot both keep their session: the later one wins.
     */
    private function moveOn(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $current = User::query()->whereKey($user->getKey())->lockForUpdate()->value('session_version');
            $next = (is_numeric($current) ? (int) $current : 0) + 1;

            User::query()->whereKey($user->getKey())->update([
                'session_version' => $next,
                'remember_token' => Str::random(60),
            ]);
        });

        $user->refresh();
    }

    /** The current device keeps "remember me" when the user had it on. */
    private function keepRememberMe(User $user): void
    {
        $guard = Auth::guard('web');

        if (request()->cookies->has($guard->getRecallerName()) && $guard->id() === $user->getKey()) {
            $guard->login($user, true);
        }
    }
}
