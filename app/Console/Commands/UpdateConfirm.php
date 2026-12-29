<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Console\Commands;

use App\Update\Updates;
use Illuminate\Console\Command;
use RuntimeException;

/** Deletes the version before, the snapshot and its key (S-1878). */
class UpdateConfirm extends Command
{
    protected $signature = 'projektrack:update:confirm {--old : Only what is older than a day}';

    protected $description = 'Confirm the last update as good: the snapshot and the version before are deleted';

    public function handle(Updates $updates): int
    {
        if ($this->option('old') === true) {
            $updates->forgetOld();

            return self::SUCCESS;
        }
        try {
            $updates->forget();
        } catch (RuntimeException) {
            $this->error('An update runs now.');

            return self::FAILURE;
        }
        $this->info('The snapshot and the version before are deleted. There is no way back any more.');

        return self::SUCCESS;
    }
}
