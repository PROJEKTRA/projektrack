<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Models\User;
use Modules\Projects\Contracts\ApprovedMinutes;
use Modules\Projects\Contracts\BilledWork;
use Modules\Projects\Contracts\WorkValues;

/**
 * Without time tracking, rates or invoicing there is nothing to sum.
 */
final class NoFigures implements ApprovedMinutes, BilledWork, WorkValues
{
    public function sees(User $user, string $projectId): array
    {
        return ['sales' => false, 'cost' => false];
    }

    public function seenBy(User $user, string $projectId): bool
    {
        return false;
    }

    /** @return array{} */
    public function byWorkPackage(string|array $projectIds, ?string $currency = null, ?string $from = null, ?string $to = null): array
    {
        return [];
    }

    public function byRole(array $contractIds, ?string $from, ?string $to): array
    {
        return [];
    }

    public function openByContract(array $contractIds, string $from, string $to): array
    {
        return [];
    }

    public function approvedInPeriod(string $projectId, string $from, string $to): int
    {
        return 0;
    }

    public function openInPeriod(string $projectId, string $from, string $to): int
    {
        return 0;
    }

    public function invoiced(array $projects, string $currency, ?string $from = null, ?string $to = null): array
    {
        return [];
    }

    public function notInvoiced(array $projectIds, string $currency, ?array $months): array
    {
        return [];
    }

    public function notInvoicedBefore(array $projectIds, string $day): array
    {
        return [];
    }

    public function hasInvoices(string $projectId): bool
    {
        return false;
    }

    public function days(string $projectId, string $currency): array
    {
        return ['all' => null, 'sales' => null, 'cost' => null];
    }
}
