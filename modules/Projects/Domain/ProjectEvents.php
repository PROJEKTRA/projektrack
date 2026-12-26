<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Authorization\Permissions;
use App\Models\User;
use App\Tenancy\TenantContext;
use Modules\Crm\Contracts\ClientEvent;
use Modules\Crm\Contracts\ClientEvents;

/** Projects started and closed in the history of a client (S-1834). */
final readonly class ProjectEvents implements ClientEvents
{
    public function __construct(private TenantContext $tenant, private Permissions $permissions) {}

    public function module(): string
    {
        return 'projects';
    }

    public function of(string $companyId, User $user): ?array
    {
        if (! in_array('projects.view', $this->permissions->anywhere($user), true)) {
            return null;
        }
        $zone = $this->tenant->current()->timezone;
        $today = now($zone)->toDateString();
        $events = [];
        foreach (Project::query()->where('company_id', $companyId)->get(['id', 'number', 'name', 'status', 'start_date', 'end_date', 'closed_at', 'created_at']) as $p) {
            if (! $this->permissions->allows($user, 'projects.view', $p->id)) {
                continue;
            }
            $args = ['number' => $p->number, 'name' => $p->name];
            [$created, $order] = ClientEvent::at($p->created_at?->utc()->toDateTimeString(), $zone);
            $start = $p->start_date?->toDateString() ?? $created;
            if ($start <= $today) {
                $events[] = new ClientEvent($start, $order, 'projects:client_event.started', $args, 'projects.show', [$p->id]);
            }
            if ($p->status !== 'closed') {
                continue;
            }
            // One closed before the day was kept: its planned end, when that is over.
            [$end, $order] = $p->closed_at !== null ? ClientEvent::at($p->closed_at->utc()->toDateTimeString(), $zone) : [$p->end_date?->toDateString() ?? '', '~'];
            if ($end !== '' && $end <= $today) {
                $events[] = new ClientEvent($end, $order, 'projects:client_event.closed', $args, 'projects.show', [$p->id]);
            }
        }

        return $events;
    }
}
