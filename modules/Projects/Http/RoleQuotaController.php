<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Projects\Contracts\JobRoleCatalog;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\ContractRoleQuota;
use Modules\Projects\Domain\RoleQuotas;

/** The hours of job roles in a contract (S-1841). */
class RoleQuotaController extends Controller
{
    private const array QUOTA = [
        'job_role_id' => ['type' => 'string'],
        'period' => ['type' => 'string', 'enum' => ContractRoleQuota::PERIODS, 'description' => 'Calendar month, calendar quarter, or the whole contract'],
        'minutes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 60000000],
    ];

    private const array INPUT = ['type' => 'object', 'required' => ['quotas'], 'properties' => ['quotas' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'object', 'required' => ['job_role_id', 'period', 'minutes'], 'properties' => self::QUOTA]]]];

    private const array OUTPUT = ['type' => 'object', 'required' => ['quotas'], 'properties' => ['quotas' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['job_role_id', 'role', 'period', 'from', 'to', 'minutes', 'used_minutes', 'left_minutes', 'part'], 'properties' => self::QUOTA + [
        'role' => ['type' => 'string'],
        'from' => ['type' => ['string', 'null'], 'format' => 'date', 'description' => 'First day of the period of today; null for the whole contract'],
        'to' => ['type' => ['string', 'null'], 'format' => 'date'],
        'used_minutes' => ['type' => 'integer', 'description' => 'Approved working time before rounding'],
        'left_minutes' => ['type' => 'integer', 'description' => 'Below 0 when more is used than planned'],
        'part' => ['type' => 'boolean', 'description' => 'The contract starts within this period, which has the full hours all the same'],
    ]]]]];

    public function __construct(private readonly RoleQuotas $quotas) {}

    public function update(Request $request, string $project, string $contract): RedirectResponse
    {
        $this->put($request, $project, $contract);

        return to_route('projects.show', $project);
    }

    #[ApiOperation(summary: 'Hours of job roles in a contract: planned, used and left in the month, the quarter or the contract of today. For planning inside the company. Not found while job roles are switched off.', scope: 'projects:read', permission: 'projects.budget.view,project', response: self::OUTPUT, tag: 'projects', notFound: true)]
    public function apiShow(string $project, string $contract): JsonResponse
    {
        $row = $this->contract($project, $contract);

        return response()->json(['quotas' => $this->quotas->of([$row])[$row->id]]);
    }

    #[ApiOperation(summary: 'Set all hours of job roles in a contract; what is not named is removed. Needs projects.budget.view as well. Hours that changed warn again from the first percentage of the contract on.', scope: 'projects:write', permission: 'projects.contracts.manage,project', response: self::OUTPUT, request: self::INPUT, tag: 'projects', notFound: true)]
    public function apiUpdate(Request $request, string $project, string $contract): JsonResponse
    {
        $this->put($request, $project, $contract);

        return $this->apiShow($project, $contract);
    }

    private function put(Request $request, string $project, string $contract): void
    {
        $row = $this->contract($project, $contract);
        /** @var array{quotas: list<array{job_role_id: string, period: string, minutes: int|string}>} $input */
        $input = $request->validate([
            'quotas' => ['present', 'array', 'list', 'max:50'],
            'quotas.*' => ['array:job_role_id,period,minutes'],
            'quotas.*.job_role_id' => ['required', 'string', 'size:26'],
            'quotas.*.period' => ['required', 'string', Rule::in(ContractRoleQuota::PERIODS)],
            'quotas.*.minutes' => ['required', 'integer', 'between:1,60000000'],
        ]);
        $this->quotas->put($row, array_map(fn (array $q): array => ['job_role_id' => strtolower($q['job_role_id']), 'period' => $q['period'], 'minutes' => (int) $q['minutes']], $input['quotas']), $this->currentUser($request));
    }

    private function contract(string $project, string $contract): Contract
    {
        abort_unless(app(JobRoleCatalog::class)->enabled(), 404);

        return Contract::query()->where('project_id', strtolower($project))->findOrFail(strtolower($contract));
    }
}
