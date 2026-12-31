<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Crm\Domain\ClientHistory;
use Modules\Crm\Domain\Company;

/** The history of a client over all modules (S-1834); each of them shows only what the person may see. */
class HistoryController extends Controller
{
    private const array TEXT = ['type' => 'string'];

    public function show(Request $request, string $company, ClientHistory $history): Response
    {
        $model = Company::query()->findOrFail($company);
        [$kind, $year, $page] = self::chosen($request);

        return Inertia::render('Crm::History', [
            'company' => $model->only(['id', 'name']),
            'history' => $history->page($model->id, $this->currentUser($request), $kind, $year, $page),
            'kind' => $kind, 'year' => $year,
        ]);
    }

    #[ApiOperation(summary: 'What happened with a customer, from all modules in one list, the newest first, 50 per page ("page"): quotes sent and answered, projects started and closed, service reports approved, invoices issued, sent, paid and cancelled, reminders, requests opened, closed and opened again. "kind" takes only one of "kinds", "year" one year (YYYY). A module that is off, that the user has no right for or whose scope (such as invoices:read) the token lacks is left out. "text" is the id of a sentence and "args" its values; "href" leads to the page, or with "file" to the document.', scope: 'crm:read', permission: 'crm.view', response: ['type' => 'object', 'required' => ['data', 'page', 'pages', 'kinds', 'years'], 'properties' => [
        'data' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['day', 'kind', 'text', 'args', 'href'], 'properties' => ['day' => ['type' => 'string', 'format' => 'date'], 'kind' => self::TEXT, 'text' => self::TEXT, 'args' => ['type' => 'object'], 'href' => self::TEXT, 'file' => ['type' => 'boolean'], 'amount_minor' => ['type' => ['integer', 'null']], 'currency' => ['type' => ['string', 'null']]]]],
        'page' => ['type' => 'integer'], 'pages' => ['type' => 'integer'], 'kinds' => ['type' => 'array', 'items' => self::TEXT], 'years' => ['type' => 'array', 'items' => self::TEXT],
    ]], tag: 'crm')]
    public function apiShow(Request $request, string $company, ClientHistory $history): JsonResponse
    {
        $model = Company::query()->findOrFail($company);
        [$kind, $year, $page] = self::chosen($request);

        return response()->json($history->page($model->id, $this->currentUser($request), $kind, $year, $page));
    }

    /** @return array{0: string|null, 1: string|null, 2: int} what is no kind or year finds nothing or is left out, so an old address still opens */
    private static function chosen(Request $request): array
    {
        $kind = $request->query('kind');
        $year = $request->query('year');

        return [is_string($kind) && $kind !== '' ? $kind : null, is_string($year) && preg_match('/^\d{4}$/', $year) === 1 ? $year : null, $request->integer('page', 1)];
    }
}
