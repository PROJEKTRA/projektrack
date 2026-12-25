<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiOperation;
use App\Authorization\PermissionInfo;
use App\Authorization\RoleAdministration;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The roles of the company and their rights, as Admin > Roles shows and changes them (S-1785). */
class RoleController extends Controller
{
    private const array KEYS = ['type' => 'array', 'items' => ['type' => 'string']];

    private const array ROLE = [
        'type' => 'object',
        'required' => ['id', 'name', 'description', 'own', 'portal', 'people', 'two_factor', 'two_factor_fixed', 'full', 'rights', 'change', 'project'],
        'properties' => [
            'id' => ['type' => 'string'],
            'name' => ['type' => 'string'],
            'description' => ['type' => 'string'],
            'own' => ['type' => 'boolean', 'description' => 'Made by the company; can be renamed and deleted.'],
            'portal' => ['type' => 'boolean'],
            'people' => ['type' => 'integer', 'description' => 'How many people have it; 0 for a role in projects.'],
            'two_factor' => ['type' => 'boolean', 'description' => 'It asks for a second factor.'],
            'two_factor_fixed' => ['type' => 'boolean', 'description' => 'That cannot be switched off.'],
            'full' => ['type' => 'boolean', 'description' => 'People with it need a full license.'],
            'rights' => self::KEYS,
            'change' => ['type' => 'boolean', 'description' => 'The token user may change it.'],
            'project' => ['type' => 'boolean'],
        ],
    ];

    private const array LIST = [
        'type' => 'object',
        'required' => ['roles', 'project_roles', 'groups'],
        'properties' => [
            'roles' => ['type' => 'array', 'items' => self::ROLE],
            'project_roles' => ['type' => 'array', 'items' => self::ROLE],
            'groups' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['key', 'name', 'rights'], 'properties' => [
                'key' => ['type' => 'string'],
                'name' => ['type' => 'string'],
                'rights' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['key', 'name', 'help', 'risk', 'sensitive', 'needs', 'project', 'light', 'two_factor', 'allowed'], 'properties' => [
                    'key' => ['type' => 'string'],
                    'name' => ['type' => 'string'],
                    'help' => ['type' => 'string'],
                    'risk' => ['type' => 'string', 'enum' => PermissionInfo::RISKS],
                    'sensitive' => ['type' => 'boolean', 'description' => 'It opens costs, rates, amounts or budgets.'],
                    'needs' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Rights without which it does nothing.'],
                    'project' => ['type' => 'boolean', 'description' => 'A role in projects can have it.'],
                    'light' => ['type' => 'boolean', 'description' => 'It does not need a full license.'],
                    'two_factor' => ['type' => 'boolean', 'description' => 'It asks for a second factor.'],
                    'allowed' => ['type' => 'boolean', 'description' => 'The token user may give it.'],
                ]]],
            ]]],
        ],
    ];

    private const array ID = ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string']]];

    public function __construct(private readonly RoleAdministration $roles) {}

    #[ApiOperation(summary: 'All roles with their rights, the roles in projects, and what each right means.', scope: 'core:people', permission: 'core.roles.manage', response: self::LIST)]
    public function index(Request $request): JsonResponse
    {
        $actor = $this->currentUser($request);

        return response()->json(['roles' => $this->roles->roles($actor), 'project_roles' => $this->roles->projectRoles($actor), 'groups' => $this->roles->groups($actor)]);
    }

    #[ApiOperation(summary: 'Copy a role ("from") under a new name. Refused (403) when it holds a right the token user does not have.', scope: 'core:people', permission: 'core.roles.manage', response: self::ID, request: ['type' => 'object', 'required' => ['from', 'name'], 'properties' => ['from' => ['type' => 'string'], 'name' => ['type' => 'string', 'maxLength' => 120], 'description' => ['type' => ['string', 'null'], 'maxLength' => 500]]], status: 201)]
    public function store(Request $request): JsonResponse
    {
        return response()->json(['id' => $this->roles->copy($this->currentUser($request), $request->string('from')->toString(), $request->only('name', 'description'))->id], 201);
    }

    #[ApiOperation(summary: 'Change a role: "give" and "take" name rights, everything else stays. Name and description only of an own role. Refused (403) for rights the token user does not have.', scope: 'core:people', permission: 'core.roles.manage', response: self::ID, request: ['type' => 'object', 'properties' => ['name' => ['type' => 'string', 'maxLength' => 120], 'description' => ['type' => ['string', 'null'], 'maxLength' => 500], 'two_factor' => ['type' => 'boolean'], 'give' => self::KEYS, 'take' => self::KEYS]], notFound: true)]
    public function update(Request $request, string $role): JsonResponse
    {
        return response()->json(['id' => $this->roles->change($this->currentUser($request), $role, $request->only('name', 'description', 'two_factor', 'give', 'take'))->id]);
    }

    #[ApiOperation(summary: 'Change what a role in projects may do there: "give" and "take" name rights, everything else stays.', scope: 'core:people', permission: 'core.roles.manage', response: self::ID, request: ['type' => 'object', 'properties' => ['give' => self::KEYS, 'take' => self::KEYS]], notFound: true)]
    public function updateProjectRole(Request $request, string $role): JsonResponse
    {
        return response()->json(['id' => $this->roles->changeInProjects($this->currentUser($request), $role, $request->only('give', 'take'))->id]);
    }

    #[ApiOperation(summary: 'Delete an own role. Refused (422, field role) while somebody has it.', scope: 'core:people', permission: 'core.roles.manage', status: 204, notFound: true)]
    public function destroy(Request $request, string $role): Response
    {
        $this->roles->delete($this->currentUser($request), $role);

        return response()->noContent();
    }
}
