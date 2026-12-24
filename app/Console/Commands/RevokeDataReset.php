<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Console\Commands;

use App\Audit\AuditLog;
use App\DataReset\DataResetRight;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/** S-1743: take the right to reset the company's data away again. */
class RevokeDataReset extends Command
{
    protected $signature = 'projektrack:data-reset:revoke {--company= : slug of the company}';

    protected $description = 'Take away the right to reset the data of the company';

    public function handle(TenantContext $context, DataResetRight $right, AuditLog $audit): int
    {
        $tenant = Tenant::query()->where('slug', (string) $this->option('company'))->first();
        if ($tenant === null) {
            $this->error('No company has this slug.');

            return self::FAILURE;
        }

        return $context->run($tenant, function () use ($right, $audit): int {
            if ($right->take()) {
                $audit->record('data_reset.right_revoked', null, []);
            }
            $this->info('Nobody has the right now.');

            return self::SUCCESS;
        });
    }
}
