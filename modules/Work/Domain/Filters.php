<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Models\User;
use App\Support\Lists;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Work\Domain\Pql\PqlError;
use Modules\Work\Domain\Pql\PqlSearch;

/**
 * Kept queries (PRD-TASK-06). A shared one shows everybody the tasks they may
 * see themselves.
 *
 * @phpstan-type Kept array{id: string, name: string, pql: string, shared: bool, own: bool, tile: bool}
 */
final class Filters
{
    private const int MAX = 200;

    private const int TILES = 12;

    public function __construct(private readonly PqlSearch $search, private readonly Access $access) {}

    /** @return list<Kept> */
    public function of(User $user): array
    {
        $tiles = Lists::strings(WorkFilterTile::query()->where('user_id', $user->id)->pluck('filter_id'));

        return array_values($this->open($user)->orderBy('name')->orderBy('id')->limit(1000)->get()
            ->map(fn (WorkFilter $f): array => ['id' => $f->id, 'name' => $f->name, 'pql' => $f->query, 'shared' => $f->shared, 'own' => $f->owner_id === $user->id, 'tile' => in_array($f->id, $tiles, true)])->all());
    }

    public function save(?string $id, string $name, string $query, bool $shared, User $user): WorkFilter
    {
        $this->check($query, $user);

        return DB::transaction(function () use ($id, $name, $query, $shared, $user): WorkFilter {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $mine = WorkFilter::query()->where('owner_id', $user->id);
            if ((clone $mine)->where('name', $name)->when($id !== null, fn (Builder $q) => $q->whereKeyNot($id))->exists()) {
                throw ValidationException::withMessages(['name' => __('work:errors.filter_name')]);
            }
            $values = ['name' => $name, 'query' => $query, 'shared' => $shared];
            if ($id !== null) {
                $filter = (clone $mine)->findOrFail($id);
                $filter->update($values);

                return $filter;
            }
            if ($mine->count() >= self::MAX) {
                throw ValidationException::withMessages(['name' => __('work:errors.filters', ['limit' => self::MAX])]);
            }

            return WorkFilter::query()->create([...$values, 'owner_id' => $user->id]);
        });
    }

    public function delete(string $id, User $user): void
    {
        WorkFilter::query()->where('owner_id', $user->id)->findOrFail($id)->delete();
    }

    /** Put a filter on the own dashboard, or take it away. */
    public function tile(string $id, bool $on, User $user): void
    {
        $filter = $this->open($user)->findOrFail($id);
        $mine = WorkFilterTile::query()->where('user_id', $user->id);
        if (! $on) {
            $mine->where('filter_id', $filter->id)->delete();

            return;
        }
        if ((clone $mine)->where('filter_id', '!=', $filter->id)->count() >= self::TILES) {
            throw ValidationException::withMessages(['tile' => __('work:errors.tiles', ['limit' => self::TILES])]);
        }
        WorkFilterTile::query()->firstOrCreate(['user_id' => $user->id, 'filter_id' => $filter->id]);
    }

    /** @return list<array{label: string, name: string, value: string, href: string, alert?: bool}> tiles of the dashboard */
    public function cards(User $user): array
    {
        $cards = [];
        foreach ($this->open($user)->whereIn('id', WorkFilterTile::query()->where('user_id', $user->id)->select('filter_id'))->orderBy('name')->get() as $filter) {
            $card = ['label' => 'work:dashboard.filter', 'name' => $filter->name, 'href' => route('work.index', ['pql' => $filter->query], false)];
            try {
                $query = $this->access->visible(Issue::query(), $user);
                $this->search->apply($query, $filter->query, $user);
                $cards[] = [...$card, 'value' => (string) $query->reorder()->count()];
            } catch (PqlError) {
                // Something it names is gone; its page says what.
                $cards[] = [...$card, 'value' => '?', 'alert' => true];
            }
        }

        return $cards;
    }

    private function check(string $query, User $user): void
    {
        try {
            $this->search->apply($this->access->visible(Issue::query(), $user), $query, $user);
        } catch (PqlError $e) {
            throw ValidationException::withMessages(['pql' => $e->getMessage()]);
        }
    }

    /** @return Builder<WorkFilter> the own ones and those others share */
    private function open(User $user): Builder
    {
        return WorkFilter::query()->where(fn (Builder $q) => $q->where('owner_id', $user->id)->orWhere('shared', true));
    }
}
