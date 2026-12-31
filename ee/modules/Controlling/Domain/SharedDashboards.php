<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Domain;

use App\Audit\AuditLog;
use App\Licensing\EditionGate;
use App\Models\User;
use App\Modules\Edition;
use App\Support\Lists;
use App\Users\Departments;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Dashboards other people share (S-1922): which cards stand where, never a number. Whether somebody is meant is asked
 * at every look, so a move to another department or the end of sharing counts at once. A shared one of which the
 * person may see no card is not there, and nothing says so.
 *
 * @phpstan-import-type Card from Cards
 *
 * @phpstan-type Shares array{everybody: bool, departments: list<string>, people: list<string>}
 */
final readonly class SharedDashboards
{
    /** People counted when the owner asks who sees less; more would take too long for a page. */
    public const int COUNTED = 100;

    public function __construct(private Cards $cards, private Dashboards $own, private AuditLog $audit) {}

    /** @return list<OwnDashboard> those the person may look at, by name */
    public function for(User $user): array
    {
        $shared = array_values($this->meant($user)->orderBy('name')->orderBy('id')->get()->all());
        if ($shared === []) {
            return [];
        }
        // Asked once for all: the id of a card stands in one dashboard only.
        $seen = array_flip(array_column(array_column($this->cards->open(array_merge(...array_map(fn (OwnDashboard $d): array => $d->cards, $shared)), $user, own: false), 'card'), 'id'));

        return array_values(array_filter($shared, fn (OwnDashboard $d): bool => array_any($d->cards, fn (array $card): bool => isset($seen[$card['id']]))));
    }

    public function find(string $id, User $user): OwnDashboard
    {
        $dashboard = $this->meant($user)->findOrFail(strtolower($id));
        if ($this->cards->open($dashboard->cards, $user, own: false) === []) {
            throw (new ModelNotFoundException)->setModel(OwnDashboard::class);
        }

        return $dashboard;
    }

    /** @return Shares */
    public function with(OwnDashboard $dashboard): array
    {
        $rows = DashboardShare::query()->where('dashboard_id', $dashboard->id)->get();

        return [
            'everybody' => $rows->contains(fn (DashboardShare $s): bool => $s->user_id === null && $s->department_id === null),
            'departments' => array_values($rows->pluck('department_id')->filter(fn (mixed $id): bool => is_string($id))->all()),
            'people' => array_values($rows->pluck('user_id')->filter(fn (mixed $id): bool => is_string($id))->all()),
        ];
    }

    /**
     * How many of those it is shared with will not see a card, for its owner: never who.
     *
     * @return array{people: int, counted: int, cards: list<array{name: string, without: int}>}
     */
    public function without(OwnDashboard $dashboard, User $owner): array
    {
        $shares = $this->with($dashboard);
        $people = $shares === ['everybody' => false, 'departments' => [], 'people' => []] ? [] : array_values(self::people()->whereKeyNot($owner->id)
            ->when(! $shares['everybody'], fn (Builder $q) => $q->where(fn (Builder $q) => $q->whereIn('department_id', $shares['departments'])->orWhereIn('id', $shares['people'])))
            ->orderBy('id')->get()->all());
        $some = array_slice($people, 0, self::COUNTED);
        $cards = [];
        foreach ($this->cards->open($dashboard->cards, $owner) as ['card' => $card, 'choice' => $choice]) {
            $cards[$card['id']] = ['name' => $choice['name'], 'without' => count($some)];
        }
        foreach ($some as $person) {
            foreach ($this->cards->open($dashboard->cards, $person, own: false) as ['card' => $card]) {
                if (isset($cards[$card['id']])) {
                    $cards[$card['id']]['without']--;
                }
            }
        }

        return ['people' => count($people), 'counted' => count($some), 'cards' => array_values(array_filter($cards, fn (array $card): bool => $card['without'] > 0))];
    }

    /** @param  Shares  $with */
    public function share(string $id, User $owner, array $with): void
    {
        // Ending it is always possible, also after the right or the license has gone.
        $ends = ! $with['everybody'] && $with['departments'] === [] && $with['people'] === [];
        abort_unless($ends || ($owner->can('controlling.share') && app(EditionGate::class)->allows(Edition::Business)), 403);
        $dashboard = $this->own->find($id, $owner);
        $departments = array_column(app(Departments::class)->all(), 'id');
        // Only accounts of this company: no portal, no service account, nobody who left.
        $people = Lists::strings(self::people()->whereIn('id', $with['people'])->whereKeyNot($owner->id)->pluck('id'));
        foreach (['departments' => array_diff($with['departments'], $departments), 'people' => array_diff($with['people'], $people)] as $field => $unknown) {
            if ($unknown !== []) {
                throw ValidationException::withMessages([$field => __('controlling:share.unknown')]);
            }
        }
        $before = $this->with($dashboard);
        DB::transaction(function () use ($dashboard, $owner, $with, $before): void {
            OwnDashboard::query()->whereKey($dashboard->id)->lockForUpdate()->firstOrFail();
            DashboardShare::query()->where('dashboard_id', $dashboard->id)->delete();
            foreach ([...($with['everybody'] ? [[]] : []), ...array_map(fn (string $d): array => ['department_id' => $d], array_unique($with['departments'])), ...array_map(fn (string $u): array => ['user_id' => $u], array_unique($with['people']))] as $to) {
                DashboardShare::query()->create(['dashboard_id' => $dashboard->id, ...$to]);
            }
            if ($this->with($dashboard) !== $before) {
                $this->audit->record('controlling.dashboard_shared', $dashboard, ['everybody' => $with['everybody'], 'departments' => $with['departments'], 'people' => $with['people']], $owner);
            }
        });
    }

    /** Puts a shared one beside the start page, or takes it away from there. */
    public function beside(string $id, User $user, bool $beside, bool $first): void
    {
        $dashboard = $this->find($id, $user);
        if ($beside || $first) {
            $this->own->first($user, $dashboard->id, $first);
        } else {
            DashboardUse::query()->where('user_id', $user->id)->where('dashboard_id', $dashboard->id)->delete();
        }
    }

    /** An own one from the cards of a shared one that the person may see; it stays when the other changes or goes. */
    public function copy(string $id, User $user): OwnDashboard
    {
        $dashboard = $this->find($id, $user);
        $cards = array_map(fn (array $card): array => [...$card, 'id' => null], array_column($this->cards->open($dashboard->cards, $user, own: false), 'card'));

        return $this->own->save($user, null, $this->free($dashboard->name, $user), array_slice($cards, 0, Dashboards::CARDS), null);
    }

    /** @return list<OwnDashboard> shared ones whose owner has left, for who manages the settings */
    public function left(): array
    {
        return array_values($this->ofGone()->orderBy('name')->orderBy('id')->get()->all());
    }

    public function takeOver(string $id, User $manager): OwnDashboard
    {
        $dashboard = $this->ofGone()->findOrFail(strtolower($id));
        DB::transaction(function () use ($dashboard, $manager): void {
            $before = $dashboard->owner_id;
            $dashboard->update(['owner_id' => $manager->id, 'name' => $this->free($dashboard->name, $manager)]);
            DashboardShare::query()->where('dashboard_id', $dashboard->id)->where('user_id', $manager->id)->delete();
            $this->audit->record('controlling.dashboard_taken_over', $dashboard, ['from' => $before], $manager);
        });

        return $dashboard;
    }

    public function removeLeft(string $id, User $manager): void
    {
        $dashboard = $this->ofGone()->findOrFail(strtolower($id));
        DB::transaction(function () use ($dashboard, $manager): void {
            $this->audit->record('controlling.dashboard_removed', $dashboard, ['owner' => $dashboard->owner_id], $manager);
            $dashboard->delete();
        });
    }

    /** @return Builder<User> who can get one */
    public static function people(): Builder
    {
        return Departments::people()->whereNull('deactivated_at');
    }

    /** @return Builder<OwnDashboard> */
    private function ofGone(): Builder
    {
        return OwnDashboard::query()->whereIn('id', DashboardShare::query()->select('dashboard_id'))->whereNotIn('owner_id', self::people()->select('id'));
    }

    /** @return Builder<OwnDashboard> of others, meant for this person as things stand now */
    private function meant(User $user): Builder
    {
        $person = self::people()->find($user->id);

        return OwnDashboard::query()->where('owner_id', '!=', $user->id)->when($person === null, fn (Builder $q) => $q->whereRaw('1 = 0'))
            ->whereIn('id', DashboardShare::query()->select('dashboard_id')->where(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q->whereNull('user_id')->whereNull('department_id'))->orWhere('user_id', $user->id)
                ->when($person?->department_id !== null, fn (Builder $q) => $q->orWhere('department_id', $person?->department_id))));
    }

    /** The name, or the name with a number behind it when the person has one of this name. */
    private function free(string $name, User $user): string
    {
        $taken = OwnDashboard::query()->where('owner_id', $user->id)->pluck('name')->all();
        $free = $name;
        for ($i = 2; in_array($free, $taken, true); $i++) {
            $free = mb_substr($name, 0, 74)." ({$i})";
        }

        return $free;
    }
}
