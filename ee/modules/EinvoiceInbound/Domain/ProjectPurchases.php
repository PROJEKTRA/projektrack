<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Domain;

use App\Modules\TenantModules;
use Modules\Projects\Contracts\PurchasedCosts;

/** Confirmed costs of suppliers for project controlling. */
final class ProjectPurchases implements PurchasedCosts
{
    public function __construct(private readonly TenantModules $modules) {}

    public function byWorkPackage(string $projectId, string $currency): array
    {
        if (! $this->modules->isEnabled('einvoice_inbound')) {
            return [];
        }
        $sums = [];
        // Some databases hand sums back as strings.
        foreach (IncomingAllocation::query()->where('project_id', $projectId)->where('project_currency', $currency)->groupBy('work_package_id')->selectRaw('work_package_id, sum(project_amount_minor) as minor')->toBase()->get() as $row) {
            if (is_string($row->work_package_id) && is_numeric($row->minor)) {
                $sums[$row->work_package_id] = (int) $row->minor;
            }
        }

        return $sums;
    }

    public function exist(string $projectId): bool
    {
        return IncomingAllocation::query()->where('project_id', $projectId)->exists();
    }
}
