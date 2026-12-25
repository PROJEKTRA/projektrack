<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Users;

use App\Authorization\ChangeableUsers;
use App\I18n\Strings;
use App\I18n\TenantLanguages;
use App\Models\Role;
use App\Models\User;
use App\Support\Lists;
use App\Support\TableFile;
use App\Tenancy\PlanLimit;
use App\Tenancy\TenantContext;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Many invitations from one file (S-1801): name, address and roles in a row. Who is there already is left
 * out, so the same file again invites nobody twice.
 *
 * @phpstan-type Item array{row: int, status: 'new'|'known'|'error', name: string, email: string, roles: string, messages: list<string>}
 * @phpstan-type Result array{rows: int, new: int, known: int, failed: int, missing: int, items: list<Item>}
 */
final readonly class PeopleList
{
    public const int MAX_ROWS = 200;

    private const int PER_HOUR = 10;

    private const array COLUMNS = ['name' => 'core:users.name', 'email' => 'core:users.email', 'role' => 'core:users.roles'];

    public function __construct(
        private People $people,
        private ChangeableUsers $users,
        private PlanLimit $plan,
        private TenantContext $tenant,
        private TenantLanguages $languages,
        private Strings $strings,
    ) {}

    /** @return Result */
    public function check(string $content, User $actor): array
    {
        return $this->sorted($content, $actor)[0];
    }

    /**
     * Invites everybody of the file who is new, or nobody when the plan has too few places. The mails follow in the background.
     *
     * @return Result
     *
     * @throws ValidationException
     */
    public function invite(string $content, User $actor): array
    {
        // Up to 200 mails each time, so far fewer than single invitations, on the page and by the API together.
        abort_if(RateLimiter::attempt("people-list:{$this->tenant->id()}", self::PER_HOUR, fn (): bool => true, 3600) !== true, 429);

        return DB::transaction(function () use ($content, $actor): array {
            // First of all, so the same list sent twice at once finds the people of the other one.
            $this->tenant->current()->newQuery()->whereKey($this->tenant->id())->lockForUpdate()->first();
            [$result, $new] = $this->sorted($content, $actor);
            if ($new === []) {
                throw ValidationException::withMessages(['file' => __('core:users.list_none')]);
            }
            $this->plan->ensureRoom('file', count($new));
            $this->plan->ensureMails('file', count($new));
            foreach ($new as $input) {
                [$person, $lines] = $this->people->create($actor, $input);
                SendInvitation::dispatch($this->tenant->id(), $person->id, $actor->id, $lines)->afterCommit();
            }

            return $result;
        });
    }

    /** @return array{0: Result, 1: list<array{name: string, email: string, roles: list<string>}>} */
    private function sorted(string $content, User $actor): array
    {
        $file = TableFile::read($content, self::MAX_ROWS);
        $column = $this->columns($file['columns']);
        $roles = $this->people->roles();
        $names = $this->names($roles);
        $allowed = $this->users->handOut($actor, array_values(array_unique($names)));
        $known = array_fill_keys(Lists::strings(User::query()->pluck('email')->map(fn (mixed $email): string => is_string($email) ? Str::lower($email) : '')), 0);
        $items = [];
        $new = [];
        foreach ($file['rows'] as $number => $cells) {
            [$name, $email, $wanted] = $cells === null ? ['', '', ''] : [$cells[$column['name']] ?? '', Str::lower($cells[$column['email']] ?? ''), $cells[$column['role']] ?? ''];
            [$status, $messages] = ['new', []];
            if ($cells === null) {
                [$status, $messages] = ['error', [(string) __('core:table.cells')]];
            } elseif (isset($known[$email])) {
                [$status, $messages] = $known[$email] === 0 ? ['known', []] : ['error', [(string) __('core:users.list_twice', ['row' => $known[$email]])]];
            } else {
                [$ids, $messages] = $this->rolesOf($wanted, $names, $roles, $allowed);
                $input = ['name' => $name, 'email' => $email, 'roles' => $ids];
                try {
                    // A role that is wrong is named already; the rest of the row is checked all the same.
                    $this->people->checked($messages === [] ? $input : [...$input, 'roles' => [(string) Str::ulid()]]);
                } catch (ValidationException $e) {
                    $messages = [...$messages, ...Lists::strings(Arr::flatten($e->errors()))];
                }
                if ($messages === []) {
                    $new[] = $input;
                    $known[$email] = $number;
                } else {
                    $status = 'error';
                }
            }
            $items[] = ['row' => $number, 'status' => $status, 'name' => mb_substr($name, 0, 200), 'email' => mb_substr($email, 0, 254), 'roles' => mb_substr($wanted, 0, 200), 'messages' => $messages];
        }
        $count = fn (string $status): int => count(array_filter($items, fn (array $item): bool => $item['status'] === $status));

        return [['rows' => count($items), 'new' => count($new), 'known' => $count('known'), 'failed' => $count('error'), 'missing' => $this->plan->missing(count($new)), 'items' => $items], $new];
    }

    /**
     * Which column holds what, by its heading in any language of the company.
     *
     * @param  list<string>  $headings
     * @return array{name: int, email: int, role: int}
     */
    private function columns(array $headings): array
    {
        $headings = array_map(mb_strtolower(...), $headings);
        $found = [];
        $missing = [];
        foreach (self::COLUMNS as $field => $label) {
            $names = [$field, "{$field}s", ...array_map(fn (string $locale): string => mb_strtolower($this->strings->get($label, [], $locale)), $this->languages->locales()->available())];
            $at = array_find_key($headings, fn (string $heading): bool => in_array($heading, $names, true));
            if ($at === null) {
                $missing[] = (string) __($label);
            } else {
                $found[$field] = $at;
            }
        }
        if (! isset($found['name'], $found['email'], $found['role'])) {
            throw ValidationException::withMessages(['file' => __('core:users.list_columns', ['columns' => implode(', ', $missing)])]);
        }

        return $found;
    }

    /**
     * @param  Collection<int, Role>  $roles
     * @return array<string, string> role id by its key and its name in every language of the company
     */
    private function names(Collection $roles): array
    {
        $names = [];
        foreach ($roles as $role) {
            $names[mb_strtolower($role->key)] = $role->id;
            foreach ($role->name === null && $role->name_string !== null ? array_map(fn (string $locale): string => $this->strings->get((string) $role->name_string, [], $locale), $this->languages->locales()->available()) : [$role->label()] as $name) {
                $names[mb_strtolower($name)] = $role->id;
            }
        }

        return $names;
    }

    /**
     * @param  array<string, string>  $names
     * @param  Collection<int, Role>  $roles
     * @param  list<string>  $allowed  ids of the roles the person may give
     * @return array{0: list<string>, 1: list<string>} ids and what is wrong
     */
    private function rolesOf(string $wanted, array $names, Collection $roles, array $allowed): array
    {
        $ids = [];
        $messages = [];
        // A name with a comma in it counts as a whole first.
        foreach (isset($names[mb_strtolower($wanted)]) ? [$wanted] : array_filter(array_map(trim(...), preg_split('/[,;|]/', $wanted) ?: [])) as $name) {
            $role = $roles->firstWhere('id', $names[mb_strtolower($name)] ?? '');
            if ($role === null) {
                $messages[] = (string) __('core:users.list_role_unknown', ['role' => mb_substr($name, 0, 100)]);
            } elseif (! in_array($role->id, $allowed, true)) {
                $messages[] = (string) __('core:users.list_role_denied', ['role' => $role->label()]);
            } else {
                $ids[$role->id] = $role->id;
            }
        }

        return [array_values($ids), $messages];
    }
}
