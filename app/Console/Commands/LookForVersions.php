<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Console\Commands;

use App\DataReset\DataAreas;
use App\Doctor\Doctor;
use App\Doctor\DoctorAccess;
use App\Models\User;
use App\Notifications\SecurityNotice;
use App\Tenancy\TenantContext;
use App\Update\VersionList;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

/** Reads the list of versions, asks for it where that is switched on, and tells of a hole once (S-1876). */
class LookForVersions extends Command
{
    protected $signature = 'projektrack:update:look {--requested : Run only when an administrator asked for it}';

    protected $description = 'Look for new versions and security notices';

    public function handle(VersionList $versions, DoctorAccess $access, TenantContext $tenants): int
    {
        if ($this->option('requested') === true && Cache::pull(VersionList::REQUESTED_KEY) !== true) {
            return self::SUCCESS;
        }
        $versions->fetch();
        $list = $versions->read()['list'];
        $told = $versions->state()['told'];
        $new = array_values(array_filter($list === null ? [] : $versions->open($list), fn (array $n): bool => VersionList::critical($n) && ! in_array($n['number'], $told, true)));
        if ($new === []) {
            return self::SUCCESS;
        }
        $operator = $access->operatorTenant();
        if ($operator === null) {
            // Nobody may learn of it here; the next look tries again.
            $this->warn('Set DOCTOR_OPERATOR_TENANT, so the administrators of the operator hear of security notices.');

            return self::SUCCESS;
        }
        $versions->told(array_column($new, 'number'));
        $fixed = array_column($new, 'fixed_in');
        usort($fixed, fn (string $a, string $b): int => version_compare($a, $b));
        $tenants->run($operator, fn () => Notification::send(User::query()->whereNull('deactivated_at')->whereIn('id', DataAreas::administrators())->get(), new SecurityNotice(implode(', ', array_column($new, 'number')), end($fixed))));
        Cache::put(Doctor::REQUESTED_KEY, true, now()->addHour());

        return self::SUCCESS;
    }
}
