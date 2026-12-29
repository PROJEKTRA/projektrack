<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Authorization;

use App\Audit\AuditLog;
use App\I18n\Locales;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\ModuleManifest;
use App\Modules\ModuleRegistry;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Admin > Roles and its API (S-1785): what a person may see and change of the roles of the company.
 * Nobody gives a right they do not hold, and nobody changes a role that holds more than they do. Only
 * the administrator role has no such limit: a right taken from it by mistake can always be given back.
 */
final readonly class RoleAdministration
{
    /** Declared, but nothing asks for it yet (BL-081): giving it would promise something. */
    private const array WITHOUT_EFFECT = ['core.shared_links.manage'];

    /** Characters nobody sees; the joiner inside Arabic and Persian words and line breaks (of a description) are none. */
    private const string HIDDEN = '/(?!\r?\n|(?<=\p{Arabic})\x{200C}(?=\p{Arabic}))\p{C}/u';

    public function __construct(
        private PermissionCatalog $catalog,
        private Permissions $permissions,
        private RoleManager $manager,
        private ModuleRegistry $registry,
        private TenantModules $modules,
        private TenantContext $tenant,
        private AuditLog $audit,
        private Locales $locales,
    ) {}

    /**
     * The rights of the modules in use, in groups; those that open money are a group of their own, first.
     *
     * @return list<array{key: string, name: string, rights: list<array{key: string, name: string, help: string, risk: string, sensitive: bool, needs: list<string>, project: bool, light: bool, two_factor: bool, allowed: bool}>}>
     */
    public function groups(User $actor): array
    {
        $limits = $this->limits($actor);
        $groups = ['money' => []];
        foreach ($this->offered() as $right) {
            $info = $this->catalog->info($right);
            $name = $this->catalog->nameOf($right);
            $groups[$info->sensitive ? 'money' : (string) $this->catalog->moduleOf($right)][] = [
                'key' => $right,
                'name' => __($name),
                'help' => __("{$name}_help"),
                'risk' => $info->risk,
                'sensitive' => $info->sensitive,
                'needs' => $info->needs,
                'project' => $info->project,
                // ADR-0003: with nothing but light rights a person needs the light license only.
                'light' => UserType::isLight($right),
                'two_factor' => TwoFactorRequirement::isSensitive($right),
                'allowed' => $limits === null || in_array($right, $limits, true),
            ];
        }

        return array_map(fn (string $key, array $rights): array => ['key' => $key, 'name' => match ($key) {
            'money' => __('core:roles_page.group_money'),
            ModuleManifest::CORE => __('core:roles_page.group_core'),
            default => __($this->registry->get($key)->nameString),
        }, 'rights' => $rights], array_keys($groups = array_filter($groups)), array_values($groups));
    }

    /**
     * @return list<array{id: string, name: string, description: string, own: bool, portal: bool, people: int, two_factor: bool, two_factor_fixed: bool, full: bool, rights: list<string>, change: bool, project: bool}>
     */
    public function roles(User $actor): array
    {
        $limits = $this->limits($actor);
        $grants = $this->grants('role_permissions', 'role_id');
        $people = DB::table('user_roles')->where('tenant_id', $this->tenant->id())->groupBy('role_id')->selectRaw('role_id, count(*) as people')->pluck('people', 'role_id');
        $order = array_flip(array_keys(RoleTemplates::ROLES));

        return array_values(Role::query()->get()
            ->sortBy(fn (Role $r): array => [$r->is_system ? $order[$r->key] ?? 98 : 99, Str::lower($r->label())])
            ->map(function (Role $r) use ($limits, $grants, $people): array {
                $held = $grants[$r->id] ?? [];

                return [
                    'id' => $r->id,
                    'name' => $r->label(),
                    'description' => $r->is_system ? __("core:roles.{$r->key}_help") : (string) $r->description,
                    'own' => ! $r->is_system,
                    'portal' => $r->is_portal,
                    'people' => is_numeric($people[$r->id] ?? 0) ? (int) ($people[$r->id] ?? 0) : 0,
                    'two_factor' => $r->requires_two_factor || array_any($held, TwoFactorRequirement::isSensitive(...)),
                    'two_factor_fixed' => in_array($r->template_key, ['admin', 'controller'], true) || array_any($held, TwoFactorRequirement::isSensitive(...)),
                    'full' => $r->licensed_user_type === UserType::Full,
                    'rights' => array_values(array_intersect($this->offered(), $held)),
                    'change' => ! $r->is_portal && ($limits === null || array_diff($held, $limits) === []),
                    'project' => false,
                ];
            })->all());
    }

    /**
     * @return list<array{id: string, name: string, description: string, own: bool, portal: bool, people: int, two_factor: bool, two_factor_fixed: bool, full: bool, rights: list<string>, change: bool, project: bool}>
     */
    public function projectRoles(User $actor): array
    {
        $limits = $this->limits($actor);
        $grants = $this->grants('project_role_permissions', 'project_role_id');
        $order = array_flip(RoleTemplates::PROJECT_ROLES);

        return array_values(ProjectRole::query()->get()
            ->sortBy(fn (ProjectRole $r): array => [$order[$r->key] ?? 99, $r->key])
            ->map(function (ProjectRole $r) use ($limits, $grants): array {
                $held = $grants[$r->id] ?? [];

                return [
                    'id' => $r->id,
                    'name' => $r->label(),
                    'description' => in_array($r->key, RoleTemplates::PROJECT_ROLES, true) ? __("core:project_roles.{$r->key}_help") : '',
                    'own' => false,
                    'portal' => false,
                    'people' => 0,
                    'two_factor' => false,
                    'two_factor_fixed' => true,
                    'full' => array_any($held, fn (string $right): bool => ! UserType::isLight($right)),
                    'rights' => array_values(array_intersect($this->offered(), $held)),
                    'change' => $limits === null || array_diff($held, $limits) === [],
                    'project' => true,
                ];
            })->all());
    }

    /**
     * A role of the company with the rights of another one.
     *
     * @param  array<array-key, mixed>  $input
     */
    public function copy(User $actor, string $from, array $input): Role
    {
        $data = $this->texts($input, null);

        return DB::transaction(function () use ($actor, $from, $data): Role {
            $source = Role::query()->lockForUpdate()->findOrFail($from);
            $this->mayChange($actor, $source);
            // No template: what a new module suggests goes to the shipped role only, and what the
            // page does not show (a module that is off) is not copied unseen.
            $role = Role::query()->create(['key' => 'own_'.Str::lower((string) Str::ulid()), ...$data, 'is_system' => false, 'is_portal' => false, 'requires_two_factor' => $source->requires_two_factor]);
            $this->audit->record('roles.created', $role, ['name' => $role->name, 'copy_of' => $source->id], $actor);
            $this->manager->grant($role, array_values(array_intersect($source->permissionKeys(), $this->offered())), $actor);

            return $role;
        });
    }

    /**
     * Name and purpose of an own role, the second factor, and rights given or taken: only what is
     * named changes, so two people who change the same role do not undo each other.
     *
     * @param  array<array-key, mixed>  $input
     */
    public function change(User $actor, string $id, array $input): Role
    {
        $rights = $this->giveAndTake($input);

        return DB::transaction(function () use ($actor, $id, $input, $rights): Role {
            $role = Role::query()->lockForUpdate()->findOrFail($id);
            $this->mayChange($actor, $role);
            if (array_key_exists('name', $input) || array_key_exists('description', $input)) {
                abort_if($role->is_system, 403);
                $role->fill($this->texts($input + ['name' => $role->name, 'description' => $role->description], $role));
                if ($role->isDirty()) {
                    $role->save();
                    $this->audit->record('roles.updated', $role, ['name' => $role->name], $actor);
                }
            }
            $this->mayGive($actor, array_diff($rights['give'], $role->permissionKeys()));
            try {
                $this->manager->grant($role, $rights['give'], $actor);
                $this->manager->revokePermissions($role, $rights['take'], $actor);
                if (array_key_exists('two_factor', $input)) {
                    $this->manager->setTwoFactorRequired($role, (bool) $input['two_factor'], $actor);
                }
            } catch (InvalidRoleChange) {
                throw ValidationException::withMessages(['take' => __('core:roles_page.fixed')]);
            }

            return $role;
        });
    }

    /**
     * @param  array<array-key, mixed>  $input
     */
    public function changeInProjects(User $actor, string $id, array $input): ProjectRole
    {
        $rights = $this->giveAndTake($input);

        return DB::transaction(function () use ($actor, $id, $rights): ProjectRole {
            $role = ProjectRole::query()->lockForUpdate()->findOrFail($id);
            $limits = $this->limits($actor);
            abort_if($limits !== null && array_diff($role->permissionKeys(), $limits) !== [], 403);
            foreach ($rights['give'] as $right) {
                if (! $this->catalog->info($right)->project) {
                    throw ValidationException::withMessages(['give' => __('core:roles_page.not_in_projects')]);
                }
            }
            $this->mayGive($actor, array_diff($rights['give'], $role->permissionKeys()));
            $this->manager->grantInProject($role, $rights['give'], $actor);
            $this->manager->revokeInProject($role, $rights['take'], $actor);

            return $role;
        });
    }

    /** An own role nobody has; whoever left counts as well. */
    public function delete(User $actor, string $id): void
    {
        DB::transaction(function () use ($actor, $id): void {
            $role = Role::query()->lockForUpdate()->findOrFail($id);
            abort_if($role->is_system, 403);
            $this->mayChange($actor, $role);
            if ($role->users()->exists()) {
                throw ValidationException::withMessages(['role' => __('core:roles_page.in_use')]);
            }
            $this->audit->record('roles.deleted', $role, ['name' => $role->name, 'rights' => $role->permissionKeys()], $actor);
            $role->delete();
        });
    }

    /**
     * The rights somebody may give; null when there is no limit.
     *
     * @return list<string>|null
     */
    private function limits(User $actor): ?array
    {
        return $this->permissions->isAdministrator($actor) ? null : $this->permissions->ofRoles($actor);
    }

    private function mayChange(User $actor, Role $role): void
    {
        abort_if($role->is_portal, 403);
        $limits = $this->limits($actor);
        abort_if($limits !== null && array_diff($role->permissionKeys(), $limits) !== [], 403);
    }

    /**
     * @param  array<int, string>  $rights
     */
    private function mayGive(User $actor, array $rights): void
    {
        $limits = $this->limits($actor);
        abort_if($limits !== null && array_diff($rights, $limits) !== [], 403);
    }

    /**
     * @return list<string> the rights of the core and of the modules in use
     */
    private function offered(): array
    {
        return array_values(array_filter($this->catalog->keys(), fn (string $right): bool => ! in_array($right, [...self::WITHOUT_EFFECT, ...UserType::portalPermissions()], true)
            && $this->modules->isEnabled((string) $this->catalog->moduleOf($right))));
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array{give: list<string>, take: list<string>}
     */
    private function giveAndTake(array $input): array
    {
        $offered = Rule::in($this->offered());
        /** @var array{give?: list<string>, take?: list<string>} $data */
        $data = Validator::make($input, [
            'give' => ['sometimes', 'list', 'max:300'], 'give.*' => ['string', 'distinct', $offered],
            'take' => ['sometimes', 'list', 'max:300'], 'take.*' => ['string', 'distinct', $offered],
            'two_factor' => ['sometimes', 'boolean'],
        ])->validate();

        return ['give' => $data['give'] ?? [], 'take' => array_values(array_diff($data['take'] ?? [], $data['give'] ?? []))];
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array{name: string, description: string|null}
     */
    private function texts(array $input, ?Role $role): array
    {
        /** @var array{name: string, description?: string|null} $data */
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:120', 'not_regex:/\R/u', 'not_regex:'.self::HIDDEN, $this->notShipped(...), Rule::unique('roles', 'name')->where('tenant_id', $this->tenant->id())->ignore($role?->id)],
            'description' => ['nullable', 'string', 'max:500', 'not_regex:'.self::HIDDEN],
        ])->validate();

        return ['name' => $data['name'], 'description' => $data['description'] ?? null];
    }

    /** A name of the company never looks like a shipped role, in any language. */
    private function notShipped(string $attribute, mixed $name, Closure $fail): void
    {
        // Signs that show nothing or only a gap do not make another name.
        $name = (string) preg_replace(['/[\x{3164}\x{2800}\x{115F}\x{1160}\x{FFA0}\x{FE00}-\x{FE0F}]/u', '/[\s\p{Z}]+/u'], ['', ' '], is_string($name) ? $name : '');
        $name = Str::lower(trim($name));
        foreach (Role::query()->whereNotNull('name_string')->pluck('name_string') as $label) {
            foreach ($this->locales->known() as $locale) {
                if (is_string($label) && Str::lower(__($label, [], $locale)) === $name) {
                    $fail(__('validation.unique', ['attribute' => __('core:roles_page.name')]));

                    return;
                }
            }
        }
    }

    /**
     * @return array<string, list<string>> right keys by role
     */
    private function grants(string $table, string $column): array
    {
        $grants = [];
        foreach (DB::table($table)->where('tenant_id', $this->tenant->id())->get([$column, 'permission_key']) as $row) {
            $row = (array) $row;
            if (is_string($row[$column] ?? null) && is_string($row['permission_key'] ?? null)) {
                $grants[$row[$column]][] = $row['permission_key'];
            }
        }

        return $grants;
    }
}
