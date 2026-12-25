<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\Tenancy\Addresses;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The addresses of the workspace as Admin > Address shows them (S-1777). */
class AddressController extends Controller
{
    private const array ID = ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string']]];

    private const array LIST = [
        'type' => 'object',
        'required' => ['addresses', 'claims', 'target'],
        'properties' => [
            'addresses' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'host', 'primary', 'current'], 'properties' => [
                'id' => ['type' => 'string'], 'host' => ['type' => 'string'], 'primary' => ['type' => 'boolean', 'description' => 'Links in mails use it.'], 'current' => ['type' => 'boolean', 'description' => 'The address of this request.'],
            ]]],
            'claims' => ['type' => 'array', 'description' => 'Entered and not proved yet: "value" belongs in a TXT entry named "entry".', 'items' => ['type' => 'object', 'required' => ['id', 'host', 'entry', 'value'], 'properties' => [
                'id' => ['type' => 'string'], 'host' => ['type' => 'string'], 'entry' => ['type' => 'string'], 'value' => ['type' => 'string'],
            ]]],
            'target' => ['type' => 'string', 'description' => 'Where a new address has to point.'],
        ],
    ];

    #[ApiOperation(summary: 'The addresses the workspace is opened at, and those entered but not proved yet.', scope: 'core:admin', permission: 'core.settings.manage', response: self::LIST)]
    public function index(Request $request, Addresses $addresses): JsonResponse
    {
        return response()->json($addresses->all($request->getHost()));
    }

    #[ApiOperation(summary: 'Enter an address of an own domain ("host"). It opens nothing until its domain is proved.', scope: 'core:admin', permission: 'core.settings.manage', response: self::ID, request: ['type' => 'object', 'required' => ['host'], 'properties' => ['host' => ['type' => 'string']]], status: 201)]
    public function store(Request $request, Addresses $addresses): JsonResponse
    {
        return response()->json(['id' => $addresses->enter($request->string('host')->toString(), $this->currentUser($request))->id], 201);
    }

    #[ApiOperation(summary: 'Look for the TXT entry of an entered address. When it is there, the address opens the workspace and gets a new id.', scope: 'core:admin', permission: 'core.settings.manage', response: self::ID)]
    public function check(Request $request, Addresses $addresses, string $address): JsonResponse
    {
        return response()->json(['id' => $addresses->check($address, $this->currentUser($request))->id]);
    }

    #[ApiOperation(summary: 'Make a proved address the main one: links in mails use it.', scope: 'core:admin', permission: 'core.settings.manage', status: 204)]
    public function primary(Request $request, Addresses $addresses, string $address): Response
    {
        $addresses->makePrimary($address, $this->currentUser($request));

        return response()->noContent();
    }

    #[ApiOperation(summary: 'Remove an address, or one that is only entered. Not the main one, and not the one of this request.', scope: 'core:admin', permission: 'core.settings.manage', status: 204)]
    public function destroy(Request $request, Addresses $addresses, string $address): Response
    {
        $addresses->remove($address, $request->getHost(), $this->currentUser($request));

        return response()->noContent();
    }
}
