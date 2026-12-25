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
 * Only the entries of nine actions (the creation and change of a project, a
 * contract and a work package, the change of own fields of a project, and the
 * paste and the undo of a paste of work packages, BL-102) and only the field
 * names, the numbers and the codes are
 * passed on, never the rest of an entry. The entries of a work package that an
 * undo removed stay in the list, with the code it was created with. A field the
 * reader may not read, and one not known here, is returned as null, never by its
 * name.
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
        'projects.work_package.pasted' => ['project', 'pasted'],
        'projects.work_package.paste_undone' => ['project', 'paste_undone'],
        'projects.project.fields_changed' => ['project', 'fields_changed'],
    ];

    /** The fields of these objects that may be named; any other name is returned as null. */
    public const array FIELDS = [
        'name', 'company_id', 'status', 'billing_model', 'start_date', 'end_date', 'budget_minutes', 'budget_minor', 'currency', 'amber_percent',
        'number', 'contract_type', 'rounding_minutes', 'minimum_minutes',
        'planned_minutes', 'planned_cost_minor', 'percent_complete', 'billable', 'service_category', 'contract_id', 'owner_id', 'assignee_ids', 'role_ids',
    ];

    public function __construct(private readonly FieldGate $gate, private readonly Figures $figures, private readonly ProjectFields $own) {}

    /** @return LengthAwarePaginator<int, Row> */
    public function page(Project $project, User $user): LengthAwarePaginator
    {
        $page = $this->query($project)->whereNotIn('seq', $this->hidden($project, $user))->paginate(self::PER_PAGE)->withQueryString();
        $entries = $page->getCollection();
        $actors = [];
        foreach (User::query()->whereIn('id', $entries->pluck('actor_id')->filter()->unique()->values())->get(['id', 'name']) as $actor) {
            $actors[$actor->id] = $actor->name;
        }
        $objects = $this->labels($project, array_values($entries->pluck('subject_id')->filter()->unique()->all()));
        $cost = $this->figures->sees($user, $project->id)['cost'];

        // An own field is named as the reader may see it now; one removed is not.
        $own = $this->names($user, $project);

        return $page->through(function (AuditEntry $entry) use ($project, $user, $actors, $objects, $cost, $own): array {
            [$type, $action] = self::ACTIONS[$entry->action];
            $context = json_decode($entry->context, true);
            $fields = is_array($context) && is_array($context['fields'] ?? null) ? $context['fields'] : [];

            return [
                'seq' => $entry->seq,
                'occurred_at' => CarbonImmutable::parse($entry->occurred_at, 'UTC')->toIso8601ZuluString(),
                'actor' => ['type' => $entry->actor_type, 'id' => $entry->actor_id, 'name' => $entry->actor_id !== null ? ($actors[$entry->actor_id] ?? null) : null],
                'action' => $action,
                'object' => ['type' => $type, 'id' => (string) $entry->subject_id, 'label' => $objects[$type][(string) $entry->subject_id] ?? $this->recorded($type, $entry)],
                'fields' => $action === 'fields_changed' ? $this->ownFields($entry, $own, $user->can('projects.budget.view', $project))
                    : array_values(array_map(fn (mixed $field): ?string => $this->readable($field, $type, $project, $user, $cost), $fields)),
            ];
        });
    }

    /** @return array<string, string> the own fields the reader may see, by id */
    private function names(User $user, Project $project): array
    {
        $names = [];
        foreach ($this->own->visible($user, $project) as $field) {
            $names[$field->id] = $field->name;
        }

        return $names;
    }

    /**
     * The own fields an entry is about. For whoever may not see restricted ones a field they do not see is
     * left out: it may be restricted, or have been when it was removed or renamed (S-1797).
     *
     * @param  array<string, string>  $own  the fields the reader sees, by id
     * @return list<string|null>
     */
    private function ownFields(AuditEntry $entry, array $own, bool $all): array
    {
        $context = $entry->contextData();
        // Entries of releases before 0.25 have names only.
        $named = fn (mixed $name): ?string => is_string($name) && in_array($name, $own, true) ? $name : null;
        $fields = is_array($context['field_ids'] ?? null) ? array_map(fn (mixed $id): ?string => is_string($id) ? $own[$id] ?? null : null, $context['field_ids'])
            : array_map($named, is_array($context['fields'] ?? null) ? $context['fields'] : []);

        return array_values($all ? $fields : array_filter($fields, is_string(...)));
    }

    /** @return list<int> numbers of the entries that would tell the reader only that there is a field they may not see */
    private function hidden(Project $project, User $user): array
    {
        if ($user->can('projects.budget.view', $project)) {
            return [];
        }
        $own = $this->names($user, $project);
        $hidden = [];
        foreach (AuditEntry::query()->where('action', 'projects.project.fields_changed')->where('subject_type', 'projects')->where('subject_id', $project->id)->get() as $entry) {
            if ($this->ownFields($entry, $own, false) === []) {
                $hidden[] = $entry->seq;
            }
        }

        return $hidden;
    }

    /** The name of a field, or null when the user may not read it. */
    private function readable(mixed $field, string $type, Project $project, User $user, bool $cost): ?string
    {
        if (! is_string($field) || ! in_array($field, self::FIELDS, true)) {
            return null;
        }
        $allowed = match ($field) {
            'budget_minor', 'budget_minutes' => $user->can('projects.budget.view', $project),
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
        $removed = $this->removed($project);

        return AuditEntry::query()
            ->whereIn('action', array_keys(self::ACTIONS))
            ->where(function (Builder $q) use ($of, $project, $removed): void {
                $q->where(fn (Builder $w) => $of($w, 'projects', [$project->id]))
                    ->orWhere(fn (Builder $w) => $of($w, 'contracts', Contract::query()->where('project_id', $project->id)->select('id')))
                    ->orWhere(fn (Builder $w) => $of($w, 'work_packages', WorkPackage::query()->where('project_id', $project->id)->select('id')));
                // The packages that an undo removed no longer belong to the project in the database.
                foreach (array_chunk($removed, 500) as $chunk) {
                    $q->orWhere(fn (Builder $w) => $of($w, 'work_packages', $chunk));
                }
            })
            ->orderByDesc('seq');
    }

    /**
     * The ids of the work packages that undone pastes of this project removed, as
     * the undo recorded them on the project.
     *
     * @return list<string>
     */
    private function removed(Project $project): array
    {
        $ids = [];
        foreach (AuditEntry::query()->where('action', 'projects.work_package.paste_undone')->where('subject_type', 'projects')->where('subject_id', $project->id)->get() as $entry) {
            $recorded = $entry->contextData()['ids'] ?? [];
            foreach (is_array($recorded) ? $recorded : [] as $id) {
                if (is_string($id)) {
                    $ids[] = $id;
                }
            }
        }

        return $ids;
    }

    /** The code a removed work package was created with, from its entry; nothing for any other kind of object. */
    private function recorded(string $type, AuditEntry $entry): ?string
    {
        $code = $type === 'work_package' ? ($entry->contextData()['code'] ?? null) : null;

        return is_string($code) && preg_match('/^[0-9]+(\.[0-9]+)*$/', $code) === 1 ? $code : null;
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
