<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Dashboards people put together (S-2048). The start page stays as it is for everybody who has none.
 *
 * @phpstan-import-type Card from Cards
 */
final readonly class Dashboards
{
    public const int CARDS = 12;

    public const int MAX = 10;

    /** Cards kept in one dashboard, with those its owner cannot see now. */
    private const int KEPT = 24;

    public function __construct(private Cards $cards, private AuditLog $audit) {}

    /** @return list<array{dashboard: OwnDashboard, first: bool}> those beside the start page */
    public function beside(User $user): array
    {
        $uses = $this->uses($user);

        return array_values($this->own($user)->orderBy('created_at')->orderBy('id')->get()
            ->map(fn (OwnDashboard $d): array => ['dashboard' => $d, 'first' => $uses[$d->id] ?? false])->all());
    }

    /** @return array<string, bool> those beside the start page, own and shared ones, and whether one opens in place of it */
    public function uses(User $user): array
    {
        $uses = [];
        foreach (DashboardUse::query()->where('user_id', $user->id)->get() as $use) {
            $uses[$use->dashboard_id] = $use->first;
        }

        return $uses;
    }

    public function find(string $id, User $user): OwnDashboard
    {
        return $this->own($user)->findOrFail(strtolower($id));
    }

    /**
     * @param  list<array{id?: string|null, figure: string, form: string, size: string, by?: string|null, of?: string|null, period: string}>  $cards
     * @param  bool|null  $first  opens in place of the start page; null leaves it
     */
    public function save(User $user, ?string $id, string $name, array $cards, ?bool $first): OwnDashboard
    {
        $before = $id === null ? [] : $this->own($user)->findOrFail(strtolower($id))->cards;
        $visible = array_column(array_column($this->cards->open($before, $user), 'card'), 'id');
        $known = array_column($before, 'id');
        $new = [];
        foreach ($cards as $card) {
            $given = $card['id'] ?? null;
            // Its own id again, or a new one: never that of a card the person cannot see now, nor one twice.
            $new[] = [
                'id' => is_string($given) && in_array($given, $visible, true) && ! in_array($given, array_column($new, 'id'), true) ? $given : strtolower((string) Str::ulid()),
                'figure' => $card['figure'], 'form' => $card['form'], 'size' => $card['size'], 'by' => $card['form'] === 'table' ? ($card['by'] ?? null) : null, 'of' => $card['of'] ?? null, 'period' => $card['period'],
            ];
        }
        $fits = array_column(array_column($this->cards->open($new, $user), 'card'), 'id');
        foreach ($new as $i => $card) {
            if (! in_array($card['id'], $fits, true)) {
                throw ValidationException::withMessages(["cards.{$i}" => __('controlling:cards.does_not_fit')]);
            }
        }
        // A card whose right is gone comes back with it, so saving keeps it where it was.
        foreach (array_diff($known, $visible) as $at => $hidden) {
            if (count($new) < self::KEPT) {
                array_splice($new, min($at, count($new)), 0, [$before[$at]]);
            }
        }

        return DB::transaction(function () use ($user, $id, $name, $new, $first): OwnDashboard {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($this->own($user)->where('name', $name)->when($id !== null, fn (Builder $q) => $q->whereKeyNot(strtolower((string) $id)))->exists()) {
                throw ValidationException::withMessages(['name' => __('controlling:cards.name_taken')]);
            }
            if ($id === null && $this->own($user)->count() >= self::MAX) {
                throw ValidationException::withMessages(['name' => __('controlling:cards.too_many_dashboards', ['limit' => self::MAX])]);
            }
            $dashboard = $id === null ? new OwnDashboard(['owner_id' => $user->id]) : $this->own($user)->findOrFail(strtolower($id));
            $dashboard->fill(['name' => $name, 'cards' => $new])->save();
            if ($first !== null) {
                $this->first($user, $dashboard->id, $first);
            }

            return $dashboard;
        });
    }

    /** Opens this one in place of the start page from now on, or the start page again. */
    public function first(User $user, string $id, bool $first): void
    {
        DB::transaction(function () use ($user, $id, $first): void {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($first) {
                DashboardUse::query()->where('user_id', $user->id)->update(['first' => false]);
            }
            DashboardUse::query()->updateOrCreate(['user_id' => $user->id, 'dashboard_id' => $id], ['first' => $first]);
        });
    }

    public function delete(string $id, User $user): void
    {
        DB::transaction(fn () => $this->remove($this->own($user)->findOrFail(strtolower($id)), $user));
    }

    /** As at the beginning: no own dashboard, and the start page of a new account. */
    public function reset(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $this->own($user)->get()->each(fn (OwnDashboard $one) => $this->remove($one, $user));
            DashboardUse::query()->where('user_id', $user->id)->delete();
        });
    }

    /** Removing a shared one ends sharing, so it is written down as that. */
    private function remove(OwnDashboard $dashboard, User $user): void
    {
        if (DashboardShare::query()->where('dashboard_id', $dashboard->id)->exists()) {
            $this->audit->record('controlling.dashboard_shared', $dashboard, ['everybody' => false, 'departments' => [], 'people' => [], 'removed' => true], $user);
        }
        $dashboard->delete();
    }

    /** @return Builder<OwnDashboard> */
    public function own(User $user): Builder
    {
        return OwnDashboard::query()->where('owner_id', $user->id);
    }
}
