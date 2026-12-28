<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\Users\Department;
use App\Users\Departments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Departments, as Admin > Users > Departments (S-1855). */
class DepartmentController extends Controller
{
    private const array DEPARTMENT = [
        'type' => 'object', 'required' => ['id', 'name', 'lead_id', 'people'],
        'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string'], 'lead_id' => ['type' => ['string', 'null'], 'description' => 'Gives no right.'], 'people' => ['type' => 'array', 'items' => ['type' => 'string']]],
    ];

    private const array INPUT = [
        'type' => 'object', 'required' => ['name', 'people'],
        'properties' => ['name' => ['type' => 'string', 'maxLength' => 100], 'lead_id' => ['type' => ['string', 'null']], 'people' => ['type' => 'array', 'maxItems' => 2000, 'items' => ['type' => 'string'], 'description' => 'Everybody who is in it afterwards. Who is in another one moves.']],
    ];

    private const array CHANGE = [
        ...self::INPUT,
        'properties' => [...self::INPUT['properties'], 'people_before' => ['type' => ['array', 'null'], 'maxItems' => 2000, 'items' => ['type' => 'string'], 'description' => 'The people as you read them. With it only who you added or took out changes, and what somebody else saved since then stays.']],
    ];

    public function __construct(private readonly Departments $departments) {}

    #[ApiOperation(summary: 'The departments with the ids of their people.', scope: 'core:people', permission: 'core.users.manage', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::DEPARTMENT]]])]
    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->departments->all()]);
    }

    #[ApiOperation(summary: 'Add a department. It groups people for calendars and lists and gives nobody a right.', scope: 'core:people', permission: 'core.users.manage', status: 201, response: self::DEPARTMENT, request: self::INPUT)]
    public function store(Request $request): JsonResponse
    {
        return $this->one($this->departments->save($this->currentUser($request), null, $request->all()), 201);
    }

    #[ApiOperation(summary: 'Change a department. Everything is replaced: without "lead_id" it has no lead.', scope: 'core:people', permission: 'core.users.manage', response: self::DEPARTMENT, request: self::CHANGE)]
    public function update(Request $request, string $department): JsonResponse
    {
        return $this->one($this->departments->save($this->currentUser($request), $department, $request->all()));
    }

    #[ApiOperation(summary: 'Delete a department. Its people stay, without one.', scope: 'core:people', permission: 'core.users.manage', status: 204)]
    public function destroy(Request $request, string $department): Response
    {
        $this->departments->delete($this->currentUser($request), $department);

        return response()->noContent();
    }

    private function one(Department $department, int $status = 200): JsonResponse
    {
        return response()->json(array_values(array_filter($this->departments->all(), fn (array $d): bool => $d['id'] === $department->id))[0], $status);
    }
}
