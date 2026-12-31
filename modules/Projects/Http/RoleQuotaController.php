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
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\ContractRoleQuota;
use Modules\Projects\Domain\RoleQuotas;

/** The hours planned in a contract, of a job role (S-1841) or of the whole contract (S-1908). */
class RoleQuotaController extends Controller
{
    private const array QUOTA = [
        'job_role_id' => ['type' => ['string', 'null'], 'description' => 'Null: the whole contract, whoever works on it, for a month or a quarter'],
        'period' => ['type' => 'string', 'enum' => ContractRoleQuota::PERIODS, 'description' => 'Calendar month, calendar quarter, or the whole contract'],
        'minutes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 60000000],
    ];

    private const array INPUT = ['type' => 'object', 'required' => ['quotas'], 'properties' => ['quotas' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'object', 'required' => ['job_role_id', 'period', 'minutes'], 'properties' => self::QUOTA]]]];

    private const array NOT_RUNNING = ['type' => ['object', 'null'], 'description' => 'Why the contract offers none of its hours today, whatever is left of them; null while it runs', 'required' => ['why', 'on'], 'properties' => [
        'why' => ['type' => 'string', 'enum' => ['ended', 'closed', 'not_started']], 'on' => ['type' => ['string', 'null'], 'format' => 'date', 'description' => 'Its last or its first day'],
    ]];

    private const array OUTPUT = ['type' => 'object', 'required' => ['quotas', 'not_running'], 'properties' => ['not_running' => self::NOT_RUNNING, 'quotas' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['job_role_id', 'role', 'period', 'from', 'to', 'minutes', 'used_minutes', 'waiting_minutes', 'left_minutes', 'part'], 'properties' => self::QUOTA + [
        'role' => ['type' => 'string'],
        'from' => ['type' => ['string', 'null'], 'format' => 'date', 'description' => 'First day of the period of today; null for the whole contract'],
        'to' => ['type' => ['string', 'null'], 'format' => 'date'],
        'used_minutes' => ['type' => 'integer', 'description' => 'Approved working time before rounding'],
        'waiting_minutes' => ['type' => ['integer', 'null'], 'description' => 'Of a whole contract: booked in the period and not approved yet'],
        'left_minutes' => ['type' => 'integer', 'description' => 'Below 0 when more is used than planned'],
        'part' => ['type' => 'boolean', 'description' => 'The contract starts within this period, which has the full hours all the same'],
    ]]]]];

    public function __construct(private readonly RoleQuotas $quotas) {}

    public function update(Request $request, string $project, string $contract): RedirectResponse
    {
        $this->put($request, $project, $contract);

        return to_route('projects.show', $project);
    }

    #[ApiOperation(summary: 'Hours planned in a contract, of job roles or of everybody: used and left in the month, the quarter or the contract of today. For planning inside the company. Those of job roles only while these are switched on.', scope: 'projects:read', permission: 'projects.budget.view,project', response: self::OUTPUT, tag: 'projects', notFound: true)]
    public function apiShow(string $project, string $contract): JsonResponse
    {
        $row = $this->contract($project, $contract);

        return response()->json(['quotas' => $this->quotas->of([$row])[$row->id], 'not_running' => $this->quotas->notRunning($row)]);
    }

    #[ApiOperation(summary: 'Set all hours planned in a contract; what is not named is removed. Needs projects.budget.view as well. Hours that changed warn again from the first percentage of the contract on.', scope: 'projects:write', permission: 'projects.contracts.manage,project', response: self::OUTPUT, request: self::INPUT, tag: 'projects', notFound: true)]
    public function apiUpdate(Request $request, string $project, string $contract): JsonResponse
    {
        $this->put($request, $project, $contract);

        return $this->apiShow($project, $contract);
    }

    private function put(Request $request, string $project, string $contract): void
    {
        $row = $this->contract($project, $contract);
        /** @var array{quotas: list<array{job_role_id: string|null, period: string, minutes: int|string}>} $input */
        $input = $request->validate([
            'quotas' => ['present', 'array', 'list', 'max:50'],
            'quotas.*' => ['array:job_role_id,period,minutes'],
            'quotas.*.job_role_id' => ['present', 'nullable', 'string', 'size:26'],
            'quotas.*.period' => ['required', 'string', Rule::in(ContractRoleQuota::PERIODS)],
            'quotas.*.minutes' => ['required', 'integer', 'between:1,60000000'],
        ]);
        $this->quotas->put($row, array_map(fn (array $q): array => ['job_role_id' => $q['job_role_id'] === null ? null : strtolower($q['job_role_id']), 'period' => $q['period'], 'minutes' => (int) $q['minutes']], $input['quotas']), $this->currentUser($request));
    }

    private function contract(string $project, string $contract): Contract
    {
        return Contract::query()->where('project_id', strtolower($project))->findOrFail(strtolower($contract));
    }
}
