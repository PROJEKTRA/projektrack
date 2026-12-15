<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Authorization\FieldGate;
use App\Models\AuditEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Who changed a project, one of its contracts or one of its work packages
 * (BL-056), read from the audit log, newest first. The log keeps which fields
 * a change touched, not their old and new values (it holds identifiers and
 * field names only), so that is what is shown.
 *
 * Only the entries of six actions and only the field names, the numbers and
 * the codes are passed on, never the rest of an entry. A field the reader may
 * not read, and one not known here, is returned as null, never by its name.
 *
 * @phpstan-type Row array{seq: int, occurred_at: string, actor: array{type: string, id: string|null, name: string|null}, action: string, object: array{type: string, id: string, label: string|null}, fields: list<string|null>}
 */
final class History
{
    public const int PER_PAGE = 50;

    /** Audit action to what happened to which kind of object. */
    private const array ACTIONS = [
        'projects.project.created' => ['project', 'created'],
        'projects.project.updated' => ['project', 'updated'],
        'projects.contract.created' => ['contract', 'created'],
        'projects.contract.updated' => ['contract', 'updated'],
        'projects.work_package.created' => ['work_package', 'created'],
        'projects.work_package.updated' => ['work_package', 'updated'],
    ];

    /** The fields of these objects that may be named; any other name is returned as null. */
    public const array FIELDS = [
        'name', 'company_id', 'status', 'billing_model', 'start_date', 'end_date', 'budget_minutes', 'budget_minor', 'currency', 'amber_percent',
        'number', 'contract_type', 'rounding_minutes', 'minimum_minutes',
        'planned_minutes', 'planned_cost_minor', 'percent_complete', 'billable', 'service_category', 'contract_id', 'owner_id', 'assignee_ids',
    ];

    public function __construct(private readonly FieldGate $gate, private readonly Figures $figures) {}

    /** @return LengthAwarePaginator<int, Row> */
    public function page(Project $project, User $user): LengthAwarePaginator
    {
        $page = $this->query($project)->paginate(self::PER_PAGE)->withQueryString();
        $entries = $page->getCollection();
        $actors = [];
        foreach (User::query()->whereIn('id', $entries->pluck('actor_id')->filter()->unique()->values())->get(['id', 'name']) as $actor) {
            $actors[$actor->id] = $actor->name;
        }
        $objects = $this->labels($project, array_values($entries->pluck('subject_id')->filter()->unique()->all()));
        $cost = $this->figures->sees($user, $project->id)['cost'];

        return $page->through(function (AuditEntry $entry) use ($project, $user, $actors, $objects, $cost): array {
            [$type, $action] = self::ACTIONS[$entry->action];
            $context = json_decode($entry->context, true);
            $fields = is_array($context) && is_array($context['fields'] ?? null) ? $context['fields'] : [];

            return [
                'seq' => $entry->seq,
                'occurred_at' => CarbonImmutable::parse($entry->occurred_at, 'UTC')->toIso8601ZuluString(),
                'actor' => ['type' => $entry->actor_type, 'id' => $entry->actor_id, 'name' => $entry->actor_id !== null ? ($actors[$entry->actor_id] ?? null) : null],
                'action' => $action,
                'object' => ['type' => $type, 'id' => (string) $entry->subject_id, 'label' => $objects[$type][(string) $entry->subject_id] ?? null],
                'fields' => array_values(array_map(fn (mixed $field): ?string => $this->readable($field, $type, $project, $user, $cost), $fields)),
            ];
        });
    }

    /** The name of a field, or null when the user may not read it. */
    private function readable(mixed $field, string $type, Project $project, User $user, bool $cost): ?string
    {
        if (! is_string($field) || ! in_array($field, self::FIELDS, true)) {
            return null;
        }
        $allowed = match ($field) {
            'budget_minor' => $user->can('projects.budget.view', $project),
            'planned_cost_minor' => $cost,
            default => true,
        };
        $table = match ($type) {
            'project' => 'projects',
            'contract' => 'contracts',
            default => 'work_packages',
        };

        return $allowed && $this->gate->canRead($user, $table, $field, $project->id) ? $field : null;
    }

    /** @return Builder<AuditEntry> */
    private function query(Project $project): Builder
    {
        $of = fn (Builder $q, string $table, mixed $ids): Builder => $q->where('subject_type', $table)->whereIn('subject_id', $ids);

        return AuditEntry::query()
            ->whereIn('action', array_keys(self::ACTIONS))
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $w) => $of($w, 'projects', [$project->id]))
                ->orWhere(fn (Builder $w) => $of($w, 'contracts', Contract::query()->where('project_id', $project->id)->select('id')))
                ->orWhere(fn (Builder $w) => $of($w, 'work_packages', WorkPackage::query()->where('project_id', $project->id)->select('id'))))
            ->orderByDesc('seq');
    }

    /**
     * What to call the objects of the project: its number, the number of a
     * contract, the code and name of a work package.
     *
     * @param  list<mixed>  $ids  of the entries on the page
     * @return array{project: array<string, string>, contract: array<string, string>, work_package: array<string, string>}
     */
    private function labels(Project $project, array $ids): array
    {
        return [
            'project' => [$project->id => $project->number],
            'contract' => Contract::query()->where('project_id', $project->id)->whereIn('id', $ids)->get(['id', 'number'])->mapWithKeys(fn (Contract $c): array => [$c->id => $c->number])->all(),
            'work_package' => WorkPackage::query()->where('project_id', $project->id)->whereIn('id', $ids)->get(['id', 'wbs_code', 'name'])
                ->mapWithKeys(fn (WorkPackage $p): array => [$p->id => "{$p->wbs_code} {$p->name}"])->all(),
        ];
    }
}
