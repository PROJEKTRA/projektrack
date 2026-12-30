<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Licensing\EditionGate;
use App\Modules\EditionNotLicensed;
use App\Modules\LeavingNote;
use App\Modules\ModuleManifest;
use App\Modules\ModuleRegistry;
use App\Modules\ModuleStillRequired;
use App\Modules\TenantModules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin > Modules (BL-071): the modules of the tenant, switched on with what
 * they require and off unless an enabled module still needs them. Module
 * data stays either way; every switch is audited (modules.enabled, modules.disabled).
 */
class ModuleController extends Controller
{
    public function index(ModuleRegistry $registry, TenantModules $modules, EditionGate $editions): Response
    {
        return Inertia::render('admin/Modules', ['modules' => self::rows($registry, $modules, $editions)]);
    }

    /**
     * The modules with their state; also the answer of the API.
     *
     * @return list<array{key: string, name: string, description: string|null, enabled: bool, licensed: bool, plan: list<string>, needed_by: list<string>, leaving: list<string>}>
     */
    public static function rows(ModuleRegistry $registry, TenantModules $modules, EditionGate $editions): array
    {
        $enabled = $modules->enabled();
        $notes = [];
        foreach (app()->tagged(LeavingNote::TAG) as $note) {
            if ($note instanceof LeavingNote && in_array($note->module(), $enabled, true)) {
                $notes[$note->module()][] = $note->text();
            }
        }

        return array_values(array_map(fn (ModuleManifest $m): array => [
            'key' => $m->key,
            'name' => $m->nameString,
            'description' => is_string($m->raw['description_string'] ?? null) ? $m->raw['description_string'] : null,
            'enabled' => in_array($m->key, $enabled, true),
            'licensed' => $editions->allows($m->edition),
            // What switching on brings along, and who still needs it while on.
            'plan' => in_array($m->key, $enabled, true) ? [] : $modules->enablePlan($m->key),
            'needed_by' => $registry->dependentsOf($m->key, $enabled),
            // Read before it is switched off.
            'leaving' => array_values(array_filter($notes[$m->key] ?? [])),
        ], $registry->all()));
    }

    public function enable(Request $request, string $module, ModuleRegistry $registry, TenantModules $modules): RedirectResponse
    {
        abort_unless($registry->has($module), 404);
        try {
            $modules->enable($module, $this->currentUser($request));
        } catch (EditionNotLicensed) {
            throw ValidationException::withMessages(['module' => __('core:modules.not_licensed')]);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:modules.enabled')]);

        return to_route('admin.modules.index');
    }

    public function disable(Request $request, string $module, ModuleRegistry $registry, TenantModules $modules): RedirectResponse
    {
        abort_unless($registry->has($module), 404);
        try {
            $modules->disable($module, $this->currentUser($request));
        } catch (ModuleStillRequired $e) {
            throw ValidationException::withMessages(['module' => __('core:modules.still_required', ['modules' => implode(', ', array_map(fn (string $k): string => __($registry->get($k)->nameString), $e->dependents))])]);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:modules.disabled')]);

        return to_route('admin.modules.index');
    }
}
