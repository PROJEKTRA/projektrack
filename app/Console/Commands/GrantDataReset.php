<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Console\Commands;

use App\Audit\AuditLog;
use App\DataReset\DataResetRight;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * S-1743: the right to wipe the company's data. The operator gives it to one person on the server; giving
 * it again moves it. The audit log says so, with no person as the actor.
 */
class GrantDataReset extends Command
{
    protected $signature = 'projektrack:data-reset:grant {email : the administrator} {--company= : slug of the company}';

    protected $description = 'Give one administrator the right to reset the data of the company';

    public function handle(TenantContext $context, DataResetRight $right, AuditLog $audit): int
    {
        $tenant = Tenant::query()->where('slug', (string) $this->option('company'))->first();
        if ($tenant === null) {
            $this->error('No company has this slug.');

            return self::FAILURE;
        }

        return $context->run($tenant, function () use ($right, $audit): int {
            $user = User::query()->where('email', (string) $this->argument('email'))->first();
            if ($user === null || ! $right->fits($user)) {
                $this->error('The person must be an active administrator of this company with two-factor sign-in.');

                return self::FAILURE;
            }
            $right->give($user);
            $audit->record('data_reset.right_granted', $user, []);
            $this->info('The right is given.');

            return self::SUCCESS;
        });
    }
}
