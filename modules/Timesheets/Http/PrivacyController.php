<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Timesheets\Domain\PrivacyOfPeople;

/** Who sees figures of single people (S-2037): everybody may read it, who manages the settings changes it. */
class PrivacyController extends Controller
{
    private const array STEP = ['type' => 'string', 'enum' => ['own', 'teams', 'people'], 'description' => 'own: everybody sees only the own figures; teams: also groups of enough people, without names; people: single people for those with the right.'];

    private const array PRIVACY = ['type' => 'object', 'required' => ['step', 'least'], 'properties' => ['step' => self::STEP, 'least' => ['type' => 'integer', 'description' => 'The least number of people behind a figure of a group.']]];

    public function __construct(private readonly PrivacyOfPeople $privacy) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Timesheets::Privacy', [...$this->now(), 'canChange' => $this->currentUser($request)->can('core.settings.manage')]);
    }

    public function update(Request $request, Settings $settings): RedirectResponse
    {
        $this->change($request, $settings, $this->currentUser($request));

        return back();
    }

    #[ApiOperation(summary: 'Who sees figures of single people in this company, and how many people a figure of a group needs.', scope: 'timesheets:read', permission: 'timesheets.view', response: self::PRIVACY, tag: 'timesheets')]
    public function show(): JsonResponse
    {
        return response()->json($this->now());
    }

    #[ApiOperation(summary: 'Changes who sees figures of single people; when "step" changes, all people of the company are told once. "least" cannot be lower than 3.', scope: 'core:admin', permission: 'core.settings.manage', response: self::PRIVACY, request: self::PRIVACY, tag: 'timesheets')]
    public function save(Request $request, Settings $settings): JsonResponse
    {
        $this->change($request, $settings, $this->currentUser($request));

        return response()->json($this->now());
    }

    private function change(Request $request, Settings $settings, User $actor): void
    {
        $request->validate(['step' => ['required', 'string'], 'least' => ['required', 'integer']]);
        $settings->save('timesheets', ['people_figures' => $request->input('step'), 'people_least' => $request->input('least')], $actor, only: true);
    }

    /** @return array{step: string, least: int} */
    private function now(): array
    {
        return ['step' => $this->privacy->step(), 'least' => $this->privacy->least()];
    }
}
