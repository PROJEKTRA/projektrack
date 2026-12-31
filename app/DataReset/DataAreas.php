<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\DataReset;

use App\Models\User;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The areas the data of a company is made of (S-1743). Each module says which of its tables belong to
 * which area, what another area it needs and whether it holds records the law keeps; only the counts are
 * read here.
 */
final class DataAreas
{
    /**
     * Never deleted: the audit trail and the AI log, roles and what they allow, what the instance knows
     * about the company, and the numbers already given out.
     *
     * @var list<string>
     */
    public const array ALWAYS_KEPT = [
        'audit_log', 'audit_chain_heads', 'ai_requests', 'roles', 'role_translations', 'role_permissions', 'user_roles', 'field_permissions',
        'project_roles', 'project_role_translations', 'project_role_permissions', 'tenant_modules', 'tenant_domains', 'tenant_domain_claims', 'tenant_upgrades',
        'number_sequences', 'check_results', 'skipped_steps', 'data_reset_grants', 'vat_status_changes', 'service_desk_settings',
    ];

    /** @var array<string, array{tables: list<string>, needs: list<string>, legal: list<Closure(): int>}> */
    private array $areas = [];

    /**
     * @param  list<string>  $tables
     * @param  list<string>  $needs  areas that stay whenever this one stays
     * @param  Closure(): int|null  $legal  how many records of the area the law keeps
     */
    public function add(string $area, array $tables, array $needs = [], ?Closure $legal = null): void
    {
        $this->areas[$area] ??= ['tables' => [], 'needs' => [], 'legal' => []];
        $this->areas[$area]['tables'] = array_values(array_unique([...$this->areas[$area]['tables'], ...$tables]));
        $this->areas[$area]['needs'] = array_values(array_unique([...$this->areas[$area]['needs'], ...$needs]));
        if ($legal !== null) {
            $this->areas[$area]['legal'][] = $legal;
        }
    }

    /** @return list<array{key: string, tables: list<string>, needs: list<string>}> */
    public function all(): array
    {
        return array_map(fn (string $key, array $a): array => ['key' => $key, 'tables' => $a['tables'], 'needs' => $a['needs']], array_keys($this->areas), array_values($this->areas));
    }

    /**
     * What a reset would keep and delete: nothing is changed. A kept area keeps what it needs, an area
     * with records the law keeps is kept, and so are the one who asks and every other administrator.
     *
     * @param  list<string>  $keepAreas
     * @param  list<string>  $keepUsers
     * @return array{areas: list<array{key: string, rows: int, reason: string|null}>, kept_people: int, deleted_people: int}
     */
    public function preview(array $keepAreas, array $keepUsers, User $by): array
    {
        $tenant = app(TenantContext::class)->current()->id;
        $reason = [];
        foreach (array_intersect($keepAreas, array_keys($this->areas)) as $key) {
            $reason[$key] = 'chosen';
        }
        foreach ($this->areas as $key => $area) {
            if (array_sum(array_map(fn (Closure $count): int => $count(), $area['legal'])) > 0) {
                $reason[$key] = 'legal';
            }
        }
        $open = array_keys($reason);
        while ($open !== []) {
            foreach ($this->areas[array_pop($open)]['needs'] ?? [] as $needed) {
                if (! isset($reason[$needed])) {
                    $reason[$needed] = 'needed';
                    $open[] = $needed;
                }
            }
        }
        $areas = [];
        foreach ($this->areas as $key => $area) {
            $rows = 0;
            foreach ($area['tables'] as $table) {
                // Every count names the company: these tables are read without their models.
                $rows += DB::table($table)->where('tenant_id', $tenant)->count();
            }
            $areas[] = ['key' => $key, 'rows' => $rows, 'reason' => $reason[$key] ?? null];
        }
        $people = User::query()->count();
        $kept = User::query()->whereIn('id', [...$keepUsers, $by->id, ...self::administrators()])->count();

        return ['areas' => $areas, 'kept_people' => $kept, 'deleted_people' => isset($reason['people']) ? 0 : $people - $kept];
    }

    /** @return list<string> ids of who holds the administrator role; they are never deleted */
    public static function administrators(): array
    {
        return array_values(User::query()->whereIn('id', DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('roles.tenant_id', app(TenantContext::class)->current()->id)->where('roles.key', 'admin')->select('user_roles.user_id'))->pluck('id')->map(fn (mixed $id): string => is_string($id) ? $id : '')->all());
    }
}
