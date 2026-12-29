<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiOperation;
use App\Authorization\ChangeableUsers;
use App\Authorization\UserType;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Privacy\PeopleData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The data of a person, as Admin > Users > data of a person does (S-1765, S-1766). */
class PersonDataController extends Controller
{
    #[ApiOperation(
        summary: 'Everything stored about a user as a ZIP (application/zip) with one JSON file for each area, for a request for access. It holds health data (kinds and notes of absences) and the bank account; no secrets and no names of other users. Audited as privacy.exported.',
        scope: 'core:privacy',
        permission: 'core.data_requests.manage',
        response: ['type' => 'string', 'format' => 'binary'],
    )]
    public function export(Request $request, string $user, PeopleData $data): Response
    {
        $person = User::query()->where('user_type', '!=', UserType::Service)->findOrFail($user);

        return response($data->export($person, $this->currentUser($request)), 200, ['Content-Type' => 'application/zip', 'Content-Disposition' => 'attachment; filename="person.zip"', 'Cache-Control' => 'no-store']);
    }

    #[ApiOperation(
        summary: 'Make a deactivated user anonymous for good: name, address, sign-in, bank account and notes of absences are removed, time and documents stay. "name" is the present name of the user, to confirm. 422 while the user is active, has time, absences or expenses that wait for a decision or payment, or the name differs. "reason" is needed (422) while the company keeps names (setting person_name_years) or the person left something unfinished; it stays in the audit log and must not hold the name; 403 for the own account and nobody holding a permission the token user lacks. Audited as privacy.anonymized.',
        scope: 'core:privacy',
        permission: 'core.data_requests.manage',
        response: ['type' => 'object', 'required' => ['id', 'name'], 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string']]],
        request: ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => ['type' => 'string', 'maxLength' => 200], 'reason' => ['type' => ['string', 'null'], 'maxLength' => 500]]],
    )]
    public function anonymize(Request $request, string $user, PeopleData $data, ChangeableUsers $users): JsonResponse
    {
        $actor = $this->currentUser($request);
        $person = $users->find($actor, $user);
        $request->validate(['name' => ['required', 'string', 'max:200'], 'reason' => ['nullable', 'string', 'max:500']]);
        $former = $data->anonymize($person, $request->string('name')->toString(), $request->string('reason')->toString(), $actor);

        return response()->json(['id' => $former->id, 'name' => $former->name]);
    }
}
