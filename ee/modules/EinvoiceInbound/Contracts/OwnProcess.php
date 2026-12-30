<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Contracts;

use App\Models\Tenant;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Exception\ProcessSignaledException;

/** Reads the mails of one company in a process of its own: whatever a file or a mail server of one breaks, the others are read. */
final class OwnProcess
{
    /** Processes per company and run. */
    private const int TRIES = 10;

    /** @return string|null what the command said; null when it failed */
    public static function run(string $command, Tenant $tenant, int $seconds): ?string
    {
        $said = '';
        // Ends without a word when the memory is gone (255); the mail that did it is marked, so go on after it.
        for ($i = 0, $code = 255, $until = microtime(true) + $seconds; $i < self::TRIES && microtime(true) < $until && ! in_array($code, [0, 1], true); $i++) {
            try {
                // On the command line PHP often has no limit of memory: one PDF could take all the server has.
                $result = Process::path(base_path())->timeout(600)->run([PHP_BINARY, '-d', 'memory_limit=256M', 'artisan', $command, "--tenant={$tenant->slug}"]);
            } catch (ProcessTimedOutException) {
                // The rest of its mails wait for the next check, those of the others do not.
                break;
            } catch (ProcessSignaledException) {
                // Ended by the system, for example without memory: like 255.
                continue;
            }
            [$code, $said] = [$result->exitCode(), $result->output()];
        }

        return $code === 0 ? trim($said) : null;
    }
}
