<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Console\Commands;

use App\Update\Place;
use App\Update\Updates;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use RuntimeException;

/** Takes an update back that turned out bad afterwards (S-1878). */
class UpdateBack extends Command
{
    protected $signature = 'projektrack:update:back {--to= : The version to go back to; answers the question, for a line of the scheduler that runs once}';

    protected $description = 'Go back to the version before the last update, with the data of then';

    public function handle(Updates $updates, Place $place): int
    {
        $last = $updates->last();
        if ($last === null) {
            $this->error('There is no update that can be taken back. That is possible for '.Updates::HOURS.' hours after an update, until it is confirmed as good.');

            return self::FAILURE;
        }
        $since = CarbonImmutable::createFromTimestamp($last['since'], config()->string('app.timezone'))->format('d.m.Y H:i T');
        $this->warn("Version {$last['to']} runs since {$since}. Everything that was entered, changed, issued or paid since then in all companies is lost when you go back to version {$last['from']}.");
        $this->warn('Accounts closed since then stay closed, and who changed the password since then sets a new one. Tokens, shared links, connected programs, passkeys and invitations of everybody end. Rights and other sign-in methods that were taken away since then are back: look at them afterwards. E-mails that were sent since then stay sent. The numbers of invoices issued since then are given again: each company gets the list, so that what its clients already have is entered again with the same number.');
        $typed = is_string($this->option('to')) ? $this->option('to') : $this->ask("Type the version to go back to ({$last['from']})");
        if ($typed !== $last['from']) {
            $this->error('Nothing was changed.');

            return self::FAILURE;
        }
        try {
            $updates->takeBack();
        } catch (RuntimeException) {
            $this->error('Another update runs now, or the way back was deleted a moment ago. Nothing was changed.');

            return self::FAILURE;
        }
        $code = $place->run();
        if ($code !== 0) {
            $this->error('It is not done yet. The next run of the scheduler goes on; storage/logs/update.log says why.');
        }

        return $place->leave($code);
    }
}
