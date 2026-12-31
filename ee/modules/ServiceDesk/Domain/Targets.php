<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Contracts\ProjectDirectory;

/**
 * Within what time a company answers and solves (S-1899). A set is for a contract, for a customer or for all; of those
 * that fit a request the most exact one counts, whole: a priority without a target in it has none.
 *
 * @phpstan-type Agreement array{scope: string, number: string|null, hours_id: string, targets: array<string, array{reply: int|null, solve: int|null}>, warn_percent: int, nobody_minutes?: int|null}
 */
final readonly class Targets
{
    public const array SCOPES = ['all', 'company', 'contract'];

    public function __construct(private ProjectDirectory $projects, private TenantContext $tenant, private AuditLog $audit) {}

    /** The contract a package is of, whether it runs or not. */
    public function contractOf(?string $packageId): ?string
    {
        return $packageId === null ? null : $this->projects->contractOf($packageId);
    }

    /**
     * What counts for a request, as it is now. The request keeps it: what is changed later is for new requests.
     *
     * @param  string|null  $packageId  of its task: it says on which contract the request landed
     * @return Agreement|null
     */
    public function agreed(ServiceRequest $request, ?string $packageId): ?array
    {
        $contract = $packageId === null ? null : $this->contract($request, $packageId);
        $scopes = [...($contract === null ? [] : ["contract:{$contract['id']}"]), "company:{$request->company_id}", 'all'];
        $sets = TargetSet::query()->whereIn('scope', $scopes)->get()->keyBy('scope');
        foreach ($scopes as $scope) {
            $set = $sets->get($scope);
            if ($set !== null) {
                return ['scope' => $scope, 'number' => str_starts_with($scope, 'contract:') ? $contract['number'] ?? null : null, 'hours_id' => $set->service_hours_id, 'targets' => $set->targets, 'warn_percent' => $set->warn_percent, 'nobody_minutes' => $set->nobody_minutes];
            }
        }

        return null;
    }

    /**
     * @param  array{scope: string, service_hours_id: string, targets: array<string, array{reply: int|null, solve: int|null}>, warn_percent: int, nobody_minutes: int|null}  $values
     *
     * @throws ValidationException when somebody has set targets for the same already
     */
    public function save(?TargetSet $set, array $values, User $actor): TargetSet
    {
        return DB::transaction(function () use ($set, $values, $actor): TargetSet {
            if ($set === null && TargetSet::query()->where('scope', $values['scope'])->exists()) {
                throw ValidationException::withMessages(['for' => __('servicedesk:errors.targets_for')]);
            }
            $before = $set?->targets;
            $set ??= new TargetSet;
            $set->fill($values)->save();
            $this->audit->record('servicedesk.targets_changed', $set, ['scope' => $set->scope, 'before' => $before, 'after' => $set->targets], $actor);

            return $set;
        });
    }

    public function delete(TargetSet $set, User $actor): void
    {
        DB::transaction(function () use ($set, $actor): void {
            $set->delete();
            $this->audit->record('servicedesk.targets_deleted', $set, ['scope' => $set->scope, 'before' => $set->targets], $actor);
        });
    }

    /** @return array{id: string, number: string}|null the contract of the package, when it was running on the day the request arrived */
    private function contract(ServiceRequest $request, string $packageId): ?array
    {
        $id = $this->contractOf($packageId);
        $contract = $id === null ? null : $this->projects->contracts([$id])[$id] ?? null;
        $day = $request->arrived_at->setTimezone($this->tenant->current()->timezone)->toDateString();

        return $contract !== null && $contract['active'] && ($contract['start_date'] ?? $day) <= $day && ($contract['end_date'] ?? $day) >= $day ? $contract : null;
    }
}
