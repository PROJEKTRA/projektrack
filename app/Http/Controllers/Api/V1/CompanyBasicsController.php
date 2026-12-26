<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\Settings\CompanyBasics;
use App\Settings\Settings;
use App\Users\OwnApproval;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Country, currency, language, time zone and VAT status of the company (S-1787). */
class CompanyBasicsController extends Controller
{
    private const array FIELDS = [
        'country' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 2], 'currency' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 3],
        'default_locale' => ['type' => 'string'], 'timezone' => ['type' => 'string'],
        'vat_status' => ['type' => 'string', 'enum' => ['registered', 'small_business', 'not_registered'], 'description' => 'Only while the module of invoices is switched on.'],
        'vat_status_from' => ['type' => ['string', 'null'], 'format' => 'date', 'description' => 'First day of another VAT status; needed once documents exist. Services before it keep the old one. At most a year ahead.'],
        'vat_status_confirmed' => ['type' => 'boolean', 'description' => 'Send true after a 422 with "vat_status_confirm": it names documents of the time from that day on which were made with the old status.'],
        'own_approval' => ['type' => 'boolean', 'description' => 'The own time and expenses count as approved when they are handed in. Only while the token user is the only active full user of the company; ends by itself when another one comes.'],
    ];

    private const array RESPONSE = [
        'type' => 'object',
        'required' => ['values', 'locked'],
        'properties' => [
            'values' => ['type' => 'object', 'properties' => self::FIELDS],
            'locked' => ['type' => 'object', 'description' => 'Why country or currency can no longer be changed, null while they can.', 'properties' => ['country' => ['type' => ['string', 'null']], 'currency' => ['type' => ['string', 'null']]]],
        ],
    ];

    #[ApiOperation(summary: 'The basics of the company, and what of them can no longer be changed.', scope: 'core:admin', permission: 'core.settings.manage', response: self::RESPONSE)]
    public function show(CompanyBasics $basics, Settings $settings): JsonResponse
    {
        return response()->json(['values' => [...$basics->values(), 'own_approval' => $settings->get(OwnApproval::SETTING)], 'locked' => $basics->locked()]);
    }

    #[ApiOperation(
        summary: 'Change basics of the company; what is left out stays as it is.',
        scope: 'core:admin',
        permission: 'core.settings.manage',
        request: ['type' => 'object', 'properties' => self::FIELDS],
        response: self::RESPONSE,
    )]
    public function update(Request $request, CompanyBasics $basics, Settings $settings): JsonResponse
    {
        /** @var array<string, mixed> $input */
        $input = $request->all();
        DB::transaction(function () use ($basics, $settings, $input, $request): void {
            $basics->change($input, $this->currentUser($request));
            // Not part of the page of the first questions: there it would need a confirmation of its own.
            $settings->save('core', array_intersect_key($input, ['own_approval' => true]), $this->currentUser($request), only: true);
        });

        return $this->show($basics, $settings);
    }
}
