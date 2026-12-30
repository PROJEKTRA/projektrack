<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Models\ApiToken;
use App\Models\User;
use App\Tenancy\TenantContext;
use Modules\Projects\Contracts\ContractHours;

final readonly class HoursOfContract implements ContractHours
{
    public function __construct(private RoleQuotas $quotas, private Budgets $budgets, private TenantContext $tenant) {}

    public function of(string $contractId, User $user): ?array
    {
        $contract = Contract::query()->find($contractId);
        $rows = $contract === null ? [] : array_values(array_filter($this->quotas->of([$contract])[$contract->id], fn (array $q): bool => $q['job_role_id'] === null));
        if ($contract === null || $rows === []) {
            return null;
        }
        $today = now($this->tenant->current()->timezone)->toDateString();
        [$start, $end] = [$contract->start_date?->toDateString(), $contract->end_date?->toDateString()];
        $not = match (true) {
            $end !== null && $end < $today => ['why' => 'ended', 'on' => $end],
            $contract->status !== 'active' => ['why' => 'closed', 'on' => null],
            $start !== null && $start > $today => ['why' => 'not_started', 'on' => $start],
            default => null,
        };
        if ($not !== null) {
            // It offers no hours, as its targets count for no new request.
            return ['contract' => $contract->number, 'not_running' => $not, 'periods' => null, 'ask' => null];
        }
        $leads = $this->budgets->leads($contract->project_id);
        // Who leads the project is warned of these hours, and reads them. A token made for requests does not read budgets.
        if ((in_array($user->id, $leads, true) || $user->can('projects.budget.view', Project::query()->findOrFail($contract->project_id))) && (! $user->currentAccessToken() instanceof ApiToken || $user->tokenCan('projects:read'))) {
            return ['contract' => $contract->number, 'not_running' => null, 'periods' => array_map(fn (array $q): array => [
                'period' => $q['period'], 'from' => $q['from'], 'to' => $q['to'], 'minutes' => $q['minutes'], 'used_minutes' => $q['used_minutes'], 'waiting_minutes' => $q['waiting_minutes'], 'left_minutes' => $q['left_minutes'], 'part' => $q['part'],
            ], $rows), 'ask' => null];
        }

        return array_any($rows, fn (array $q): bool => $q['left_minutes'] <= 0)
            ? ['contract' => $contract->number, 'not_running' => null, 'periods' => null, 'ask' => User::query()->whereIn('id', $leads)->whereNull('deactivated_at')->orderBy('name')->pluck('name')->implode(', ')]
            : null;
    }
}
