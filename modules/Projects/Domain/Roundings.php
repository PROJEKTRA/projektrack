<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Support\Facades\DB;
use Modules\Crm\Contracts\ClientRoundings;

/**
 * The rounding and the minimum of billed time (PRD-TIME-08, S-1836). Each of the two comes from the
 * nearest level that says something: contract, client, company.
 *
 * @phpstan-type Rule array{rounding: int, minimum: int}
 */
final class Roundings implements ClientRoundings
{
    /** The steps to choose from, in minutes. */
    public const array STEPS = [1, 5, 6, 10, 15, 30, 60];

    /** The longest minimum, in minutes. */
    public const int LONGEST = 480;

    public function __construct(private readonly Settings $settings, private readonly AuditLog $audit) {}

    /** @return Rule */
    public function company(): array
    {
        $rounding = $this->settings->get('projects.rounding_minutes');
        $minimum = $this->settings->get('projects.minimum_minutes');

        return ['rounding' => is_int($rounding) ? $rounding : 1, 'minimum' => is_int($minimum) ? $minimum : 0];
    }

    /** @return Rule what counts for a client without a contract that says otherwise */
    public function client(string $companyId): array
    {
        return self::nearest([ClientRounding::query()->where('company_id', $companyId)->first()], $this->company());
    }

    /**
     * @param  list<array{project: string, contract: string|null}>  $of
     * @return list<Rule> in the same order
     */
    public function counting(array $of): array
    {
        $contracts = Contract::query()->whereIn('id', array_unique(array_filter(array_column($of, 'contract'))))->get(['id', 'tenant_id', 'rounding_minutes', 'minimum_minutes'])->keyBy('id');
        // A contract that says both needs no client.
        $open = array_filter($of, fn (array $o): bool => $o['contract'] === null || $contracts->get($o['contract'])?->rounding_minutes === null || $contracts->get($o['contract'])->minimum_minutes === null);
        $projects = Project::query()->whereIn('id', array_unique(array_column($open, 'project')))->get(['id', 'tenant_id', 'company_id'])->keyBy('id');
        $clients = ClientRounding::query()->whereIn('company_id', $projects->pluck('company_id')->unique())->get()->keyBy('company_id');
        $company = $this->company();

        return array_map(fn (array $o): array => self::nearest([$contracts->get($o['contract'] ?? ''), $clients->get($projects->get($o['project'])->company_id ?? '')], $company), $of);
    }

    public function of(string $companyId, User $user): ?array
    {
        if (! $user->can('projects.contracts.manage')) {
            return null;
        }

        return [...$this->own($companyId), 'company' => $this->company(), 'steps' => self::STEPS, 'url' => route('projects.rounding.client', $companyId, absolute: false)];
    }

    /** @return array{rounding_minutes: int|null, minimum_minutes: int|null} what the client itself says */
    public function own(string $companyId): array
    {
        $row = ClientRounding::query()->where('company_id', $companyId)->first();

        return ['rounding_minutes' => $row?->rounding_minutes, 'minimum_minutes' => $row?->minimum_minutes];
    }

    /** Approved time keeps the rule it was approved with; the rule counts for what is approved from now on. */
    public function setClient(string $companyId, ?int $rounding, ?int $minimum, User $actor): void
    {
        DB::transaction(function () use ($companyId, $rounding, $minimum, $actor): void {
            $before = $this->own($companyId);
            $after = ['rounding_minutes' => $rounding, 'minimum_minutes' => $minimum];
            $changes = [];
            foreach ($after as $field => $value) {
                if ($before[$field] !== $value) {
                    $changes[$field] = ['from' => $before[$field], 'to' => $value];
                }
            }
            if ($changes === []) {
                return;
            }
            $rounding === null && $minimum === null
                ? ClientRounding::query()->where('company_id', $companyId)->delete()
                : ClientRounding::query()->updateOrCreate(['company_id' => $companyId], $after);
            $this->audit->record('projects.rounding.changed', null, ['company_id' => $companyId, 'changes' => $changes], $actor);
        });
    }

    /**
     * @param  list<Contract|ClientRounding|null>  $levels  the nearest first
     * @param  Rule  $company
     * @return Rule
     */
    private static function nearest(array $levels, array $company): array
    {
        foreach (array_reverse($levels) as $level) {
            $company = ['rounding' => $level->rounding_minutes ?? $company['rounding'], 'minimum' => $level->minimum_minutes ?? $company['minimum']];
        }

        return $company;
    }
}
