<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Audit\AuditLog;
use App\Authorization\Permissions;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Contracts\PlanSource;
use Modules\Projects\Contracts\PlanSources;

/**
 * The plan of a project (PRD-GANTT-01, PRD-GANTT-02): work packages,
 * milestones, what other modules bring, and what waits for what. Nothing
 * moves by itself; a dependency that does not hold is marked.
 *
 * "from" and "to" are the days a bar covers: the own days, or those of what
 * is below ("summary").
 *
 * @phpstan-import-type Piece from PlanSource
 *
 * @phpstan-type Item array{key: string, type: string, id: string, parent: string|null, code: string, name: string, start: string|null, end: string|null, done: bool, percent?: int, people: list<string>, href: string|null, editable: bool, from: string|null, to: string|null, summary: bool}
 * @phpstan-type Link array{id: string, from: string, to: string, kind: string, lag: int, late: bool}
 */
final class Plan
{
    public const int MAX_LINKS = 2000;

    public function __construct(
        private readonly PlanSources $sources,
        private readonly Permissions $permissions,
        private readonly AuditLog $audit,
    ) {}

    /**
     * @param  bool  $everything  false: only what belongs to the project itself
     * @return array{items: list<Item>, links: list<Link>, manage: bool}
     */
    public function read(Project $project, User $user, bool $everything = true): array
    {
        $manage = $this->permissions->allows($user, 'projects.wbs.manage', $project->id);
        $pieces = $this->own($project, $manage);
        foreach ($everything ? $this->sources->all() : [] as $source) {
            array_push($pieces, ...$source->pieces($project->id, $user));
        }
        $items = self::spans($pieces);
        $links = [];
        foreach (PlanDependency::query()->where('project_id', $project->id)->orderBy('id')->get() as $link) {
            $a = $items[$link->predecessor] ?? null;
            $b = $items[$link->successor] ?? null;
            if ($a !== null && $b !== null) {
                $links[] = ['id' => $link->id, 'from' => $link->predecessor, 'to' => $link->successor, 'kind' => $link->kind, 'lag' => $link->lag_days, 'late' => self::late($a, $b, $link->kind, $link->lag_days)];
            }
        }

        return ['items' => array_values($items), 'links' => $links, 'manage' => $manage];
    }

    /** New days for an item. A milestone has only its end. */
    public function plan(Project $project, string $type, string $id, ?string $start, ?string $end, User $user): void
    {
        $source = $this->sources->all()[$type] ?? null;
        $item = array_find($this->read($project, $user)['items'], fn (array $i): bool => $i['key'] === "{$type}:{$id}");
        abort_if($item === null, 404);
        abort_unless($item['editable'], 403);
        if ($start !== null && $end !== null && $end < $start) {
            throw ValidationException::withMessages(['end' => __('projects:errors.plan_order')]);
        }
        if ($source !== null) {
            $source->plan($id, $start, $end, $user);

            return;
        }
        if ($type === 'milestone') {
            if ($end === null) {
                throw ValidationException::withMessages(['end' => __('projects:errors.milestone_day')]);
            }
            $this->milestone($project, ['due_date' => $end], $id, $user);

            return;
        }
        DB::transaction(function () use ($id, $start, $end, $user): void {
            $package = WorkPackage::query()->lockForUpdate()->findOrFail($id);
            $package->fill(['start_date' => $start, 'end_date' => $end]);
            $fields = array_keys($package->getDirty());
            if ($fields !== []) {
                $package->save();
                $this->audit->record('projects.work_package.updated', $package, ['fields' => $fields], $user);
            }
        }, 3);
    }

    /** @param array<string, mixed> $values */
    public function milestone(Project $project, array $values, ?string $id, User $user): Milestone
    {
        $milestone = $id === null ? new Milestone(['project_id' => $project->id, 'status' => 'open', 'billing_relevant' => false]) : Milestone::query()->where('project_id', $project->id)->findOrFail($id);
        $milestone->fill($values);

        return DB::transaction(function () use ($milestone, $user): Milestone {
            $milestone->save();
            $this->audit->record('projects.milestone.saved', $milestone, ['name' => $milestone->name, 'due_date' => $milestone->due_date->toDateString(), 'status' => $milestone->status], $user);

            return $milestone;
        });
    }

    public function dropMilestone(Project $project, string $id, User $user): void
    {
        $milestone = Milestone::query()->where('project_id', $project->id)->findOrFail($id);
        DB::transaction(function () use ($project, $milestone, $user): void {
            PlanDependency::query()->where('project_id', $project->id)->where(fn ($q) => $q->where('predecessor', "milestone:{$milestone->id}")->orWhere('successor', "milestone:{$milestone->id}"))->delete();
            $milestone->delete();
            $this->audit->record('projects.milestone.deleted', $milestone, ['name' => $milestone->name], $user);
        });
    }

    /** The second item waits for the first; a link between the two that is there is changed. */
    public function link(Project $project, string $from, string $to, string $kind, int $lag, User $user): PlanDependency
    {
        $refuse = fn (string $why): ValidationException => ValidationException::withMessages(['to' => __("projects:errors.{$why}")]);
        $items = array_column($this->read($project, $user)['items'], null, 'key');
        if (! isset($items[$from], $items[$to])) {
            throw $refuse('plan_item');
        }
        if ($from === $to || self::above($items, $from, $to) || self::above($items, $to, $from)) {
            throw $refuse('plan_within');
        }

        return DB::transaction(function () use ($project, $from, $to, $kind, $lag, $user, $refuse): PlanDependency {
            // One change at a time, or two links could close a circle together.
            Project::query()->lockForUpdate()->findOrFail($project->id);
            $after = [];
            $links = PlanDependency::query()->where('project_id', $project->id)->get();
            foreach ($links as $link) {
                $after[$link->predecessor][] = $link->successor;
            }
            if (self::reaches($after, $to, $from)) {
                throw $refuse('plan_circle');
            }
            if ($links->count() >= self::MAX_LINKS) {
                throw $refuse('plan_many');
            }
            $link = PlanDependency::query()->updateOrCreate(['project_id' => $project->id, 'predecessor' => $from, 'successor' => $to], ['kind' => $kind, 'lag_days' => $lag]);
            $this->audit->record('projects.dependency.saved', $project, ['from' => $from, 'to' => $to, 'kind' => $kind, 'lag_days' => $lag], $user);

            return $link;
        }, 3);
    }

    public function unlink(Project $project, string $id, User $user): void
    {
        $link = PlanDependency::query()->where('project_id', $project->id)->findOrFail($id);
        DB::transaction(function () use ($project, $link, $user): void {
            $link->delete();
            $this->audit->record('projects.dependency.deleted', $project, ['from' => $link->predecessor, 'to' => $link->successor], $user);
        });
    }

    /** @return list<Piece> */
    private function own(Project $project, bool $manage): array
    {
        $packages = WorkPackage::query()->where('project_id', $project->id)->orderBy('path')->get();
        $of = [];
        foreach (WorkPackageAssignee::query()->whereIn('work_package_id', $packages->pluck('id'))->get() as $a) {
            $of[$a->work_package_id][] = $a->user_id;
        }
        /** @var array<string, string> $names */
        $names = User::query()->whereIn('id', [...$packages->pluck('owner_id')->filter()->all(), ...array_merge(...array_values($of))])->pluck('name', 'id')->all();
        $href = route('projects.show', $project->id, false);
        $pieces = [];
        $percent = Progress::of($packages);
        foreach ($packages as $p) {
            $people = array_unique([...($p->owner_id === null ? [] : [$p->owner_id]), ...($of[$p->id] ?? [])]);
            $pieces[] = [
                'key' => "package:{$p->id}", 'type' => 'package', 'id' => $p->id, 'parent' => $p->parent_id === null ? null : "package:{$p->parent_id}", 'code' => $p->wbs_code, 'name' => $p->name,
                'start' => $p->start_date?->toDateString(), 'end' => $p->end_date?->toDateString(), 'done' => $p->status === 'closed', 'percent' => $percent[$p->id],
                'people' => array_values(array_map(fn (string $id): string => $names[$id] ?? '', $people)), 'href' => $href, 'editable' => $manage,
            ];
        }
        foreach (Milestone::query()->where('project_id', $project->id)->orderBy('due_date')->orderBy('id')->get() as $m) {
            $pieces[] = [
                'key' => "milestone:{$m->id}", 'type' => 'milestone', 'id' => $m->id, 'parent' => $m->work_package_id === null ? null : "package:{$m->work_package_id}", 'code' => '', 'name' => $m->name,
                'start' => null, 'end' => $m->due_date->toDateString(), 'done' => $m->status === 'reached', 'people' => [], 'href' => null, 'editable' => $manage,
            ];
        }

        return $pieces;
    }

    /**
     * @param  list<Piece>  $pieces
     * @return array<string, Item> by key
     */
    private static function spans(array $pieces): array
    {
        $known = array_column($pieces, null, 'key');
        $below = [];
        foreach ($pieces as $p) {
            if ($p['parent'] !== null && isset($known[$p['parent']])) {
                $below[$p['parent']][] = $p['key'];
            }
        }
        $items = [];
        foreach ($pieces as $p) {
            $packages = $p['type'] === 'package' ? array_values(array_filter($below[$p['key']] ?? [], fn (string $k): bool => $known[$k]['type'] === 'package')) : [];
            $own = [$p['start'] ?? $p['end'], $p['end'] ?? $p['start']];
            // A package with packages below spans them; anything else has its own days first.
            $span = $packages !== [] ? self::span($packages, $known, $below) : ($own[0] === null ? self::span($below[$p['key']] ?? [], $known, $below) : null);
            $summary = $span !== null && $span[0] !== null;
            $fixed = $summary && $packages !== [];
            $items[$p['key']] = [
                ...$p, 'parent' => $p['parent'] !== null && isset($known[$p['parent']]) ? $p['parent'] : null,
                'start' => $fixed ? $span[0] : $p['start'], 'end' => $fixed ? $span[1] : $p['end'], 'editable' => $p['editable'] && ! $fixed,
                'from' => $summary ? $span[0] : $own[0], 'to' => $summary ? $span[1] : $own[1], 'summary' => $summary,
            ];
        }

        return $items;
    }

    /**
     * The first and the last day of items and everything below them.
     *
     * @param  list<string>  $keys
     * @param  array<string, Piece>  $known
     * @param  array<string, list<string>>  $below
     * @return array{string|null, string|null}
     */
    private static function span(array $keys, array $known, array $below): array
    {
        $days = [];
        // Each item has one parent, so nothing comes twice and there is no circle below a piece that was reached from outside.
        while ($keys !== []) {
            $key = array_pop($keys);
            $piece = $known[$key];
            unset($known[$key]);
            array_push($days, ...array_filter([$piece['start'], $piece['end']], is_string(...)));
            array_push($keys, ...array_filter($below[$key] ?? [], fn (string $k): bool => isset($known[$k])));
        }

        return $days === [] ? [null, null] : [min($days), max($days)];
    }

    /**
     * Whether the second item begins or ends before the first allows it.
     *
     * @param  Item  $a
     * @param  Item  $b
     */
    private static function late(array $a, array $b, string $kind, int $lag): bool
    {
        if ($a['from'] === null || $a['to'] === null || $b['from'] === null || $b['to'] === null) {
            return false;
        }
        $base = CarbonImmutable::parse($kind[0] === 'F' ? $a['to'] : $a['from'], 'UTC');
        // After the end of a day means the next one, except for a milestone: it is reached at the end of its day.
        $least = $base->addDays($lag + ($kind === 'FS' && $b['type'] !== 'milestone' ? 1 : 0))->toDateString();

        return ($kind[1] === 'S' ? $b['from'] : $b['to']) < $least;
    }

    /**
     * Whether the first item is above the second one.
     *
     * @param  array<string, Item>  $items
     */
    private static function above(array $items, string $upper, string $lower): bool
    {
        $at = $items[$lower]['parent'];
        for ($i = 0; $at !== null && $i < 50; $i++) {
            if ($at === $upper) {
                return true;
            }
            $at = $items[$at]['parent'] ?? null;
        }

        return false;
    }

    /** @param array<string, list<string>> $after */
    private static function reaches(array $after, string $from, string $to): bool
    {
        $seen = [];
        $open = [$from];
        while ($open !== []) {
            $at = array_pop($open);
            if ($at === $to) {
                return true;
            }
            if (! isset($seen[$at])) {
                $seen[$at] = true;
                array_push($open, ...($after[$at] ?? []));
            }
        }

        return false;
    }
}
