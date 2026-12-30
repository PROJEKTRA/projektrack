<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Modules\ServiceDesk\Domain\DeskStart;

/** The first steps of a service desk and its sample (S-1988). */
class StartController extends Controller
{
    private const array START = ['type' => 'object', 'required' => ['steps', 'sample'], 'properties' => [
        'steps' => ['type' => 'array', 'description' => 'Those whose page the token user may open.', 'items' => ['type' => 'object', 'required' => ['key', 'href', 'done', 'skipped'], 'properties' => ['key' => ['type' => 'string', 'enum' => ['project', 'kinds', 'mailbox', 'targets', 'contact']], 'href' => ['type' => 'string'], 'done' => ['type' => 'boolean'], 'skipped' => ['type' => 'boolean']]]],
        'sample' => ['type' => 'string', 'enum' => ['offered', 'there', 'no'], 'description' => 'no: the token user may not add or remove it.'],
        'kept' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'After removing the sample: names of kinds and of the customer that stay, because they are used or were changed.'],
    ]];

    public function skip(Request $request, string $step, DeskStart $start): RedirectResponse
    {
        $this->skipped($request, $step, $start);

        return back();
    }

    public function add(Request $request, DeskStart $start): RedirectResponse
    {
        $start->add($this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:start.sample_added')]);

        return to_route('service_desk.index', ['queue' => 'open']);
    }

    public function remove(Request $request, DeskStart $start): RedirectResponse
    {
        $kept = $start->remove($this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => $kept === [] ? __('servicedesk:start.sample_removed') : __('servicedesk:start.sample_kept', ['names' => implode(', ', $kept)])]);

        return back();
    }

    #[ApiOperation(summary: 'The first steps of the service desk, and whether a sample can be added or is there.', scope: 'servicedesk:read', permission: 'servicedesk.portal.manage', response: self::START, tag: 'servicedesk')]
    public function apiShow(Request $request, DeskStart $start): JsonResponse
    {
        return response()->json($start->for($this->currentUser($request)));
    }

    #[ApiOperation(summary: 'Skip a step for the whole company, or open it again.', scope: 'servicedesk:write', permission: 'servicedesk.portal.manage', response: self::START, request: ['type' => 'object', 'required' => ['skipped'], 'properties' => ['skipped' => ['type' => 'boolean']]], tag: 'servicedesk')]
    public function apiSkip(Request $request, string $step, DeskStart $start): JsonResponse
    {
        $this->skipped($request, $step, $start);

        return $this->apiShow($request, $start);
    }

    #[ApiOperation(summary: 'Add a sample: an invented customer with three kinds of requests, not offered in the portal, and four requests. Nobody is told. 422 while one is there. Needs crm:write too.', scope: 'servicedesk:write', permission: 'servicedesk.portal.manage', response: self::START, status: 201, tag: 'servicedesk')]
    public function apiAdd(Request $request, DeskStart $start): JsonResponse
    {
        $start->add($this->currentUser($request));

        return $this->apiShow($request, $start)->setStatusCode(201);
    }

    #[ApiOperation(summary: 'Remove the sample. What the company uses or changed of its kinds and its customer stays. Needs crm:write too.', scope: 'servicedesk:write', permission: 'servicedesk.portal.manage', response: self::START, tag: 'servicedesk')]
    public function apiRemove(Request $request, DeskStart $start): JsonResponse
    {
        $kept = $start->remove($this->currentUser($request));

        return response()->json([...$start->for($this->currentUser($request)) ?? [], 'kept' => $kept]);
    }

    private function skipped(Request $request, string $step, DeskStart $start): void
    {
        $request->validate(['skipped' => ['required', 'boolean']]);
        $start->skip($step, $request->boolean('skipped'), $this->currentUser($request));
    }
}
