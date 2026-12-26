<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Authorization\Permissions;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Modules\Crm\Contracts\ClientEvent;
use Modules\Crm\Contracts\ClientEvents;
use Modules\Projects\Contracts\ProjectDirectory;

/** Approved service reports in the history of a client (S-1834). One on a person is for the inside and no event of a client. */
final readonly class ReportEvents implements ClientEvents
{
    public function __construct(private TenantContext $tenant, private Permissions $permissions, private ReportAccess $access, private ProjectDirectory $projects) {}

    public function module(): string
    {
        return 'service_reports';
    }

    public function of(string $companyId, User $user): ?array
    {
        if (! in_array('service_reports.view', $this->permissions->anywhere($user), true)) {
            return null;
        }
        $projects = array_column(array_filter($this->projects->all(), fn (array $p): bool => $p['company_id'] === $companyId), 'id');
        $reports = $this->access->visible(ServiceReport::query()->whereNotNull('approved_at')
            ->where(fn (Builder $q) => $q->whereIn('project_id', $projects)->orWhere(fn (Builder $q) => $q->where('scope', 'company')->where('scope_id', $companyId))), $user)->get(['id', 'number', 'version', 'approved_at']);
        $zone = $this->tenant->current()->timezone;
        $events = [];
        foreach ($reports as $r) {
            [$day, $order] = ClientEvent::at($r->approved_at?->utc()->toDateTimeString(), $zone);
            $events[] = new ClientEvent($day, $order, 'service_reports:client_event.approved', ['number' => $r->number.($r->version > 1 ? " v{$r->version}" : '')], 'service_reports.download', ['report' => $r->id, 'format' => 'pdf'], true);
        }

        return $events;
    }
}
