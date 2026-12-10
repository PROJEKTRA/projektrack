<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Auth\LoginThrottle;
use App\Authorization\ChangeableUsers;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lift a sign-in lock after failed attempts (BL-005), as Admin > Users does.
 */
class UserLockController extends Controller
{
    #[ApiOperation(
        summary: 'Lift the sign-in lock of a user after failed sign-in attempts. Not the own account and nobody holding a permission the token user lacks (403). The next lock still doubles. Audited as auth.unlocked with the token user, without the address.',
        scope: 'core:admin',
        permission: 'core.users.manage',
        response: [
            'type' => 'object',
            'required' => ['id', 'locked_seconds'],
            'properties' => ['id' => ['type' => 'string'], 'locked_seconds' => ['type' => 'integer', 'const' => 0]],
        ],
    )]
    public function unlock(Request $request, string $user, LoginThrottle $throttle, AuditLog $audit, ChangeableUsers $users): JsonResponse
    {
        $actor = $this->currentUser($request);
        // Not the own account, nobody holding more than the actor (SEC-31).
        $person = $users->find($actor, $user);
        $throttle->lift($person->email);
        $audit->record('auth.unlocked', $person, [], $actor);

        return response()->json(['id' => $person->id, 'locked_seconds' => $throttle->accountLock($person->email)]);
    }
}
