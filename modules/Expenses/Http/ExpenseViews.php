<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Expenses\Http;

use App\Models\User;
use App\SavedViews\ListSource;
use App\SavedViews\MovingMonth;
use Illuminate\Validation\Rule;
use Modules\Expenses\Domain\Expenses;
use Modules\Projects\Contracts\ProjectDirectory;

/** The expenses of others under a name (S-1852). */
final class ExpenseViews extends ListSource
{
    /** @var array<string, array{people: list<array{value: string, text: string}>, projects: list<array{value: string, text: string}>}> by person who looks */
    private array $choices = [];

    public function __construct(private readonly Expenses $expenses, private readonly ProjectDirectory $projects) {}

    public function list(): string
    {
        return 'expenses';
    }

    public function module(): string
    {
        return 'expenses';
    }

    public function scope(): string
    {
        return 'expenses:read';
    }

    public function may(User $user, string $of): bool
    {
        return $of === '' && $this->expenses->decides($user);
    }

    public function fit(array $given, User $user, string $of): array
    {
        $kept = self::keeping($given, [
            'state' => [Rule::in(['waiting'])], 'payment' => [Rule::in(['open', 'paid'])], 'month' => [MovingMonth::RULE], 'user_id' => ['ulid'], 'project_id' => ['ulid'],
        ]);
        if (isset($kept['state'])) {
            unset($kept['payment']);
        } elseif (($kept['month'] ?? '') === 'this') {
            // As without one.
            unset($kept['month']);
        }
        foreach (['user_id' => 'people', 'project_id' => 'projects'] as $name => $set) {
            if (isset($kept[$name]) && ! in_array($kept[$name], array_column($this->choices($user)[$set], 'value'), true)) {
                unset($kept[$name]);
            }
        }

        return $kept;
    }

    public function url(array $address, string $of): string
    {
        return route('expenses.approvals.index', $address, false);
    }

    public function count(array $address, User $user): int
    {
        return ExpenseController::counted($user, $this->expenses, array_filter($address, is_string(...)));
    }

    /** @return array{people: list<array{value: string, text: string}>, projects: list<array{value: string, text: string}>} people and projects of the expenses the person decides on */
    public function choices(User $user): array
    {
        return $this->choices[$user->id] ??= $this->read($user);
    }

    /** @return array{people: list<array{value: string, text: string}>, projects: list<array{value: string, text: string}>} */
    private function read(User $user): array
    {
        $ids = [];
        foreach ([$this->expenses->decidableBy($user), $this->expenses->waitingFor($user)] as $query) {
            foreach ($query->distinct()->get(['user_id', 'project_id']) as $row) {
                $ids['people'][$row->user_id] = $row->user_id;
                $ids['projects'][$row->project_id] = $row->project_id;
            }
        }
        $people = User::query()->whereIn('id', array_values($ids['people'] ?? []))->orderBy('name')->orderBy('id')->get(['id', 'tenant_id', 'name']);
        $projects = $this->projects->projects(array_values($ids['projects'] ?? []));
        usort($projects, fn (array $a, array $b): int => [$a['name'], $a['id']] <=> [$b['name'], $b['id']]);

        return [
            'people' => array_values($people->map(fn (User $u): array => ['value' => $u->id, 'text' => $u->name])->all()),
            'projects' => array_map(fn (array $p): array => ['value' => $p['id'], 'text' => $p['name']], $projects),
        ];
    }
}
