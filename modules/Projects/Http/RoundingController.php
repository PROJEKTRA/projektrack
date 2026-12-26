<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\Settings\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Domain\Roundings;

/** Rounding and the minimum of billed time for the company and for a client (S-1836). */
class RoundingController extends Controller
{
    private const array COMPANY = ['type' => 'object', 'properties' => [
        'rounding_minutes' => ['type' => 'integer', 'enum' => Roundings::STEPS],
        'minimum_minutes' => ['type' => 'integer', 'minimum' => 0, 'maximum' => Roundings::LONGEST],
    ]];

    private const array CLIENT = ['type' => 'object', 'required' => ['rounding_minutes', 'minimum_minutes'], 'properties' => [
        'rounding_minutes' => ['type' => ['integer', 'null'], 'enum' => [...Roundings::STEPS, null]],
        'minimum_minutes' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => Roundings::LONGEST],
    ]];

    private const array COUNTS = [...self::CLIENT, 'required' => ['rounding_minutes', 'minimum_minutes', 'counts'], 'properties' => [...self::CLIENT['properties'], 'counts' => self::COMPANY]];

    public function __construct(private readonly Roundings $roundings, private readonly Settings $settings, private readonly CompanyDirectory $companies) {}

    public function client(Request $request, string $company): RedirectResponse
    {
        $this->set($request, $company);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('projects:rounding.saved')]);

        return to_route('crm.companies.show', $company);
    }

    #[ApiOperation(summary: 'The rounding of billed time for the whole company (S-1836): the step it is rounded up to and the minimum, both in minutes for what one person books on one day for the same work. The nearest rule counts: contract, else customer, else company, each of the two by itself.', scope: 'projects:read', permission: 'projects.contracts.manage', response: self::COMPANY, tag: 'projects')]
    public function apiShow(): JsonResponse
    {
        return response()->json(self::named($this->roundings->company()));
    }

    #[ApiOperation(summary: 'Set the rounding of billed time for the whole company. What is not sent stays. Approved time keeps the rule it was approved with.', scope: 'core:admin', permission: 'core.settings.manage', response: self::COMPANY, request: self::COMPANY, tag: 'projects', invalid: true)]
    public function apiUpdate(Request $request): JsonResponse
    {
        $input = [];
        foreach (['rounding_minutes', 'minimum_minutes'] as $field) {
            if ($request->has($field)) {
                $input[$field] = $request->input($field);
            }
        }
        $this->settings->save('projects', $input, $this->currentUser($request), true);

        return $this->apiShow();
    }

    #[ApiOperation(summary: 'The rounding of a customer: null where it is as the company. "counts" is what holds for time without a contract that says otherwise.', scope: 'projects:read', permission: 'projects.contracts.manage', response: self::COUNTS, tag: 'projects', notFound: true)]
    public function apiClient(string $company): JsonResponse
    {
        $company = strtolower($company);
        abort_if($this->companies->names([$company]) === [], 404);

        return response()->json([...$this->roundings->own($company), 'counts' => self::named($this->roundings->client($company))]);
    }

    #[ApiOperation(summary: 'Set the rounding of a customer; null for as the company. Contracts that say something of their own and approved time stay as they are.', scope: 'projects:write', permission: 'projects.contracts.manage', response: self::COUNTS, request: self::CLIENT, tag: 'projects', notFound: true, invalid: true)]
    public function apiSetClient(Request $request, string $company): JsonResponse
    {
        $this->set($request, $company);

        return $this->apiClient($company);
    }

    private function set(Request $request, string $company): void
    {
        // As it is kept: a database may find it in capitals too, the rule is looked up as it is written.
        $company = strtolower($company);
        abort_if($this->companies->names([$company]) === [], 404);
        $request->validate([
            'rounding_minutes' => ['present', 'nullable', 'integer', Rule::in(Roundings::STEPS)],
            'minimum_minutes' => ['present', 'nullable', 'integer', 'between:0,'.Roundings::LONGEST],
        ]);
        $minutes = fn (string $field): ?int => $request->filled($field) ? $request->integer($field) : null;
        $this->roundings->setClient($company, $minutes('rounding_minutes'), $minutes('minimum_minutes'), $this->currentUser($request));
    }

    /**
     * @param  array{rounding: int, minimum: int}  $rule
     * @return array{rounding_minutes: int, minimum_minutes: int}
     */
    private static function named(array $rule): array
    {
        return ['rounding_minutes' => $rule['rounding'], 'minimum_minutes' => $rule['minimum']];
    }
}
