<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Support\Lists;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Work\Contracts\Figures;
use Modules\Work\Contracts\ProductTasks;

/**
 * Initiatives of a product and what is in them (S-2063). The caller checks the permissions for the product; whether a
 * person may open a task is asked here.
 *
 * @phpstan-import-type Shown from Progress
 *
 * @phpstan-type Values array{goal_id: string|null, title: string, description: string|null, responsible_id: string|null, state: string, starts_on: string|null, ends_on: string|null, horizon: string}
 * @phpstan-type Row array{id: string, product: array{id: string, name: string, color: string}, horizon: string, position: int, hint: string|null, goal: array{id: string, name: string}|null, title: string, description: string|null, state: string, starts_on: string|null, ends_on: string|null, responsible: array{id: string, name: string}|null, projects: list<array{id: string, name: string}>, progress: Shown, over: bool}
 */
final class Initiatives
{
    /** How long a deleted one can be brought back, as a deleted task. */
    public const int KEEP_DELETED_DAYS = 90;

    /** What begins within these days is no longer "later", and what begins after them is not "now". */
    private const int SOON_DAYS = 30;

    /** What one initiative holds at most. */
    private const int MOST = 500;

    /** What of an entry people outside can read on a shared roadmap. */
    private const array OUTSIDE = ['title', 'goal_id', 'state', 'starts_on', 'ends_on', 'horizon'];

    private const array NOTED = ['title', 'goal_id', 'description', 'responsible_id', 'state', 'starts_on', 'ends_on', 'horizon'];

    public function __construct(private readonly Access $access, private readonly History $history, private readonly AuditLog $audit, private readonly ProductTasks $tasks, private readonly Figures $figures, private readonly Progress $progress) {}

    public function find(Product $product, string $id): Initiative
    {
        return Initiative::query()->where('product_id', $product->id)->findOrFail($id);
    }

    /** @param Values $values */
    public function save(Product $product, ?Initiative $initiative, array $values, User $actor): Initiative
    {
        $this->access->mustBeActive($values['responsible_id'], $initiative?->responsible_id);
        if ($values['goal_id'] !== null && Goal::query()->where('product_id', $product->id)->whereKey($values['goal_id'])->doesntExist()) {
            $this->refuse('goal_id', 'goal');
        }

        return DB::transaction(function () use ($product, $initiative, $values, $actor): Initiative {
            $made = $initiative === null;
            $initiative ??= new Initiative(['product_id' => $product->id]);
            $initiative->fill($values);
            if ($initiative->outside && $initiative->isDirty(self::OUTSIDE)) {
                $this->access->keepOutside($actor);
            }
            if ($initiative->isDirty('horizon')) {
                $initiative->position = self::last($initiative->horizon) + 1;
            }
            $this->history->save('initiative', $initiative, self::NOTED, $actor);
            if ($made) {
                $this->audit->record('product.initiative_created', $initiative, ['title' => $initiative->title, 'product' => $product->key], $actor);
            }

            return $initiative;
        });
    }

    /**
     * Puts it into another column, to another place in the column, or on other days.
     *
     * @param  array{horizon?: string, starts_on?: string|null, ends_on?: string|null}  $values
     * @param  string|null  $before  the initiative it stands before; null for the end of the column
     */
    public function place(Product $product, Initiative $initiative, array $values, ?string $before, User $actor): void
    {
        DB::transaction(function () use ($product, $initiative, $values, $before, $actor): void {
            // One after the other: two people at the board do not give one place twice.
            Product::query()->orderBy('id')->lockForUpdate()->get(['id']);
            $initiative = $this->find($product, $initiative->id)->fill($values);
            if ($initiative->outside) {
                $this->access->keepOutside($actor);
            }
            if ($initiative->starts_on !== null && $initiative->ends_on !== null && $initiative->ends_on->lessThan($initiative->starts_on)) {
                $this->refuse('ends_on', 'end_before_start');
            }
            $this->history->save('initiative', $initiative, self::NOTED, $actor);
            if (! isset($values['horizon'])) {
                return;
            }
            $column = Lists::strings(Initiative::query()->where('horizon', $initiative->horizon)->whereKeyNot($initiative->id)->orderBy('position')->orderBy('id')->pluck('id'));
            $at = $before === null ? false : array_search($before, $column, true);
            array_splice($column, $at === false ? count($column) : $at, 0, [$initiative->id]);
            $positions = Initiative::query()->whereIn('id', $column)->pluck('position', 'id');
            foreach ($column as $n => $id) {
                if ($positions[$id] !== $n + 1) {
                    Initiative::query()->whereKey($id)->toBase()->update(['position' => $n + 1]);
                }
            }
        }, 3);
    }

    private static function last(string $horizon): int
    {
        $last = Initiative::query()->where('horizon', $horizon)->max('position');

        return is_numeric($last) ? (int) $last : 0;
    }

    /** What the days say against the column, which is set by hand: "begins" or "ended"; null when they agree. */
    private static function hint(Initiative $i, string $today): ?string
    {
        $start = $i->starts_on?->toDateString();
        $soon = Carbon::parse($today)->addDays(self::SOON_DAYS)->toDateString();
        if (in_array($i->state, ['done', 'dropped'], true)) {
            return null;
        }
        if ($i->ends_on !== null && $i->ends_on->toDateString() < $today) {
            return 'ended';
        }

        return $start !== null && match ($i->horizon) {
            'now' => $start > $soon,
            'next' => $start <= $today,
            default => $start <= $soon,
        } ? 'begins' : null;
    }

    /**
     * Puts epics and tasks in and takes others out.
     *
     * @param  list<string>  $add
     * @param  list<string>  $remove
     * @param  bool  $move  what is in another initiative leaves it
     */
    public function put(Product $product, Initiative $initiative, array $add, array $remove, bool $move, User $actor): void
    {
        DB::transaction(function () use ($product, $initiative, $add, $remove, $move, $actor): void {
            // One at a time in a product: a task is in one initiative at most, itself or through its epic.
            Product::query()->lockForUpdate()->findOrFail($product->id);
            $add = array_values(array_unique($add));
            $rows = $this->tasks->rows($add, $actor);
            // The same answer for a task one may not open and for one that is not there.
            if (count($rows) !== count($add) || array_any($rows, fn (array $t): bool => $t['level'] < 0)) {
                $this->refuse('items', 'task_unknown');
            }
            // Epics first: a task of one of them is then refused in every order.
            uasort($rows, fn (array $a, array $b): int => $b['level'] <=> $a['level']);
            $projects = Lists::strings($product->projects()->pluck('project_id'));
            $removed = InitiativeItem::query()->where('initiative_id', $initiative->id)->whereIn('issue_id', array_keys($this->tasks->rows($remove, $actor)))->get();
            foreach ($removed as $item) {
                $this->history->note('initiative', $initiative, 'item', $item->issue_id, null, $actor);
                $item->delete();
            }
            foreach ($rows as $id => $task) {
                if (! in_array($task['project_id'], $projects, true)) {
                    $this->refuse('items', 'task_foreign', ['key' => $task['key'], 'project' => $task['project'], 'product' => $product->name]);
                }
                $this->add($initiative, $id, $task, $move, $actor);
            }
            if (InitiativeItem::query()->where('initiative_id', $initiative->id)->count() > self::MOST) {
                $this->refuse('items', 'too_many', ['limit' => self::MOST]);
            }
        }, 3);
    }

    /** @param array{key: string, project_id: string, parent_id: string|null, level: int} $task */
    private function add(Initiative $initiative, string $id, array $task, bool $move, User $actor): void
    {
        $now = self::holding([$id])[$id] ?? null;
        if ($now?->initiative_id === $initiative->id) {
            return;
        }
        if ($task['parent_id'] !== null && isset(self::holding([$task['parent_id']])[$task['parent_id']])) {
            $this->refuse('items', 'through_epic', ['key' => $task['key']]);
        }
        // Tasks of the epic that stand alone: here they are in through the epic from now on, elsewhere they would count twice.
        $parts = $task['level'] === 1 ? self::holding(array_map(strval(...), array_keys($this->tasks->under([$id])))) : [];
        foreach ($parts as $part) {
            if ($part->initiative_id !== $initiative->id && ! $move) {
                $this->refuse('move', 'part_elsewhere', ['key' => $task['key']]);
            }
            $part->delete();
        }
        if ($now !== null) {
            if (! $move) {
                $this->refuse('move', 'item_elsewhere', ['key' => $task['key'], 'initiative' => Initiative::query()->find($now->initiative_id)->title ?? '']);
            }
            $this->history->note('initiative', Initiative::query()->findOrFail($now->initiative_id), 'item', $id, null, $actor);
            $now->delete();
        }
        // One that was deleted with its initiative makes room.
        InitiativeItem::query()->where('issue_id', $id)->delete();
        InitiativeItem::query()->create(['initiative_id' => $initiative->id, 'issue_id' => $id, 'project_id' => $task['project_id']]);
        $this->history->note('initiative', $initiative, 'item', null, $id, $actor);
    }

    /**
     * What holds tasks now; an initiative that was deleted holds nothing.
     *
     * @param  list<string>  $issueIds
     * @return array<string, InitiativeItem> by task
     */
    private static function holding(array $issueIds): array
    {
        $held = [];
        foreach (array_chunk($issueIds, 1000) as $ids) {
            foreach (InitiativeItem::query()->whereIn('issue_id', $ids)->whereIn('initiative_id', Initiative::query()->select('id'))->get() as $item) {
                $held[$item->issue_id] = $item;
            }
        }

        return $held;
    }

    /** A task got an epic, or came back: where an initiative holds its epic, it is in through the epic and not once more itself. */
    public function follow(string $taskId, ?User $actor): void
    {
        $epic = $this->tasks->parent($taskId);
        if ($epic === null || self::holding([$epic]) === []) {
            return;
        }
        foreach (InitiativeItem::query()->where('issue_id', $taskId)->get() as $item) {
            $initiative = Initiative::query()->find($item->initiative_id);
            if ($initiative !== null) {
                $this->history->note('initiative', $initiative, 'item', $taskId, null, $actor);
            }
            $item->delete();
        }
    }

    /** Its epics and tasks stay; it can be brought back for 90 days. */
    public function delete(Product $product, Initiative $initiative, User $actor): void
    {
        DB::transaction(function () use ($product, $initiative, $actor): void {
            $this->audit->record('product.initiative_deleted', $initiative, ['title' => $initiative->title, 'product' => $product->key], $actor);
            $initiative->delete();
        });
    }

    /** With everything in it that is in no other initiative meanwhile. */
    public function restore(Product $product, string $id, User $actor): void
    {
        DB::transaction(function () use ($product, $id, $actor): void {
            Product::query()->lockForUpdate()->findOrFail($product->id);
            $initiative = self::deleted($product)->findOrFail($id);
            if ($initiative->outside) {
                $this->access->keepOutside($actor);
            }
            $initiative->restore();
            // A task of one of its epics went into another initiative: there it stays, and the epic waits outside.
            $under = $this->tasks->under(Lists::strings($initiative->items()->pluck('issue_id')));
            foreach (self::holding(array_map(strval(...), array_keys($under))) as $task => $part) {
                if ($part->initiative_id !== $initiative->id) {
                    $initiative->items()->where('issue_id', $under[$task])->delete();
                }
            }
            $this->audit->record('product.initiative_restored', $initiative, ['title' => $initiative->title, 'product' => $product->key], $actor);
        }, 3);
    }

    /** @return Builder<Initiative> what can still be brought back, the last deleted first */
    public static function deleted(Product $product): Builder
    {
        return Initiative::query()->onlyTrashed()->where('product_id', $product->id)->where('deleted_at', '>=', now()->subDays(self::KEEP_DELETED_DAYS))->orderByDesc('deleted_at')->orderByDesc('id');
    }

    /** Runs every day for each company. */
    public static function prune(): void
    {
        foreach (Initiative::query()->onlyTrashed()->where('deleted_at', '<', now()->subDays(self::KEEP_DELETED_DAYS))->lazyById() as $initiative) {
            ProductEvent::query()->where('about_id', $initiative->id)->delete();
            $initiative->forceDelete();
        }
    }

    /**
     * @param  int|null  $now  only so many of those in work now
     * @return list<Row> those that run and are planned first, by their start
     */
    public function rows(Product $product, User $user, ?int $now = null): array
    {
        $order = ['in_progress' => '1', 'planned' => '2', 'done' => '3', 'dropped' => '4'];

        return $this->read($product, array_values(Initiative::query()->where('product_id', $product->id)->when($now !== null, fn ($q) => $q->where('horizon', 'now')->whereNotIn('state', ['done', 'dropped']))->with('items')->get()
            ->sortBy(fn (Initiative $i): string => ($order[$i->state] ?? '5').($i->starts_on?->toDateString() ?? '9999').$i->id)->take($now ?? PHP_INT_MAX)->all()), $user);
    }

    /**
     * @param  list<Initiative>  $initiatives  of the product
     * @return list<Row>
     */
    public function read(Product $product, array $initiatives, User $user): array
    {
        $sets = [];
        foreach ($initiatives as $i) {
            $sets[$i->id] = Lists::strings($i->items->pluck('issue_id'));
        }
        $figures = $this->figures->of($sets);
        $goals = self::goals($product);
        $today = Access::today();
        $people = $this->access->names(array_map(fn (Initiative $i): ?string => $i->responsible_id, $initiatives));
        // Asked once for all of them.
        $projects = $this->access->projects(array_unique(array_merge(...array_map(fn (Initiative $i): array => Lists::strings($i->items->pluck('project_id')), $initiatives))), $user);

        return array_map(function (Initiative $i) use ($product, $figures, $goals, $people, $projects, $today, $user): array {
            $progress = $this->progress->of($product, $figures[$i->id] ?? [], $user);

            return [
                'id' => $i->id, 'product' => ['id' => $product->id, 'name' => $product->name, 'color' => $product->color], 'horizon' => $i->horizon, 'position' => $i->position, 'hint' => self::hint($i, $today),
                'goal' => isset($goals[(string) $i->goal_id]) ? ['id' => (string) $i->goal_id, 'name' => $goals[(string) $i->goal_id]] : null, 'title' => $i->title, 'description' => $i->description, 'state' => $i->state, 'starts_on' => $i->starts_on?->toDateString(), 'ends_on' => $i->ends_on?->toDateString(),
                'responsible' => $i->responsible_id === null ? null : ['id' => $i->responsible_id, 'name' => $people[$i->responsible_id] ?? ''],
                'projects' => array_values(array_filter($projects, fn (array $p): bool => $i->items->contains('project_id', $p['id']))),
                'progress' => $progress, 'outside' => $i->outside,
                // The work goes on after the day that was planned.
                'over' => $i->ends_on !== null && $progress['last'] !== null && $progress['last'] > $i->ends_on->toDateString(),
            ];
        }, $initiatives);
    }

    /** @return array<string, string> id => title of the goals an initiative can serve */
    public static function goals(Product $product): array
    {
        /** @var array<string, string> $goals */
        $goals = Goal::query()->where('product_id', $product->id)->orderBy('title')->pluck('title', 'id')->all();

        return $goals;
    }

    /** @param array<string, string|int> $with */
    private function refuse(string $field, string $why, array $with = []): never
    {
        throw ValidationException::withMessages([$field => __("product:errors.{$why}", $with)]);
    }
}
