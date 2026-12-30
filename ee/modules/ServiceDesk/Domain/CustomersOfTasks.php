<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Modules\TenantModules;
use Modules\ServiceDesk\Contracts\RequestCustomers;

final readonly class CustomersOfTasks implements RequestCustomers
{
    public function __construct(private TenantModules $modules, private PortalAccounts $accounts) {}

    public function of(string $taskId): ?array
    {
        $request = $this->modules->isEnabled('servicedesk') ? ServiceRequest::query()->where('issue_id', $taskId)->where('task_gone', false)->orderByDesc('id')->first() : null;

        return $request === null ? null : ['company_id' => $request->company_id, 'contact_id' => $request->contact_id, 'private' => $request->only_requester, 'address' => $this->accounts->reader($request)?->email];
    }

    public function ended(string $companyId, string $contactId, string $address): bool
    {
        // Also while the module is off: an access that ended stays ended.
        return $this->accounts->ended($companyId, $contactId, $address);
    }
}
