<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Models\User;
use App\Modules\TenantModules;
use Modules\ServiceDesk\Contracts\PortalCustomers;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class CustomersOfPortal implements PortalCustomers
{
    public function __construct(private Visitor $visitor, private TenantModules $modules, private PortalAccounts $accounts) {}

    public function isOpen(): bool
    {
        return $this->modules->isEnabled('servicedesk');
    }

    public function visitor(): User
    {
        return $this->visitor->user();
    }

    public function customers(): array
    {
        if (! $this->isOpen()) {
            return [];
        }
        try {
            $names = $this->visitor->companies();
        } catch (NotFoundHttpException) {
            return [];
        }

        return array_map(fn (PortalAccount $tie): array => ['name' => $names[$tie->company_id] ?? '', 'contact_id' => $tie->contact_id], $this->visitor->ties());
    }

    public function ended(string $companyId, string $contactId, string $address): bool
    {
        // Also while the module is off: an access that ended stays ended.
        return $this->accounts->ended($companyId, $contactId, $address);
    }
}
