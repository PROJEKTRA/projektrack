<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Console\Commands;

use App\Audit\AuditLog;
use App\Installation\Installation;
use App\Installation\KeyChange;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/** S-1881, S-1882: a new APP_KEY, and everything that was encrypted or hashed with the old one. */
class RotateKey extends Command
{
    protected $signature = 'projektrack:key:rotate
        {--values-only : No new key: only write anew what an earlier key encrypted, for example after APP_KEY was changed by hand}
        {--sign-out : Everybody signs in again; open invitations and links for a new password end}';

    protected $description = 'Change APP_KEY and write everything anew that was encrypted with the old one';

    public function handle(Installation $installation, KeyChange $change, TenantContext $context): int
    {
        $lock = $installation->lock();
        if (! is_resource($lock)) {
            $this->error($lock === null ? 'Another installation, update or change of the key is running.' : 'The folder storage/framework is not writable.');

            return self::FAILURE;
        }
        try {
            $new = ! $this->option('values-only') && ! $change->unfinished();
            if ($new) {
                $problem = $installation->keyProblem();
                if ($problem !== null) {
                    $this->error($problem);

                    return self::FAILURE;
                }
                if (! $change->begin()) {
                    $this->error('The file .env could not be written, so the key is the old one. Run the command as the user the file belongs to.');

                    return self::FAILURE;
                }
                $this->info('A new APP_KEY is in .env, the old one in APP_PREVIOUS_KEYS.');
            } elseif (! $this->option('values-only')) {
                $this->line('An earlier run did not come to its end: this one goes on without another new key.');
            }

            if (! $new) {
                // Workers that ran on since a change by hand would still write with the earlier key.
                $this->callSilently('queue:restart');
            }

            foreach ($change->hashAnew() as $said) {
                $this->warn($said);
            }
            ['written' => $written, 'unreadable' => $unreadable] = $change->writeAnew();
            $this->line("Values written anew: {$written}");
            foreach ($unreadable as $table => $count) {
                $this->warn("No key opens {$count} values in the table {$table}. They stay as they are.");
            }
            $failed = $change->failedJobs();
            if ($failed > 0) {
                $this->warn("Failed jobs that the old key still opens: {$failed}. Try them again with queue:retry all, or remove all failed jobs with queue:flush.");
            }
            $signedOut = (bool) $this->option('sign-out');
            if ($signedOut) {
                $invited = $change->signEverybodyOut();
                $this->line("Everybody signs in again. Open invitations that ended: {$invited}");
            }
            foreach (Tenant::query()->get() as $tenant) {
                $context->run($tenant, fn () => app(AuditLog::class)->record('core.key_changed', null, ['new_key' => $new, 'signed_out' => $signedOut]));
            }
            $change->finish();
        } finally {
            $installation->unlock($lock);
        }

        $this->line('Leave the old key in APP_PREVIOUS_KEYS: the audit log and sealed reports of before are checked with it.');
        $this->line('Put a copy of .env into the password vault now. A backup needs the .env of its day.');
        if ($new) {
            $this->line('In ten minutes, run it once more with --values-only: it also takes what was just being saved with the old key.');
        }

        return self::SUCCESS;
    }
}
