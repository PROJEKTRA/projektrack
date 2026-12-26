<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\SavedViews;

use App\Audit\AuditLog;
use App\Authorization\Permissions;
use App\Models\User;
use App\Modules\TenantModules;
use App\Support\Lists;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Lists kept under a name (S-1808, S-1809). A shared one shows everybody the
 * entries they may see themselves; whoever may not open the list never hears of it.
 *
 * @phpstan-import-type Address from ListSource
 *
 * @phpstan-type Kept array{id: string, name: string, shared: bool, own: bool, removable: bool, tile: bool, address: object}
 */
final class SavedViews
{
    private const int MAX = 200;

    private const int TILES = 12;

    public function __construct(private readonly TenantModules $modules, private readonly Permissions $permissions, private readonly AuditLog $audit) {}

    /** @return array{list: string, home: string, tiles: bool, views: list<Kept>, opened: string|null} what the bar above a list needs */
    public function bar(string $list, User $user, Request $request): array
    {
        [$source, $of] = $this->source($list, $user);
        $opened = $request->query('saved');

        return [
            'list' => $list, 'home' => $source->url([], $of), 'tiles' => $source->count([], $user) !== null,
            'views' => $this->of($list, $user), 'opened' => is_string($opened) ? $opened : null,
        ];
    }

    /**
     * @param  (Closure(string): bool)|null  $mayRead  whether a token scope is held; null for a signed-in person
     * @return list<Kept>
     */
    public function of(string $list, User $user, ?Closure $mayRead = null): array
    {
        [$source, $of] = $this->source($list, $user, $mayRead);
        $tiles = Lists::strings(SavedViewTile::query()->where('user_id', $user->id)->pluck('view_id'));

        // The address as it fits the person: a filter may name a field that others must not see.
        return array_values($this->open($user)->where('list', $list)->orderBy('name')->orderBy('id')->limit(1000)->get()
            ->map(fn (SavedView $v): array => ['id' => $v->id, 'name' => $v->name, 'shared' => $v->shared, 'own' => $v->owner_id === $user->id, 'removable' => $this->mayRemove($v, $user), 'tile' => in_array($v->id, $tiles, true), 'address' => (object) $source->fit($v->address, $user, $of)])->all());
    }

    /**
     * @param  array<array-key, mixed>  $address
     * @param  (Closure(string): bool)|null  $mayRead
     */
    public function save(?string $id, string $list, string $name, array $address, bool $shared, User $user, ?Closure $mayRead = null): SavedView
    {
        $mine = SavedView::query()->where('owner_id', $user->id);
        $view = $id === null ? null : (clone $mine)->findOrFail($id);
        $list = $view->list ?? $list;
        [$source, $of] = $this->source($list, $user, $mayRead);
        $address = $source->fit($address, $user, $of);
        if ($address === []) {
            throw ValidationException::withMessages(['address' => __('core:views.empty')]);
        }

        return DB::transaction(function () use ($view, $mine, $list, $name, $address, $shared, $user): SavedView {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ((clone $mine)->where('list', $list)->where('name', $name)->when($view !== null, fn (Builder $q) => $q->whereKeyNot($view?->id))->exists()) {
                throw ValidationException::withMessages(['name' => __('core:views.name_taken')]);
            }
            $values = ['name' => $name, 'address' => $address, 'shared' => $shared];
            if ($view !== null) {
                $view->update($values);

                return $view;
            }
            if ($mine->count() >= self::MAX) {
                throw ValidationException::withMessages(['name' => __('core:views.too_many', ['limit' => self::MAX])]);
            }

            return SavedView::query()->create([...$values, 'list' => $list, 'owner_id' => $user->id]);
        });
    }

    /** The own ones; a shared one of somebody else, who may have left, also by who manages the settings. */
    public function delete(string $id, User $user): void
    {
        $view = $this->open($user)->findOrFail($id);
        if ($view->owner_id !== $user->id) {
            $this->source($view->list, $user);
            abort_unless($this->mayRemove($view, $user), 404);
        }
        DB::transaction(function () use ($view, $user): void {
            $view->delete();
            if ($view->owner_id !== $user->id) {
                $this->audit->record('views.removed', ['users', $view->owner_id], ['list' => $view->list, 'name' => $view->name], $user);
            }
        });
    }

    private function mayRemove(SavedView $view, User $user): bool
    {
        return $view->owner_id === $user->id || ($view->shared && $this->permissions->allows($user, 'core.settings.manage'));
    }

    /**
     * Put a view on the own dashboard, or take it away.
     *
     * @param  (Closure(string): bool)|null  $mayRead
     */
    public function tile(string $id, bool $on, User $user, ?Closure $mayRead = null): void
    {
        if (! $on) {
            // Also one that is no longer shared, or whose list is closed to the person by now.
            SavedViewTile::query()->where('user_id', $user->id)->where('view_id', $id)->delete();

            return;
        }
        $view = $this->open($user)->findOrFail($id);
        [$source] = $this->source($view->list, $user, $mayRead);
        // Tiles nobody sees take no place.
        if ($source->count([], $user) === null || count(array_filter($this->tiles($user), fn (array $tile): bool => $tile[0]->id !== $view->id)) >= self::TILES) {
            throw ValidationException::withMessages(['tile' => __('core:views.tiles', ['limit' => self::TILES])]);
        }
        SavedViewTile::query()->firstOrCreate(['user_id' => $user->id, 'view_id' => $view->id]);
    }

    /** @return array{0: string, 1: bool} where a view leads, and whether to say that a part of it no longer fits: to its owner, as others are not told what they may not see */
    public function lead(string $id, User $user): array
    {
        $view = $this->open($user)->findOrFail($id);
        [$source, $of] = $this->source($view->list, $user);
        $address = $source->fit($view->address, $user, $of);
        $url = $source->url($address, $of);

        // Databases keep the order of the parts differently.
        return [$url.(str_contains($url, '?') ? '&' : '?').'saved='.$view->id, $address != $view->address && $view->owner_id === $user->id];
    }

    /** @return list<array{label: string, name: string, value: string, href: string}> tiles of the dashboard */
    public function cards(User $user): array
    {
        $cards = [];
        foreach ($this->tiles($user) as [$view, $source, $address]) {
            // With a filter less it would count something else under the same name.
            if ($address == $view->address) {
                $cards[] = ['label' => 'core:views.title', 'name' => $view->name, 'value' => (string) $source->count($address, $user), 'href' => route('views.open', $view->id, false)];
            }
        }

        return $cards;
    }

    /** @return list<array{0: SavedView, 1: ListSource, 2: Address}> the views on the dashboard whose list the person may open, with the address that fits them */
    private function tiles(User $user): array
    {
        $tiles = [];
        foreach ($this->open($user)->whereIn('id', SavedViewTile::query()->where('user_id', $user->id)->select('view_id'))->orderBy('name')->orderBy('id')->get() as $view) {
            try {
                [$source, $of] = $this->source($view->list, $user);
            } catch (ModelNotFoundException) {
                // The module is off or the right is gone: so is the tile, until it comes back.
                continue;
            }
            $tiles[] = [$view, $source, $source->fit($view->address, $user, $of)];
        }

        return $tiles;
    }

    /** @return Builder<SavedView> the own ones and those others share */
    private function open(User $user): Builder
    {
        return SavedView::query()->where(fn (Builder $q) => $q->where('owner_id', $user->id)->orWhere('shared', true));
    }

    /**
     * @param  (Closure(string): bool)|null  $mayRead
     * @return array{0: ListSource, 1: string} the list and what it is a list of
     *
     * @throws ModelNotFoundException for a list the person may not open, as if it were not there
     */
    private function source(string $list, User $user, ?Closure $mayRead = null): array
    {
        [$name, $of] = [...explode(':', $list, 2), ''];
        foreach (app()->tagged(ListSource::TAG) as $source) {
            if ($source instanceof ListSource && $source->list() === $name && $this->modules->isEnabled($source->module())
                && ($mayRead === null || $mayRead($source->scope())) && $source->may($user, $of)) {
                return [$source, $of];
            }
        }

        throw (new ModelNotFoundException)->setModel(SavedView::class);
    }
}
