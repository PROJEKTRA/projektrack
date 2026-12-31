<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireFreshConfirmation;
use App\Settings\SettingDefinition;
use App\Settings\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Settings of one component (S-0913, S-0912). Secrets are never returned.
 */
class SettingsController extends Controller
{
    #[ApiOperation(
        summary: 'The settings of one component (core or a module); secret settings only say whether they are set.',
        scope: 'core:admin',
        permission: 'core.settings.manage',
        response: [
            'type' => 'object',
            'required' => ['component', 'values'],
            'properties' => [
                'component' => ['type' => 'string'],
                'values' => ['type' => 'object', 'additionalProperties' => true],
            ],
        ],
    )]
    public function show(Settings $settings, string $component): JsonResponse
    {
        abort_unless(array_key_exists($component, $settings->definitions()), 404);

        return response()->json(['component' => $component, 'values' => self::values($settings, $component)]);
    }

    #[ApiOperation(
        summary: 'Change settings of one component; what is left out stays as it is. A secret, the bank account, a longer time without a new confirmation and approving the own time are changed by a person on the page of the settings, and are refused here.',
        scope: 'core:admin',
        permission: 'core.settings.manage',
        request: ['type' => 'object', 'additionalProperties' => true, 'minProperties' => 1, 'description' => 'The names and kinds of value are those of the answer.'],
        response: ['type' => 'object', 'required' => ['component', 'values', 'changed'], 'properties' => ['component' => ['type' => 'string'], 'values' => ['type' => 'object', 'additionalProperties' => true], 'changed' => ['type' => 'array', 'items' => ['type' => 'string']]]],
    )]
    public function update(Request $request, Settings $settings, RequireFreshConfirmation $confirmation, string $component): JsonResponse
    {
        abort_unless(array_key_exists($component, $settings->definitions()), 404);
        /** @var array<string, mixed> $input */
        $input = $request->all();
        $unknown = array_diff(array_keys($input), array_map(fn (SettingDefinition $definition): string => $definition->name, $settings->definitions()[$component]));
        // A key by mistake must not look like one that was taken.
        $refused = [
            ...array_fill_keys($unknown, __('core:admin_settings.api_unknown')),
            ...array_fill_keys($confirmation->sensitive($component, $input, only: true), __('core:admin_settings.api_page_only', ['page' => route('admin.settings.index', absolute: false)])),
            ...($input === [] ? ['values' => __('core:admin_settings.api_unknown')] : []),
        ];
        if ($refused !== []) {
            throw ValidationException::withMessages($refused);
        }
        $changed = $settings->save($component, $input, $this->currentUser($request), only: true);

        return response()->json(['component' => $component, 'values' => self::values($settings, $component), 'changed' => $changed]);
    }

    /** @return array<string, mixed> */
    private static function values(Settings $settings, string $component): array
    {
        $values = [];
        foreach ($settings->definitions()[$component] as $definition) {
            /** @var SettingDefinition $definition */
            $values[$definition->name] = $definition->secret
                ? ['set' => $settings->isSet($definition->key())]
                : $settings->get($definition->key());
        }

        return $values;
    }
}
