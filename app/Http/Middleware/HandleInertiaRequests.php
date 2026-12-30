<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Middleware;

use App\Ai\Gateway;
use App\Authorization\OnBehalf;
use App\Authorization\Permissions;
use App\Authorization\PortalEntry;
use App\Authorization\PortalGate;
use App\Authorization\Preview;
use App\Branding\Brand;
use App\Doctor\Doctor;
use App\Doctor\DoctorAccess;
use App\I18n\Formats;
use App\I18n\Strings;
use App\Licensing\LicenseAccess;
use App\Licensing\LicenseWarning;
use App\Models\AppNotification;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Middleware;
use Symfony\Component\HttpFoundation\Response;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        if (($visitor = app(PortalGate::class)->visitor($request)) !== null) {
            return $this->portal($request, $visitor);
        }

        return [
            ...parent::share($request),
            // Brand of the tenant (S-0911); never the product name from configuration.
            'name' => app(Brand::class)->nameForRequest(),
            'brand' => app(Brand::class)->toArray(),
            'auth' => [
                'user' => $user,
                // For showing or hiding UI only; the server checks every action again.
                'permissions' => $user instanceof User ? app(Permissions::class)->of($user) : [],
                // Also what project roles give in at least one project (navigation).
                'permissionsAnywhere' => $user instanceof User ? array_values(array_unique([...app(Permissions::class)->anywhere($user), ...app(OnBehalf::class)->lent($user)])) : [],
            ],
            // An administrator looks as a role or a person (S-1786).
            'preview' => fn (): ?array => $user instanceof User && $request->hasSession() ? app(Preview::class)->shown($request->session()) : null,
            // Which string bundle the page needs (S-0916).
            'strings' => $this->strings($user instanceof User ? 'strings.signed_in' : 'strings.bundle'),
            // Regional format and time zone for dates and amounts (S-0919).
            'formats' => app(Formats::class)->current()->toArray(),
            // Country of the company: some forms ask other things there (PRD-US-02).
            'country' => fn (): ?string => $user instanceof User && app(TenantContext::class)->has() ? app(TenantContext::class)->current()->country_code : null,
            // What operator administrators should know about the license (S-0977).
            'licenseWarning' => fn (): ?string => $user instanceof User && app(LicenseAccess::class)->allows($user) && ($warning = app(LicenseWarning::class)->current()) !== null && is_string($text = __($warning['message'], $warning['args'])) ? $text : null,
            // Menu entry of the license, for operator administrators (S-0976).
            'licenseAccess' => fn (): bool => $user instanceof User && app(LicenseAccess::class)->allows($user),
            // What is switched on for the company, so the explanations name no step it does not have (S-2116).
            'modules' => fn (): array => $user instanceof User && app(TenantContext::class)->has() ? app(TenantModules::class)->enabled() : [],
            // Critical findings of the system check for operator administrators
            // (S-0988); null hides the menu entry for everyone else.
            'doctorAlerts' => fn (): ?int => $user instanceof User && app(DoctorAccess::class)->allows($user)
                ? app(Doctor::class)->criticalProblems()
                : null,
            // Unread notifications for the bell (S-0912).
            'unreadNotifications' => fn (): int => $user instanceof User
                ? AppNotification::query()->where('user_id', $user->id)->whereNull('read_at')->count()
                : 0,
            // Entry of the command window (S-1723): only where AI is set up for it and this person may use it.
            'commandWindow' => fn (): bool => $user instanceof User && app(TenantContext::class)->has() && app(Gateway::class)->available($user, 'command_window.command'),
            // Integrity warning for those who may read the audit log (S-0907).
            'auditWarning' => fn (): ?string => $this->auditWarning($user),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }

    /**
     * All that an account of a customer gets with each page: no rights, no modules, no version, no counts (S-1970).
     *
     * @return array<string, mixed>
     */
    private function portal(Request $request, User $visitor): array
    {
        $brand = app(Brand::class)->forCustomers();

        return [
            ...parent::share($request),
            'portal' => true,
            'name' => $brand['name'],
            'brand' => $brand,
            'auth' => [
                'user' => ['name' => $visitor->name, 'email' => $visitor->email, 'compact' => $visitor->compact],
                'permissions' => [],
                'permissionsAnywhere' => [],
            ],
            'preview' => $visitor->is($request->user()) ? null : app(Preview::class)->shown($request->session()),
            'strings' => $this->strings('strings.portal'),
            // What modules add to its menu (S-2071).
            'portalEntries' => fn (): array => $this->portalEntries(),
            'formats' => app(Formats::class)->current()->toArray(),
        ];
    }

    /** @return list<array{href: string, text: string}> */
    private function portalEntries(): array
    {
        $entries = [];
        /** @var PortalEntry $module */
        foreach (app()->tagged(PortalEntry::TAG) as $module) {
            $entries[] = $module->entry();
        }

        return array_values(array_filter($entries));
    }

    /**
     * Signed-in people get the bundle with the texts of the modules (BL-033).
     *
     * @return array{locale: string, dir: string, version: string, url: string}
     */
    private function strings(string $route): array
    {
        $strings = app(Strings::class);
        $chain = $strings->chain();
        $version = $strings->bundleVersion($chain, $route === 'strings.signed_in', $route === 'strings.portal');

        return [
            'locale' => $chain[0],
            'dir' => $strings->direction($chain[0]),
            'version' => $version,
            'url' => route($route, ['chain' => implode('.', $chain), 'version' => $version], false),
        ];
    }

    /** Never the address of a shared link: it holds the token (S-0987). */
    public function shouldStoreCurrentUrl(Request $request, Response $response): bool
    {
        return ! $request->routeIs('shared.*', 'licensing.buy.*', 'signup.*', 'service_desk.stop.*') && parent::shouldStoreCurrentUrl($request, $response);
    }

    private function auditWarning(mixed $user): ?string
    {
        if (! $user instanceof User || ! app(Permissions::class)->allows($user, 'core.audit.view')) {
            return null;
        }

        $broken = DB::table('audit_chain_heads')->where('tenant_id', $user->tenant_id)->value('broken_at_seq');

        if (! is_numeric($broken)) {
            return null;
        }

        return app(Strings::class)->get('core:audit.integrity_warning', ['seq' => (int) $broken]);
    }
}
