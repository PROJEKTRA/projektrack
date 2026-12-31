<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiOperation;
use App\Http\Controllers\Admin\ModuleController;
use App\Http\Controllers\Controller;
use App\Licensing\EditionGate;
use App\Modules\EditionNotLicensed;
use App\Modules\ModuleRegistry;
use App\Modules\ModuleStillRequired;
use App\Modules\TenantModules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The modules of the tenant through the API, as Admin > Modules shows and
 * switches them (BL-071). Every switch is audited with the token user.
 */
class ModuleApiController extends Controller
{
    private const array MODULE = [
        'type' => 'object',
        'required' => ['key', 'name', 'description', 'enabled', 'licensed', 'plan', 'needed_by', 'leaving'],
        'properties' => [
            'key' => ['type' => 'string'],
            'name' => ['type' => 'string', 'description' => 'String id of the name'],
            'description' => ['type' => ['string', 'null'], 'description' => 'String id of the description'],
            'enabled' => ['type' => 'boolean'],
            'licensed' => ['type' => 'boolean'],
            'plan' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Modules switched on with it, the module last; empty while enabled'],
            'needed_by' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Enabled modules that still need it'],
            'leaving' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'What it concerns when it is switched off, for example open requests of customers'],
        ],
    ];

    #[ApiOperation(summary: 'The modules of the tenant with their state, what switching on brings along and which enabled modules still need each.', scope: 'core:admin', permission: 'core.modules.manage', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::MODULE]]])]
    public function index(ModuleRegistry $registry, TenantModules $modules, EditionGate $editions): JsonResponse
    {
        return response()->json(['data' => ModuleController::rows($registry, $modules, $editions)]);
    }

    #[ApiOperation(summary: 'Switch a module on, with the modules it requires. Refused (422, field module) for a module outside the license. Audited as modules.enabled.', scope: 'core:admin', permission: 'core.modules.manage', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => self::MODULE]], notFound: true)]
    public function enable(Request $request, string $module, ModuleRegistry $registry, TenantModules $modules, EditionGate $editions): JsonResponse
    {
        abort_unless($registry->has($module), 404);
        try {
            $modules->enable($module, $this->currentUser($request));
        } catch (EditionNotLicensed) {
            throw ValidationException::withMessages(['module' => __('core:modules.not_licensed')]);
        }

        return $this->one($module, $registry, $modules, $editions);
    }

    #[ApiOperation(summary: 'Switch a module off; its data stays. Refused (422, field module) while an enabled module still needs it. Audited as modules.disabled.', scope: 'core:admin', permission: 'core.modules.manage', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => self::MODULE]], notFound: true)]
    public function disable(Request $request, string $module, ModuleRegistry $registry, TenantModules $modules, EditionGate $editions): JsonResponse
    {
        abort_unless($registry->has($module), 404);
        try {
            $modules->disable($module, $this->currentUser($request));
        } catch (ModuleStillRequired $e) {
            throw ValidationException::withMessages(['module' => __('core:modules.still_required', ['modules' => implode(', ', array_map(fn (string $k): string => __($registry->get($k)->nameString), $e->dependents))])]);
        }

        return $this->one($module, $registry, $modules, $editions);
    }

    private function one(string $module, ModuleRegistry $registry, TenantModules $modules, EditionGate $editions): JsonResponse
    {
        $row = array_values(array_filter(ModuleController::rows($registry, $modules, $editions), fn (array $m): bool => $m['key'] === $module));

        return response()->json(['data' => $row[0] ?? null]);
    }
}
