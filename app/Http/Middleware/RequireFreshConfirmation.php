<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Middleware;

use App\Api\ApiTokens;
use App\Audit\AuditLog;
use App\Auth\Confirmation;
use App\Authorization\PermissionCatalog;
use App\Authorization\TwoFactorRequirement;
use App\Models\Role;
use App\Settings\SettingDefinition;
use App\Settings\Settings;
use App\Users\InvitationChoices;
use App\Users\OwnApproval;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A sensitive action asks every time (S-1712), however recent the confirmation of the area:
 * it needs the ticket of a confirmation given for it, and uses it up. On pages only; API routes
 * never carry it. Modes: "keep" leaves the ticket (pages that only show), "once" uses it up on a
 * link too (a GET that acts), "token" skips tokens whose form asks for a code itself, "settings"
 * asks only for a change that weakens security or moves the company's money, "again" lets the same
 * route go on for a few minutes after the first time, "ordinary" does so for an invitation that hands out
 * nothing but roles without weight (S-2150).
 */
final class RequireFreshConfirmation
{
    /** Where customers pay to: any change asks, also clearing one. */
    private const array PAYEE = ['invoices.iban', 'invoices.bic', 'invoices.bank'];

    public function __construct(private readonly Confirmation $confirmation, private readonly Settings $settings, private readonly AuditLog $audit) {}

    public function handle(Request $request, Closure $next, string $group, string $mode = ''): Response
    {
        $session = $request->session();

        if (! $this->needed($request, $mode)) {
            /** @var Response $response */
            $response = $next($request);

            return $response;
        }

        $for = Confirmation::subject($request->route()) ?? $group;
        $repeat = $this->repeats($request, $mode);

        if (! $this->confirmation->isFresh($session, $for)) {
            if ($repeat === null || ! $this->confirmation->mayRepeat($session, $repeat)) {
                return $this->refuse($request, $for);
            }

            $this->confirmation->slide($session);
            $this->audit->record('auth.confirmation_reused', $request->user(), ['for' => $for], $request->user());

            /** @var Response $response */
            $response = $next($request);

            return $response;
        }

        if ($this->confirmation->isOpen($session)) {
            $this->confirmation->slide($session);
        }

        // Showing something does not use the ticket up: the action that follows does.
        $ticket = null;

        if ($mode === 'once' || (! $request->isMethodSafe() && $mode !== 'keep')) {
            $ticket = $this->confirmation->spend($session);

            // Another request running at once took it.
            if ($ticket === null) {
                return $this->refuse($request, $for);
            }
        }

        /** @var Response $response */
        $response = $next($request);

        // Nothing happened: the person corrects the form without confirming again.
        if ($ticket !== null && ($response instanceof RedirectResponse || $response instanceof JsonResponse) && $response->exception instanceof ValidationException) {
            $this->confirmation->giveBack($session, $ticket);
        } elseif ($ticket !== null && $repeat !== null && $response->getStatusCode() < 400) {
            $this->confirmation->openRepeats($session, $repeat);
        }

        return $response;
    }

    /** The route whose next request may go on without a ticket of its own, or null. */
    private function repeats(Request $request, string $mode): ?string
    {
        $name = $request->route()?->getName();

        return match ($mode) {
            'again' => $name,
            'ordinary' => ! app(InvitationChoices::class)->anyIn($request->all()) && $this->ordinary($request->input('roles')) ? $name : null,
            default => null,
        };
    }

    /** Whether all of these are roles of the company, and none asks for a second factor or touches money, security or what is final. */
    private function ordinary(mixed $ids): bool
    {
        $ids = is_array($ids) ? array_unique(array_filter($ids, is_string(...))) : [];
        $roles = Role::query()->whereIn('id', $ids)->get();

        return $ids !== [] && $roles->count() === count($ids) && ! $roles->contains(fn (Role $role): bool => TwoFactorRequirement::asksFor($role)
            || array_any($role->permissionKeys(), fn (string $right): bool => in_array(app(PermissionCatalog::class)->info($right)->risk, ['security', 'money', 'final'], true)));
    }

    private function refuse(Request $request, string $for): Response
    {
        $session = $request->session();
        $this->confirmation->ask($session, $for);

        abort_if($request->expectsJson(), 423);

        // Inside an open grace period the question comes on the page itself, so what was typed stays.
        if (! $request->isMethodSafe() && $request->hasHeader('X-Inertia') && $this->confirmation->isOpen($session)) {
            // The dialog posts back what it was asked for (App\Auth\Confirmation::confirmed).
            return back()->withErrors(Confirmation::question($request, $for));
        }

        return redirect()->guest(route('password.confirm'));
    }

    /** Whether the route of this request has a sensitive question, and this request needs it. */
    public function asks(Request $request): bool
    {
        $route = $request->route();
        foreach ($route instanceof Route ? $route->gatherMiddleware() : [] as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, Confirmation::MARKER)) {
                return $this->needed($request, explode(',', substr($middleware, strlen(Confirmation::MARKER)))[1] ?? '');
            }
        }

        return false;
    }

    private function needed(Request $request, string $mode): bool
    {
        return match ($mode) {
            'token' => ! ApiTokens::mayIssue(array_values(array_filter($request->array('scopes'), is_string(...)))),
            'settings' => $this->weakensSecurity($request),
            default => true,
        };
    }

    /** A new value of a secret setting, other bank details of the company, approving the own time, or a longer grace period. */
    private function weakensSecurity(Request $request): bool
    {
        $component = $request->route('component');

        return ! is_string($component) || $this->sensitive($component, $request->all()) !== [];
    }

    /**
     * The settings whose new value asks for a confirmation.
     *
     * @param  array<array-key, mixed>  $input
     * @param  bool  $only  what is left out stays as it is
     * @return list<string>
     */
    public function sensitive(string $component, array $input, bool $only = false): array
    {
        return array_values(array_map(fn (SettingDefinition $definition): string => $definition->name, array_filter(
            $this->settings->definitions()[$component] ?? [],
            fn (SettingDefinition $definition): bool => (! $only || array_key_exists($definition->name, $input)) && $this->weakens($definition, $input[$definition->name] ?? null),
        )));
    }

    private function weakens(SettingDefinition $definition, mixed $value): bool
    {
        if ($definition->secret && $value !== null && $value !== '') {
            return true;
        }

        // A field left out is cleared by the save (App\Settings\Settings::save).
        if (in_array($definition->key(), self::PAYEE, true) && $definition->cast($value) !== $this->settings->get($definition->key())) {
            return true;
        }

        // The rule of two people for time and money ends with it (S-1822).
        if ($definition->key() === OwnApproval::SETTING && $definition->cast($value) === true && $this->settings->get($definition->key()) !== true) {
            return true;
        }

        // So does the one before a quote or an invoice goes out (S-1890, S-1891).
        if ($definition->name === 'approval_from' && $this->settings->get($definition->key()) !== null && $definition->cast($value) !== $this->settings->get($definition->key())) {
            return true;
        }

        // Left empty or out, the period is the default again.
        return $definition->key() === 'core.confirmation_minutes' && (is_numeric($value) ? (int) $value : Confirmation::DEFAULT_MINUTES) > $this->confirmation->minutes();
    }
}
