<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Notifications;

use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * The daily digest of one person (PRD-CORE-07), behind the hourly schedule.
 * It carries ids only; what it sends is read in the tenant when it runs. A
 * retry after a failed send mails the notices once, as they are marked only
 * after a successful send.
 */
final class SendDigest implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 3;

    public function __construct(public readonly string $tenantId, public readonly string $userId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(TenantContext $tenants, Digests $digests): void
    {
        $tenant = Tenant::query()->find($this->tenantId);

        if ($tenant === null) {
            return;
        }

        $tenants->run($tenant, function () use ($digests): void {
            $user = User::query()->find($this->userId);

            if ($user !== null) {
                $digests->send($user, CarbonImmutable::now());
            }
        });
    }
}
