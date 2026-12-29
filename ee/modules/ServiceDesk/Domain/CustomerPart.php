<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Authorization\Permissions;
use App\Models\User;
use App\Modules\TenantModules;
use Modules\Work\Contracts\TaskPanel;

/** The part "Customer" on the page of a task (S-1896), for who may read what customers write. */
final readonly class CustomerPart implements TaskPanel
{
    public function __construct(private TenantModules $modules, private Permissions $permissions, private RequestReader $reader) {}

    public function of(string $issueId, User $user): ?array
    {
        if (! $this->modules->isEnabled('servicedesk') || ! $this->permissions->allows($user, RequestReader::VIEW)) {
            return null;
        }
        $request = ServiceRequest::query()->where('issue_id', $issueId)->where('task_gone', false)->first();

        return $request === null ? null : ['request' => $this->reader->details($request, $user)];
    }
}
