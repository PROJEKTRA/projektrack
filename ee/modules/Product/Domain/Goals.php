<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Support\Lists;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Work\Contracts\Figures;

/**
 * Goals of a product (S-2061). Nobody types a progress: it is the work of the initiatives below the goal, and of the
 * goals below it, each task once. The caller checks the permissions.
 *
 * @phpstan-import-type Shown from Progress
 * @phpstan-import-type Kept from Progress
 *
 * @phpstan-type Values array{parent_id: string|null, title: string, reason: string|null, responsible_id: string|null, starts_on: string|null, ends_on: string|null}
 * @phpstan-type Row array{id: string, parent_id: string|null, title: string, reason: string|null, state: string, outcome: string|null, starts_on: string|null, ends_on: string|null, responsible: array{id: string, name: string}|null, initiatives: list<array{id: string, title: string, state: string}>, progress: Shown}
 */
final class Goals
{
    private const array NOTED = ['title', 'reason', 'parent_id', 'responsible_id', 'starts_on', 'ends_on'];

    public function __construct(private readonly Access $access, private readonly History $history, private readonly AuditLog $audit, private readonly Figures $figures, private readonly Progress $progress) {}

    public function find(Product $product, string $id): Goal
    {
        return Goal::query()->where('product_id', $product->id)->findOrFail($id);
    }

    /** @param Values $values */
    public function save(Product $product, ?Goal $goal, array $values, User $actor): Goal
    {
        $this->access->mustBeActive($values['responsible_id'], $goal?->responsible_id);

        return DB::transaction(function () use ($product, $goal, $values, $actor): Goal {
            Product::query()->lockForUpdate()->findOrFail($product->id);
            $above = $values['parent_id'] === null ? null : Goal::query()->where('product_id', $product->id)->find($values['parent_id']);
            if ($values['parent_id'] !== null && ($above === null || $above->parent_id !== null || $above->id === $goal?->id || ($goal !== null && Goal::query()->where('parent_id', $goal->id)->exists()))) {
                throw ValidationException::withMessages(['parent_id' => __('product:errors.goal_levels')]);
            }
            $made = $goal === null;
            $goal ??= new Goal(['product_id' => $product->id, 'state' => 'open']);
            $goal->fill($values);
            if (! $made && $goal->isDirty('title') && Initiative::query()->where('goal_id', $goal->id)->where('outside', true)->exists()) {
                $this->access->keepOutside($actor);
            }
            $this->history->save('goal', $goal, self::NOTED, $actor);
            if ($made) {
                $this->audit->record('product.goal_created', $goal, ['title' => $goal->title, 'product' => $product->key], $actor);
            }

            return $goal;
        }, 3);
    }

    /**
     * Says how a goal ended and keeps the progress of that day, or opens it again and counts anew.
     *
     * @param  string|null  $outcome  one sentence why; needed for a goal that was not reached or was dropped
     */
    public function close(Product $product, string $id, string $state, ?string $outcome, User $actor): void
    {
        if (in_array($state, ['not_reached', 'dropped'], true) && $outcome === null) {
            throw ValidationException::withMessages(['outcome' => __('product:errors.outcome')]);
        }
        DB::transaction(function () use ($product, $id, $state, $outcome, $actor): void {
            $goal = Goal::query()->where('product_id', $product->id)->lockForUpdate()->findOrFail($id);
            if ($goal->state === $state) {
                return;
            }
            // Corrected later, it keeps the progress of the day it was closed.
            $goal->fill(['state' => $state, 'outcome' => $state === 'open' ? null : $outcome, 'result' => $state === 'open' ? null : $goal->result ?? $this->count($product, [$goal])[$goal->id]]);
            $this->history->save('goal', $goal, ['state', 'outcome'], $actor);
            $this->audit->record('product.goal_changed', $goal, ['title' => $goal->title, 'state' => $state, 'product' => $product->key], $actor);
        }, 3);
    }

    /** Its initiatives and the goals below it stay, without it. */
    public function delete(Product $product, Goal $goal, User $actor): void
    {
        DB::transaction(function () use ($product, $goal, $actor): void {
            Goal::query()->where('parent_id', $goal->id)->update(['parent_id' => null]);
            Initiative::query()->withTrashed()->where('goal_id', $goal->id)->update(['goal_id' => null]);
            ProductEvent::query()->where('about_id', $goal->id)->delete();
            $this->audit->record('product.goal_deleted', $goal, ['title' => $goal->title, 'product' => $product->key], $actor);
            $goal->delete();
        });
    }

    /**
     * @param  int|null  $open  only so many that are open
     * @return list<Row> open ones first, by their end; those below another one follow it
     */
    public function rows(Product $product, User $user, ?int $open = null): array
    {
        $all = Goal::query()->where('product_id', $product->id)->get()->sortBy(fn (Goal $g): string => ($g->state === 'open' ? '1' : '2').($g->ends_on?->toDateString() ?? '9999').$g->id)->values()->all();
        $goals = [];
        foreach ($all as $goal) {
            if ($goal->parent_id === null) {
                $goals = [...$goals, $goal, ...array_values(array_filter($all, fn (Goal $g): bool => $g->parent_id === $goal->id))];
            }
        }

        return $this->read($product, $open === null ? $goals : array_slice(array_values(array_filter($goals, fn (Goal $g): bool => $g->state === 'open')), 0, $open), $user);
    }

    /**
     * @param  list<Goal>  $goals
     * @return list<Row>
     */
    public function read(Product $product, array $goals, User $user): array
    {
        $counted = $this->count($product, array_values(array_filter($goals, fn (Goal $g): bool => $g->result === null)));
        $people = $this->access->names(array_map(fn (Goal $g): ?string => $g->responsible_id, $goals));
        $initiatives = $outside = [];
        foreach (Initiative::query()->whereIn('goal_id', array_map(fn (Goal $g): string => $g->id, $goals))->orderByRaw('case when starts_on is null then 1 else 0 end')->orderBy('starts_on')->orderBy('id')->get() as $i) {
            $initiatives[(string) $i->goal_id][] = ['id' => $i->id, 'title' => $i->title, 'state' => $i->state];
            $outside[(string) $i->goal_id] = ($outside[(string) $i->goal_id] ?? false) || $i->outside;
        }

        return array_map(fn (Goal $g): array => [
            'id' => $g->id, 'parent_id' => $g->parent_id, 'title' => $g->title, 'reason' => $g->reason, 'state' => $g->state, 'outcome' => $g->outcome, 'starts_on' => $g->starts_on?->toDateString(), 'ends_on' => $g->ends_on?->toDateString(),
            'responsible' => $g->responsible_id === null ? null : ['id' => $g->responsible_id, 'name' => $people[$g->responsible_id] ?? ''],
            'initiatives' => $initiatives[$g->id] ?? [], 'outside' => $outside[$g->id] ?? false,
            'progress' => $this->progress->read($g->result ?? $counted[$g->id], $user),
        ], $goals);
    }

    /**
     * @param  list<Goal>  $goals
     * @return array<string, Kept> goal => what is below it, each task once
     */
    private function count(Product $product, array $goals): array
    {
        $ids = array_map(fn (Goal $g): string => $g->id, $goals);
        $above = [];
        // A goal that was dropped counts nowhere but at itself, as dropped work.
        foreach (Goal::query()->whereIn('parent_id', $ids)->where('state', '!=', 'dropped')->get(['id', 'parent_id']) as $below) {
            $above[$below->id] = (string) $below->parent_id;
        }
        $sets = array_fill_keys($ids, []);
        $initiatives = Initiative::query()->whereIn('goal_id', [...$ids, ...array_keys($above)])->where('state', '!=', 'dropped')->with('items')->get();
        foreach ($initiatives as $i) {
            $items = Lists::strings($i->items->pluck('issue_id'));
            foreach (array_unique(array_filter([$i->goal_id, $above[(string) $i->goal_id] ?? null])) as $goal) {
                if (isset($sets[$goal])) {
                    $sets[$goal] = array_values(array_unique([...$sets[$goal], ...$items]));
                }
            }
        }

        return array_map(fn (array $by): array => $this->progress->keep($product, $by), $this->figures->of($sets));
    }
}
