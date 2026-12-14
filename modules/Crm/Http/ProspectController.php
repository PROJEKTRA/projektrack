<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\Prospects;

/**
 * Keeping or erasing a prospect before its time is over (GS-02).
 */
class ProspectController extends Controller
{
    private const array ANSWER = ['type' => 'object', 'required' => ['ends_on'], 'properties' => ['ends_on' => ['type' => ['string', 'null'], 'format' => 'date']]];

    public function keep(Request $request, string $company, Prospects $prospects): RedirectResponse
    {
        $prospects->keep(Company::query()->findOrFail($company), $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('crm:saved')]);

        return to_route('crm.companies.show', $company);
    }

    public function destroy(Request $request, string $company, Prospects $prospects): RedirectResponse
    {
        $this->mayErase($request);
        $prospects->erase(Company::query()->findOrFail($company), $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('crm:saved')]);

        return to_route('crm.companies.show', $company);
    }

    #[ApiOperation(summary: 'Keep the data of a prospect for another retention period.', scope: 'crm:write', permission: 'crm.manage', response: self::ANSWER, tag: 'crm')]
    public function apiKeep(Request $request, string $company, Prospects $prospects): JsonResponse
    {
        $model = Company::query()->findOrFail($company);
        $prospects->keep($model, $this->currentUser($request));

        return response()->json(['ends_on' => $prospects->endsOn($model)?->toDateString()]);
    }

    #[ApiOperation(summary: 'Erase contacts, addresses, tax data and name of a prospect. Refused while a quote, project or invoice needs them.', scope: 'crm:write', permission: 'crm.manage', response: self::ANSWER, tag: 'crm')]
    public function apiDestroy(Request $request, string $company, Prospects $prospects): JsonResponse
    {
        $this->mayErase($request);
        $prospects->erase(Company::query()->findOrFail($company), $this->currentUser($request));

        return response()->json(['ends_on' => null]);
    }

    /** Erasing removes contacts and tax data, so it needs those rights too. */
    private function mayErase(Request $request): void
    {
        $user = $this->currentUser($request);
        abort_unless($user->can('crm.contacts.manage') && $user->can('crm.tax_profile.manage'), 403);
    }
}
