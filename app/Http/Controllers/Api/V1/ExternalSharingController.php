<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\SharedLinks\ExternalSharing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The policy for external sharing as Admin > External sharing shows it (BL-061).
 */
class ExternalSharingController extends Controller
{
    private const array LINKS = [
        'type' => 'object',
        'required' => ['domains', 'total', 'links'],
        'properties' => [
            'domains' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Allowed domains; empty means no restriction.'],
            'total' => ['type' => 'integer', 'description' => 'Open links outside the policy; links lists the newest 200.'],
            'links' => ['type' => 'array', 'items' => [
                'type' => 'object',
                'required' => ['id', 'type', 'recipient', 'created_by', 'created_at', 'expires_at', 'last_accessed_at'],
                'properties' => [
                    'id' => ['type' => 'string'], 'type' => ['type' => 'string'], 'recipient' => ['type' => 'string'],
                    'created_by' => ['type' => ['string', 'null']], 'created_at' => ['type' => ['string', 'null']],
                    'expires_at' => ['type' => 'string'], 'last_accessed_at' => ['type' => ['string', 'null']],
                ],
            ]],
        ],
    ];

    #[ApiOperation(
        summary: 'The domains the organization allows for external sharing (setting core.external_share_domains) and the open shared links mailed or copied for an address outside them. Links without a known address are not listed.',
        scope: 'core:admin',
        permission: 'core.settings.manage',
        response: self::LINKS,
    )]
    public function index(ExternalSharing $sharing): JsonResponse
    {
        return response()->json($sharing->report());
    }

    #[ApiOperation(
        summary: 'Revoke one open shared link that was mailed or copied for an address outside the policy; 404 for any other link. Audited as shared_links.revoked.',
        scope: 'core:admin',
        permission: 'core.settings.manage',
        response: ['type' => 'object', 'required' => ['revoked'], 'properties' => ['revoked' => ['type' => 'integer', 'const' => 1]]],
    )]
    public function revoke(Request $request, ExternalSharing $sharing, string $link): JsonResponse
    {
        abort_if($sharing->revoke($this->currentUser($request), $link) === 0, 404);

        return response()->json(['revoked' => 1]);
    }

    #[ApiOperation(
        summary: 'Revoke every open shared link that was mailed or copied for an address outside the policy. Audited as shared_links.revoked for each and external_sharing.revoked_outside with the count.',
        scope: 'core:admin',
        permission: 'core.settings.manage',
        response: ['type' => 'object', 'required' => ['revoked'], 'properties' => ['revoked' => ['type' => 'integer']]],
    )]
    public function revokeAll(Request $request, ExternalSharing $sharing): JsonResponse
    {
        return response()->json(['revoked' => $sharing->revoke($this->currentUser($request))]);
    }
}
