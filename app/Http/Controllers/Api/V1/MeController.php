<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Authorization\Permissions;
use App\Concerns\ProfileValidationRules;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Settings\ProfileController;
use App\I18n\Formats;
use App\Models\ApiToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The token's user (S-0913).
 */
class MeController extends Controller
{
    use ProfileValidationRules;

    private const array ME = [
        'type' => 'object',
        'required' => ['id', 'name', 'email', 'locale', 'format', 'compact', 'skills', 'languages', 'permissions', 'scopes'],
        'properties' => [
            'id' => ['type' => 'string'],
            'name' => ['type' => 'string'],
            'email' => ['type' => 'string', 'format' => 'email'],
            'locale' => ['type' => ['string', 'null']],
            'format' => ['type' => 'object', 'properties' => ['locale' => ['type' => 'string'], 'timeZone' => ['type' => 'string']]],
            'compact' => ['type' => 'boolean', 'description' => 'Lists and forms closer together.'],
            'skills' => ['type' => 'array', 'items' => ['type' => 'string']],
            'languages' => ['type' => 'array', 'items' => ['type' => 'string']],
            'permissions' => ['type' => 'array', 'items' => ['type' => 'string']],
            'scopes' => ['type' => 'array', 'items' => ['type' => 'string']],
        ],
    ];

    #[ApiOperation(
        summary: 'The user the token belongs to, with their permissions and the token scopes.',
        scope: 'core:read',
        response: self::ME,
    )]
    public function show(Request $request, Permissions $permissions, Formats $formats): JsonResponse
    {
        $user = $this->currentUser($request);
        $token = $user->currentAccessToken();
        $format = $formats->for($user);

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'locale' => $user->locale,
            'format' => ['locale' => $format->locale, 'timeZone' => $format->timezone],
            'compact' => $user->compact,
            'skills' => $user->skills,
            'languages' => $user->languages,
            'permissions' => $permissions->of($user),
            'scopes' => $token instanceof ApiToken ? $token->abilities : [],
        ]);
    }

    #[ApiOperation(
        summary: 'Change language, regional format, time zone or look of the token user; what is left out stays, null means that of the company. Name, address and password are changed by the person on the page of the profile, and are refused here.',
        scope: 'core:write',
        request: ['type' => 'object', 'minProperties' => 1, 'properties' => ['locale' => ['type' => ['string', 'null']], 'format_locale' => ['type' => ['string', 'null'], 'description' => 'For example "de-DE".'], 'timezone' => ['type' => ['string', 'null'], 'description' => 'For example "Europe/Sarajevo".'], 'compact' => ['type' => 'boolean']]],
        response: self::ME,
    )]
    public function update(Request $request, Permissions $permissions, Formats $formats, AuditLog $audit): JsonResponse
    {
        $rules = [...array_intersect_key($this->profileRules(), ['locale' => 0, 'format_locale' => 0, 'timezone' => 0]), 'compact' => ['sometimes', 'required', 'boolean']];
        // Who holds the address can set a password: that is for the person.
        $refused = array_diff(array_keys($request->all()), array_keys($rules));
        if ($refused !== [] || $request->all() === []) {
            throw ValidationException::withMessages(array_fill_keys($refused === [] ? ['values'] : $refused, __('core:profile.api_only')));
        }
        /** @var array<string, mixed> $data */
        $data = $request->validate($rules);
        ProfileController::keep($this->currentUser($request), $data, $audit);

        return $this->show($request, $permissions, $formats);
    }
}
