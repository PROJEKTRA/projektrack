<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiOperation;
use App\Http\Controllers\Admin\ContactDataController as Page;
use App\Http\Controllers\Controller;
use App\Privacy\ContactData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The data of somebody outside the company, as Admin > Users > data of an outside person does (S-1783). */
class ContactDataController extends Controller
{
    #[ApiOperation(
        summary: 'Everything stored about a person without an account, a contact of a client for example, by e-mail address: a ZIP (application/zip) with one JSON file for each area. Audited as privacy.contact_exported, without the address.',
        scope: 'core:privacy',
        permission: 'core.data_requests.manage',
        response: ['type' => 'string', 'format' => 'binary'],
        request: ['type' => 'object', 'required' => ['email'], 'properties' => ['email' => ['type' => 'string', 'format' => 'email', 'maxLength' => 254]]],
    )]
    public function export(Request $request, ContactData $data): Response
    {
        return response($data->export(Page::email($request), $this->currentUser($request)), 200, ['Content-Type' => 'application/zip', 'Content-Disposition' => 'attachment; filename="contact.zip"', 'Cache-Control' => 'no-store']);
    }

    #[ApiOperation(
        summary: 'Remove a person without an account for good, by e-mail address: contacts, addresses on links, status reports and quotes that led to nothing. What went out with invoices, reminders, open or accepted quotes and signatures is proof and stays; the answer counts it by area. Audited as privacy.contact_removed, without the address.',
        scope: 'core:privacy',
        permission: 'core.data_requests.manage',
        response: ['type' => 'object', 'required' => ['found'], 'properties' => ['found' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['label', 'count'], 'properties' => ['label' => ['type' => 'string'], 'count' => ['type' => 'integer']]]]]],
        request: ['type' => 'object', 'required' => ['email'], 'properties' => ['email' => ['type' => 'string', 'format' => 'email', 'maxLength' => 254]]],
    )]
    public function forget(Request $request, ContactData $data): JsonResponse
    {
        return response()->json(['found' => $data->forget(Page::email($request), $this->currentUser($request))]);
    }
}
