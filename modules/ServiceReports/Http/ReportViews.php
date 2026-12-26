<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Http;

use App\Authorization\Permissions;
use App\Models\User;
use App\SavedViews\ListSource;
use App\SavedViews\MovingMonth;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\ServiceReports\Domain\ReportAccess;
use Modules\ServiceReports\Domain\ServiceReport;

/** The list of service reports with its filters, also under a name (S-1852). */
final class ReportViews extends ListSource
{
    /** @var array<string, array<string, array{id: string, name: string, number: string, company_id: string, currency: string, billing_model: string}>> by person who looks */
    private array $known = [];

    public function __construct(private readonly Permissions $permissions, private readonly ReportAccess $access, private readonly ProjectDirectory $projects, private readonly CompanyDirectory $companies, private readonly TenantContext $tenant) {}

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return ['status' => ['nullable', Rule::in(['draft', 'approved', 'outdated'])], 'company_id' => ['nullable', 'ulid'], 'project_id' => ['nullable', 'ulid'], 'month' => ['nullable', 'string', MovingMonth::RULE]];
    }

    public function list(): string
    {
        return 'service_reports';
    }

    public function module(): string
    {
        return 'service_reports';
    }

    public function scope(): string
    {
        return 'service_reports:read';
    }

    public function may(User $user, string $of): bool
    {
        return $of === '' && in_array('service_reports.view', $this->permissions->anywhere($user), true);
    }

    public function fit(array $given, User $user, string $of): array
    {
        $kept = self::keeping($given, self::rules());
        foreach (['company_id' => 'companies', 'project_id' => 'projects'] as $name => $set) {
            if (isset($kept[$name]) && ! in_array($kept[$name], array_column($this->choices($user)[$set], 'value'), true)) {
                unset($kept[$name]);
            }
        }

        return $kept;
    }

    public function url(array $address, string $of): string
    {
        return route('service_reports.index', $address, false);
    }

    public function count(array $address, User $user): int
    {
        return $this->filtered(ServiceReport::query(), array_filter($address, is_string(...)), $user)->count();
    }

    /**
     * The reports the person sees, narrowed by the filters.
     *
     * @param  Builder<ServiceReport>  $query
     * @param  array<string, string>  $filters
     * @return Builder<ServiceReport>
     */
    public function filtered(Builder $query, array $filters, User $user): Builder
    {
        $query = $this->access->visible($query, $user);
        match ($filters['status'] ?? '') {
            'outdated' => $query->whereNotNull('outdated_at'),
            'approved' => $query->whereNull('outdated_at')->whereNotNull('approved_at'),
            'draft' => $query->whereNull('outdated_at')->whereNull('approved_at'),
            default => null,
        };
        if (($filters['project_id'] ?? '') !== '') {
            $id = strtolower($filters['project_id']);
            // One over several projects names them in a list.
            $query->where(fn (Builder $q) => $q->where('project_id', $id)->orWhere('project_ids', 'like', '%"'.$id.'"%'));
        }
        if (($filters['company_id'] ?? '') !== '') {
            $id = strtolower($filters['company_id']);
            $projects = array_keys(array_filter($this->projects($user), fn (array $p): bool => $p['company_id'] === $id));
            $query->where(fn (Builder $q) => $q->whereIn('project_id', $projects)->orWhere(fn (Builder $q) => $q->where('scope', 'company')->where('scope_id', $id)));
        }
        $month = MovingMonth::of($filters['month'] ?? null, now($this->tenant->current()->timezone)->toDateString());
        if ($month !== null) {
            $first = CarbonImmutable::parse("{$month}-01", 'UTC');
            // Every report whose period touches the month, so one of a quarter as well.
            $query->where('period_from', '<', $first->addMonth()->toDateString())->where('period_to', '>=', $first->toDateString());
        }

        return $query;
    }

    /** @return array{companies: list<array{value: string, text: string}>, projects: list<array{value: string, text: string}>} of the reports the person sees */
    public function choices(User $user): array
    {
        $projects = array_values($this->projects($user));
        usort($projects, fn (array $a, array $b): int => $a['number'] <=> $b['number']);
        $companies = [];
        foreach ($this->companies->names(array_values(array_unique(array_column($projects, 'company_id')))) as $id => $name) {
            $companies[] = ['value' => $id, 'text' => $name];
        }
        usort($companies, fn (array $a, array $b): int => $a['text'] <=> $b['text']);

        return ['companies' => $companies, 'projects' => array_map(fn (array $p): array => ['value' => $p['id'], 'text' => "{$p['number']} {$p['name']}"], $projects)];
    }

    /** @return array<string, array{id: string, name: string, number: string, company_id: string, currency: string, billing_model: string}> */
    private function projects(User $user): array
    {
        if (! isset($this->known[$user->id])) {
            $ids = [];
            foreach ($this->access->visible(ServiceReport::query()->select(['id', 'tenant_id', 'project_id', 'project_ids']), $user)->toBase()->distinct()->get(['project_id', 'project_ids']) as $row) {
                $list = is_string($row->project_ids ?? null) ? json_decode($row->project_ids, true) : null;
                foreach ([$row->project_id ?? null, ...(is_array($list) ? $list : [])] as $id) {
                    if (is_string($id)) {
                        $ids[$id] = $id;
                    }
                }
            }
            $this->known[$user->id] = $this->projects->projects(array_values($ids));
        }

        return $this->known[$user->id];
    }
}
