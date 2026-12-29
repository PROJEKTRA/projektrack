<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use App\Audit\AuditLog;
use App\Authorization\ChangeableUsers;
use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Authorization\UserType;
use App\Automation\ServiceAccounts;
use App\Licensing\EditionGate;
use App\Models\Role;
use App\Models\User;
use App\Modules\Edition;
use App\Modules\TenantModules;
use App\Support\Lists;
use App\Users\People;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Service accounts of the company (S-2006): a name and roles, nothing to sign in with. A rule that runs as one goes on
 * when people leave. Nobody makes, changes or uses an account that may do more than they may themselves.
 */
final readonly class Accounts implements ServiceAccounts
{
    public const int MAX = 5;

    private const string RIGHT = 'automation_pro.service_actor.manage';

    public function __construct(private TenantModules $modules, private EditionGate $editions, private Permissions $permissions, private ChangeableUsers $users, private People $people, private RoleManager $manager, private AuditLog $audit) {}

    public function usable(string $id): ?User
    {
        return ! $this->open() || Account::query()->where('user_id', $id)->doesntExist() ? null
            : User::query()->where('user_type', UserType::Service)->whereNull('deactivated_at')->find($id);
    }

    public function may(User $actor, User $account): bool
    {
        return $this->permissions->allows($actor, self::RIGHT) && $this->users->covers($actor, $account);
    }

    public function for(User $actor): array
    {
        return ! $this->open() ? []
            : array_values($this->all()->filter(fn (User $u): bool => $this->may($actor, $u))->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name])->all());
    }

    /** Without a license for it the module is only read: no rule goes on with rights nobody holds. */
    private function open(): bool
    {
        return $this->modules->isEnabled('automation_pro') && $this->editions->allows(Edition::Business);
    }

    /** @return Collection<int, User> by name */
    public function all(): Collection
    {
        return User::query()->whereIn('id', Account::query()->select('user_id'))->orderBy('name')->orderBy('id')->get()->toBase();
    }

    /** @return Collection<int, Role> what the person can give to an account; never the administrator role */
    public function roles(User $actor): Collection
    {
        return $this->people->roles()->filter(fn (Role $r): bool => $r->key !== Role::ADMIN && $this->users->mayHandOut($actor, $r))->values()->toBase();
    }

    /** @param list<string> $roles */
    public function create(string $name, array $roles, User $actor): User
    {
        $given = $this->given($roles, $actor);

        return DB::transaction(function () use ($name, $given, $actor): User {
            // One after the other, or two at once would make more than there may be.
            DB::table('tenants')->where('id', $actor->tenant_id)->lockForUpdate()->first();
            if (Account::query()->count() >= self::MAX) {
                throw ValidationException::withMessages(['name' => __('automation_pro:errors.many_accounts', ['limit' => self::MAX])]);
            }
            // The columns want something: an address nobody can have, and a password nobody knows.
            $user = User::query()->forceCreate(['name' => $name, 'email' => Str::lower((string) Str::ulid()).'@service.invalid', 'password' => Hash::make(Str::random(64)), 'user_type' => UserType::Service]);
            Account::query()->create(['user_id' => $user->id]);
            $given->each(fn (Role $r) => $this->manager->assign($user, $r, $actor));
            $this->audit->record('automation_pro.account_created', $user, ['name' => $name, 'roles' => self::names($given)], $actor);

            return $user;
        });
    }

    /** @param list<string> $roles */
    public function change(string $id, string $name, array $roles, User $actor): void
    {
        $user = $this->found($id, $actor);
        $held = Role::query()->whereIn('id', $this->permissions->roleIdsOf($user))->get()->toBase();
        // What it has already may stay, also where the person could not give it any more.
        $given = $this->given(array_values(array_diff($roles, Lists::strings($held->pluck('id')))), $actor)->merge($held->whereIn('id', $roles));

        DB::transaction(function () use ($user, $name, $held, $given, $actor): void {
            $given->whereNotIn('id', $held->pluck('id'))->each(fn (Role $r) => $this->manager->assign($user, $r, $actor));
            $held->whereNotIn('id', $given->pluck('id'))->each(fn (Role $r) => $this->manager->revoke($user, $r, $actor));
            $before = $user->name;
            $user->forceFill(['name' => $name])->save();
            $this->audit->record('automation_pro.account_changed', $user, ['name' => $name, 'name_before' => $before, 'roles' => self::names($given), 'roles_before' => self::names($held)], $actor);
        });
    }

    /** The name stays in the history; rules that run as it stand still. */
    public function remove(string $id, User $actor): void
    {
        $user = $this->found($id, $actor);

        DB::transaction(function () use ($user, $actor): void {
            Role::query()->whereIn('id', $this->permissions->roleIdsOf($user))->get()->each(fn (Role $r) => $this->manager->revoke($user, $r, $actor));
            Account::query()->where('user_id', $user->id)->get()->each(fn (Account $a) => $a->delete());
            $user->forceFill(['deactivated_at' => now()])->save();
            $this->audit->record('automation_pro.account_removed', $user, ['name' => $user->name], $actor);
        });
    }

    private function found(string $id, User $actor): User
    {
        $user = $this->usable($id) ?? abort(404);
        abort_unless($this->may($actor, $user), 403);

        return $user;
    }

    /**
     * @param  list<string>  $ids
     * @return Collection<int, Role>
     */
    private function given(array $ids, User $actor): Collection
    {
        abort_if($this->people->roles()->whereIn('id', $ids)->count() !== count($ids), 404);
        $roles = $this->roles($actor)->whereIn('id', $ids)->values();
        abort_if($roles->count() !== count($ids), 403);

        return $roles;
    }

    /**
     * @param  Collection<int, Role>  $roles
     * @return list<string>
     */
    private static function names(Collection $roles): array
    {
        return array_values($roles->map(fn (Role $r): string => $r->key)->all());
    }
}
