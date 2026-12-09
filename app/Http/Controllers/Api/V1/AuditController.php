<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiOperation;
use App\Audit\AuditBrowser;
use App\Http\Controllers\Controller;
use App\I18n\Formats;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The audit log of the tenant over the API (BL-004), as Admin > Security > Audit.
 */
class AuditController extends Controller
{
    private const string FILTERS = '"from" and "to" (days, Y-m-d, in the time zone of the token user), "actor" (user id, "system" or "guest"), "action"';

    public function __construct(
        private readonly AuditBrowser $browser,
        private readonly Formats $formats,
        private readonly TenantContext $tenant,
    ) {}

    #[ApiOperation(
        summary: 'Audit entries of the tenant, newest first, 50 per page ("page", '.self::FILTERS.'). Times in UTC.',
        scope: 'core:admin',
        permission: 'core.audit.view',
        response: [
            'type' => 'object',
            'required' => ['data', 'current_page', 'last_page', 'total'],
            'properties' => [
                'data' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'required' => ['seq', 'occurred_at', 'actor', 'action', 'subject'],
                    'properties' => [
                        'seq' => ['type' => 'integer'],
                        'occurred_at' => ['type' => 'string', 'format' => 'date-time'],
                        'actor' => ['type' => 'object', 'required' => ['type', 'id', 'name'], 'properties' => [
                            'type' => ['type' => 'string', 'enum' => ['user', 'guest', 'system']],
                            'id' => ['type' => ['string', 'null']],
                            'name' => ['type' => ['string', 'null']],
                        ]],
                        'action' => ['type' => 'string'],
                        'subject' => ['type' => ['object', 'null'], 'properties' => ['type' => ['type' => 'string'], 'id' => ['type' => ['string', 'null']]]],
                    ],
                ]],
                'current_page' => ['type' => 'integer'],
                'last_page' => ['type' => 'integer'],
                'total' => ['type' => 'integer'],
            ],
        ],
    )]
    public function index(Request $request): JsonResponse
    {
        $page = $this->browser->page($this->browser->filters($request), $this->formats->current()->timezone);

        return response()->json([
            'data' => $page->items(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
        ]);
    }

    #[ApiOperation(
        summary: 'The filtered audit entries as a file ("format": csv or xlsx; '.self::FILTERS.'), times in the time zone of the token user, at most 50,000 as CSV (streamed) and 10,000 as XLSX. The export is audited.',
        scope: 'core:admin',
        permission: 'core.audit.export',
        response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'],
    )]
    public function export(Request $request): Response
    {
        return $this->browser->download($request, $this->currentUser($request), $this->formats->current()->timezone);
    }

    #[ApiOperation(
        summary: 'Recompute the audit hash chain of the tenant and name the first broken entry, if any. Audited as audit.verified with the result. 409 while a check of the tenant runs, 429 within a minute of the last one.',
        scope: 'core:admin',
        permission: 'core.audit.view',
        response: [
            'type' => 'object',
            'required' => ['intact', 'checked', 'broken_at_seq', 'problem'],
            'properties' => [
                'intact' => ['type' => 'boolean'],
                'checked' => ['type' => 'integer', 'description' => 'Entries found intact before the first broken one'],
                'broken_at_seq' => ['type' => ['integer', 'null']],
                'problem' => ['type' => ['string', 'null'], 'enum' => ['gap', 'link', 'changed', 'unknown_key', 'head', 'anchor', null]],
            ],
        ],
    )]
    public function verify(Request $request): JsonResponse
    {
        $result = $this->browser->verify((string) $this->tenant->id(), $this->currentUser($request));
        if ($result === AuditBrowser::RUNNING) {
            return response()->json(['message' => __('core:audit.page.running')], 409);
        }
        if (is_string($result)) {
            return response()->json(['message' => __('core:audit.page.cooldown')], 429, ['Retry-After' => (string) AuditBrowser::VERIFY_COOLDOWN]);
        }

        return response()->json(['intact' => $result->intact, 'checked' => $result->checked, 'broken_at_seq' => $result->brokenAtSeq, 'problem' => $result->problem]);
    }
}
