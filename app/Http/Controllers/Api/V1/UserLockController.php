<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Auth\LoginThrottle;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lift a sign-in lock after failed attempts (BL-005), as Admin > Users does.
 */
class UserLockController extends Controller
{
    #[ApiOperation(
        summary: 'Lift the sign-in lock of a user after failed sign-in attempts. Audited as auth.unlocked with the token user, without the address.',
        scope: 'core:admin',
        permission: 'core.users.manage',
        response: [
            'type' => 'object',
            'required' => ['id', 'locked_seconds'],
            'properties' => ['id' => ['type' => 'string'], 'locked_seconds' => ['type' => 'integer', 'const' => 0]],
        ],
    )]
    public function unlock(Request $request, string $user, LoginThrottle $throttle, AuditLog $audit): JsonResponse
    {
        $person = User::query()->findOrFail($user);
        $throttle->clear($person->email);
        $audit->record('auth.unlocked', $person, [], $this->currentUser($request));

        return response()->json(['id' => $person->id, 'locked_seconds' => $throttle->availableIn($person->email)]);
    }
}
