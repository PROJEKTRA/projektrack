<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Auth;

use App\Audit\AuditLog;
use App\Auth\Passkeys\Passkeys;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * What a re-confirmation of who one is opens (S-1712). The protected areas stay open for a grace
 * period that starts again with each protected action, but never longer than MAX_SECONDS after the
 * confirmation itself. A sensitive action needs a ticket besides: it is made only by a confirmation
 * given in answer to that action's question, is used up by the action, and lasts FRESH_SECONDS.
 *
 * Two ways to fewer questions (S-2150): signing in with a second factor opens the areas as a
 * confirmation does, and a few actions go on without another ticket for FRESH_SECONDS after the first.
 */
final class Confirmation
{
    /** When the person last confirmed; written by Fortify, never moved by activity. */
    public const string CONFIRMED = 'auth.password_confirmed_at';

    /** The bound of the sliding period: the absolute age of a confirmation. */
    public const int MAX_SECONDS = 3600;

    /** How long the ticket of a sensitive action waits for the action. */
    public const int FRESH_SECONDS = 300;

    public const int DEFAULT_MINUTES = 15;

    /** Route middleware that marks a sensitive action: "sensitive:<group>[,<mode>]". */
    public const string MARKER = 'sensitive:';

    /** When the person signed in with a second factor. A key of its own: the routes of the second factor itself do not take it. */
    private const string SIGNED_IN = 'auth.signed_in_with_factor_at';

    private const string REPEATS = 'auth.confirm_repeats';

    private const string ACTIVE = 'auth.confirm_active';

    private const string ASKED = 'auth.confirm_asked';

    private const string TICKET = 'auth.confirm_ticket';

    public function __construct(private readonly Settings $settings) {}

    /** The period of the company, 5 to 60 minutes. */
    public function minutes(): int
    {
        $minutes = $this->settings->get('core.confirmation_minutes');

        return max(5, min(60, is_numeric($minutes) ? (int) $minutes : self::DEFAULT_MINUTES));
    }

    public function graceSeconds(): int
    {
        $operator = config('auth.password_timeout');

        // An operator who shortened the window below the standard keeps it.
        return is_numeric($operator) && (int) $operator < self::DEFAULT_MINUTES * 60
            ? min($this->minutes() * 60, (int) $operator)
            : $this->minutes() * 60;
    }

    public function isOpen(Session $session, bool $signInCounts = true): bool
    {
        $confirmed = $signInCounts ? self::openedAt($session) : self::confirmedAt($session);
        $now = now()->getTimestamp();

        if ($confirmed === 0 || $now - $confirmed > self::MAX_SECONDS) {
            return false;
        }

        // Activity counts only for the confirmation it followed.
        $active = $session->get(self::ACTIVE);
        $last = is_array($active) && ($active['of'] ?? null) === $confirmed && is_int($active['at'] ?? null) ? $active['at'] : $confirmed;

        return $now - $last <= $this->graceSeconds();
    }

    /** A protected action: the grace period starts again. Only call while it is open. */
    public function slide(Session $session): void
    {
        $session->put(self::ACTIVE, ['of' => self::openedAt($session), 'at' => now()->getTimestamp()]);
    }

    /** A sign-in with a code, a recovery code or a passkey that counts for both: the same proof as a confirmation (S-2150). */
    public function signedIn(Session $session, User $user): void
    {
        $session->put(self::SIGNED_IN, now()->getTimestamp());
        // Resolved here: the audit log needs its key, which a subscriber built at boot must not depend on.
        app(AuditLog::class)->record('auth.grace_opened_by_sign_in', $user, [
            'minutes' => intdiv($this->graceSeconds(), 60), 'at_most_minutes' => intdiv(self::MAX_SECONDS, 60),
        ], $user);
    }

    /** An action was done with a ticket: the next ones of the same route need none for a while, counted from the first. */
    public function openRepeats(Session $session, string $route): void
    {
        $session->put(self::REPEATS, [$route => now()->getTimestamp()]);
    }

    public function mayRepeat(Session $session, string $route): bool
    {
        $repeats = $session->get(self::REPEATS);
        $since = is_array($repeats) ? ($repeats[$route] ?? null) : null;

        return is_int($since) && now()->getTimestamp() - $since <= self::FRESH_SECONDS && $this->isOpen($session);
    }

    /** The sensitive action the open question is about, or null. */
    public function asked(Session $session): ?string
    {
        $for = $session->get(self::ASKED);

        return is_string($for) ? $for : null;
    }

    /** What the person is being asked for: a sensitive action, or (null) a protected area. */
    public function ask(Session $session, ?string $for): void
    {
        if ($for === null) {
            $session->forget(self::ASKED);

            return;
        }

        $session->put(self::ASKED, $for);
    }

    /**
     * After a successful confirmation: the ticket for what was asked, if it was a sensitive action.
     * A dialog names what it showed the question for: after another question in between, no ticket.
     */
    public function confirmed(Session $session, mixed $shown = null): ?string
    {
        $for = $session->pull(self::ASKED);
        $session->forget(self::TICKET);

        if (! is_string($for) || ($shown !== null && $shown !== $for)) {
            return null;
        }

        $this->grant($session, $for);

        return $for;
    }

    /**
     * What the window on the page needs to ask; it offers a passkey only to somebody who has one here.
     *
     * @return array<string, string>
     */
    public static function question(Request $request, string $for): array
    {
        $user = $request->user();

        return ['confirmation' => __('core:auth.confirm_again.needed'), 'confirmation_for' => $for]
            + ($user instanceof User && Passkeys::canConfirm($user, $request->getHost()) ? ['confirmation_passkey' => '1'] : []);
    }

    /** For a route that asks only sometimes: back with the question where a confirmation is too long ago, null where it holds. */
    public function demand(Request $request): ?RedirectResponse
    {
        if (! $this->isOpen($request->session())) {
            $this->ask($request->session(), null);

            return back()->withErrors(self::question($request, 'area'));
        }
        $this->slide($request->session());

        return null;
    }

    public function grant(Session $session, string $for): void
    {
        $session->put(self::TICKET, ['for' => $for, 'of' => self::confirmedAt($session), 'at' => now()->getTimestamp(), 'nonce' => Str::random(32)]);
    }

    /** Whether a ticket for exactly this is waiting. */
    public function isFresh(Session $session, string $for): bool
    {
        $ticket = $session->get(self::TICKET);
        $confirmed = self::confirmedAt($session);

        return is_array($ticket) && $confirmed !== 0
            && ($ticket['for'] ?? null) === $for
            && ($ticket['of'] ?? null) === $confirmed
            && is_int($ticket['at'] ?? null) && now()->getTimestamp() - $ticket['at'] <= self::FRESH_SECONDS
            && is_string($ticket['nonce'] ?? null) && ! Cache::has(self::claim($ticket['nonce']));
    }

    /**
     * Uses the ticket up; returns it, so an action refused by validation can give it back. Requests
     * running at once read the same session: the claim is atomic, so only one of them gets it.
     *
     * @return array<array-key, mixed>|null
     */
    public function spend(Session $session): ?array
    {
        $ticket = $session->pull(self::TICKET);

        return is_array($ticket) && is_string($ticket['nonce'] ?? null) && Cache::add(self::claim($ticket['nonce']), true, self::FRESH_SECONDS) ? $ticket : null;
    }

    /** @param  array<array-key, mixed>  $ticket */
    public function giveBack(Session $session, array $ticket): void
    {
        if (is_string($ticket['nonce'] ?? null)) {
            Cache::forget(self::claim($ticket['nonce']));
        }

        $session->put(self::TICKET, $ticket);
    }

    /** What a route asks a ticket for: its group and its parameters; null when it is not sensitive. */
    public static function subject(mixed $route): ?string
    {
        if (! $route instanceof Route) {
            return null;
        }

        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, self::MARKER)) {
                $group = explode(',', substr($middleware, strlen(self::MARKER)))[0];
                $parameters = array_filter(array_values($route->originalParameters()), is_string(...));

                return implode(':', [$group, ...$parameters]);
            }
        }

        return null;
    }

    private static function claim(string $nonce): string
    {
        return "auth.confirm_ticket:{$nonce}";
    }

    private static function openedAt(Session $session): int
    {
        $at = $session->get(self::SIGNED_IN);

        return max(self::confirmedAt($session), is_int($at) ? $at : 0);
    }

    private static function confirmedAt(Session $session): int
    {
        $at = $session->get(self::CONFIRMED);

        return is_int($at) ? $at : 0;
    }
}
