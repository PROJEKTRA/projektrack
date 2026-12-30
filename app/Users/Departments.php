<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Users;

use App\Audit\AuditLog;
use App\Authorization\UserType;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Departments (S-1855): people grouped to look at them together. Who is in one gets no right from it. Its lead may see
 * the utilization of the department, and of its people when the company shows single people (S-2036, S-2037), so nobody
 * becomes lead by their own hand.
 */
final readonly class Departments
{
    public function __construct(private AuditLog $audit, private TenantModules $modules, private TenantContext $tenant) {}

    /** @return list<array{id: string, name: string, lead_id: string|null, people: list<string>}> */
    public function all(): array
    {
        $people = [];
        foreach (User::query()->whereNotNull('department_id')->orderBy('name')->orderBy('id')->get(['id', 'department_id']) as $person) {
            $people[(string) $person->department_id][] = $person->id;
        }

        return array_values(Department::query()->orderBy('name')->get()
            ->map(fn (Department $d): array => ['id' => $d->id, 'name' => $d->name, 'lead_id' => $d->lead_id, 'people' => $people[$d->id] ?? []])->all());
    }

    /**
     * To choose from in a list: only those with somebody the viewer sees there, or the names would tell of others.
     *
     * @param  callable(): Builder<User>  $visible  asked for only where the company has departments
     * @return list<array{id: string, name: string}>
     */
    public function of(callable $visible): array
    {
        if (! Department::query()->exists()) {
            return [];
        }

        return array_values(Department::query()->whereIn('id', $visible()->whereNotNull('department_id')->toBase()->reorder()->select('department_id'))->orderBy('name')->get()
            ->map(fn (Department $d): array => ['id' => $d->id, 'name' => $d->name])->all());
    }

    /**
     * The one chosen in the address of a page, when it is among those offered; also for other lists, as projects.
     *
     * @param  list<array{id: string, name: string}>  $offered
     */
    public static function chosen(mixed $given, array $offered): ?string
    {
        $id = is_string($given) ? strtolower($given) : '';

        return in_array($id, array_column($offered, 'id'), true) ? $id : null;
    }

    /**
     * Add one, or change it. "people" are all who are in it afterwards; somebody of another department moves. With
     * "people_before", those the list was made from, only who was added or taken out of it changes: what somebody
     * else saved meanwhile stays.
     *
     * @param  array<mixed>  $input
     *
     * @throws ValidationException
     */
    public function save(User $actor, ?string $id, array $input): Department
    {
        $department = $id === null ? new Department : Department::query()->findOrFail(strtolower($id));
        $input['name'] = is_string($input['name'] ?? null) ? Str::squish($input['name']) : null;
        foreach (['lead_id', 'people', 'people_before'] as $key) {
            // As they are stored, whatever the letters of an id.
            $input[$key] = match (true) {
                is_string($input[$key] ?? null) => strtolower($input[$key]),
                is_array($input[$key] ?? null) => array_map(fn (mixed $one): mixed => is_string($one) ? strtolower($one) : $one, $input[$key]),
                default => $input[$key] ?? null,
            };
        }
        $taken = __('validation.unique', ['attribute' => __('validation.attributes.name')]);
        /** @var array{name: string, lead_id: string|null, people: list<string>, people_before: list<string>|null} $data */
        $data = Validator::make($input, [
            // The same in every database: "Design" and "design" are one name.
            'name' => ['required', 'string', 'max:100', function (string $attribute, mixed $name, Closure $fail) use ($department, $taken): void {
                if (is_string($name) && Department::query()->get(['id', 'name'])->contains(fn (Department $d): bool => $d->id !== $department->id && mb_strtolower($d->name) === mb_strtolower($name))) {
                    $fail($taken);
                }
            }],
            'lead_id' => ['nullable', 'string'], 'people' => ['present', 'list', 'max:2000'], 'people.*' => ['string', 'distinct'],
            'people_before' => ['nullable', 'list', 'max:2000'], 'people_before.*' => ['string'],
        ])->validate();
        // Who left stays where they are; nobody new is put in or leads.
        $known = self::people()
            ->where(fn (Builder $q) => $q->whereNull('deactivated_at')->when($department->exists, fn (Builder $q) => $q->orWhere('department_id', $department->id)->orWhere('id', $department->lead_id)))
            ->pluck('id')->all();
        $known = array_values(array_filter($known, is_string(...)));
        if ($data['lead_id'] !== null && ! in_array($data['lead_id'], $known, true)) {
            throw ValidationException::withMessages(['lead_id' => __('core:departments.unknown_person')]);
        }
        if (array_diff($data['people'], $known) !== []) {
            throw ValidationException::withMessages(['people' => __('core:departments.unknown_person')]);
        }

        if ($data['lead_id'] === $actor->id && $this->modules->isEnabled('timesheets') && ! $actor->can('timesheets.view_utilization')) {
            if ($department->lead_id !== $actor->id) {
                throw ValidationException::withMessages(['lead_id' => __('core:departments.not_yourself')]);
            }
            if (User::query()->whereIn('id', $data['people'])->where(fn (Builder $q) => $q->whereNull('department_id')->orWhere('department_id', '!=', $department->id))->exists()) {
                throw ValidationException::withMessages(['people' => __('core:departments.not_yourself')]);
            }
        }

        try {
            return DB::transaction(function () use ($actor, $department, $data): Department {
                $new = ! $department->exists;
                // Read again and held to the end: nothing is written to one that was deleted meanwhile, as no foreign key keeps its people.
                $department = $new ? $department : Department::query()->whereKey($department->id)->lockForUpdate()->firstOrFail();
                $department->fill(['name' => $data['name'], 'lead_id' => $data['lead_id']])->save();
                $before = array_values(array_filter(User::query()->where('department_id', $department->id)->pluck('id')->all(), is_string(...)));
                // A new one had nobody before, whatever is sent.
                $seen = ($new ? null : $data['people_before']) ?? $before;
                [$out, $in] = [array_values(array_intersect($before, array_diff($seen, $data['people']))), array_values(array_diff($data['people'], $seen, $before))];
                $this->move($out, null);
                $this->move($in, $department->id);
                $this->audit->record($new ? 'departments.created' : 'departments.updated', $department, ['name' => $department->name, 'lead_id' => $department->lead_id, 'in' => $in, 'out' => $out], $actor);

                return $department;
            });
        } catch (UniqueConstraintViolationException) {
            // Somebody was faster, or the database takes "Café" and "Cafe" for one name.
            throw ValidationException::withMessages(['name' => $taken]);
        }
    }

    /**
     * @param  bool  $ever  also those whose name was removed, for figures of the past
     * @return Builder<User> who can be in a department: the people of the company, not its customers
     */
    public static function people(bool $ever = false): Builder
    {
        return User::query()->whereNotIn('user_type', [UserType::Portal->value, UserType::Service->value])->when(! $ever, fn (Builder $q) => $q->whereNull('anonymized_at'));
    }

    /**
     * The one place that puts people into a department or out of it, and keeps since when. Call it in a transaction.
     *
     * @param  list<string>  $userIds
     */
    public function move(array $userIds, ?string $department): void
    {
        $today = now($this->tenant->current()->timezone)->toDateString();
        foreach (array_chunk($userIds, 500) as $some) {
            User::query()->whereIn('id', $some)->toBase()->update(['department_id' => $department]);
            // Moved twice on one day counts once.
            DepartmentStay::query()->whereIn('user_id', $some)->whereDate('valid_from', $today)->delete();
            foreach ($some as $id) {
                DepartmentStay::query()->create(['user_id' => $id, 'department_id' => $department, 'valid_from' => $today]);
            }
        }
    }

    /**
     * In which department people were on each of these days; who was in none is missing.
     *
     * @param  list<string>  $days  Y-m-d
     * @return list<array<string, string>> for each day person => department, maybe one that is gone
     */
    public function on(array $days): array
    {
        $stays = DepartmentStay::query()->orderBy('valid_from')->get(['user_id', 'department_id', 'valid_from'])->map(fn (DepartmentStay $stay): array => [$stay->user_id, $stay->department_id, $stay->valid_from->toDateString()])->all();

        return array_map(function (string $day) use ($stays): array {
            $on = [];
            foreach ($stays as [$person, $department, $from]) {
                if ($from <= $day) {
                    $on[$person] = $department;
                }
            }

            return array_filter($on, is_string(...));
        }, $days);
    }

    /** Its people stay without one, and nothing else changes. */
    public function delete(User $actor, string $id): void
    {
        $department = Department::query()->findOrFail(strtolower($id));
        DB::transaction(function () use ($actor, $department): void {
            // Read again and held to the end, as a save does.
            $department = Department::query()->whereKey($department->id)->lockForUpdate()->firstOrFail();
            $out = array_values(array_filter(User::query()->where('department_id', $department->id)->pluck('id')->all(), is_string(...)));
            $this->move($out, null);
            $department->delete();
            $this->audit->record('departments.deleted', $department, ['name' => $department->name, 'out' => $out], $actor);
        });
    }
}
