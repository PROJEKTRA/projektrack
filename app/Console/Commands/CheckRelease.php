<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Console\Commands;

use App\Update\ReleaseCheck;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Checks the release in storage/releases for the page of the updates (S-1877). */
class CheckRelease extends Command
{
    protected $signature = 'projektrack:update:check {--requested : Run only when an administrator asked for it}';

    protected $description = 'Check whether the release in storage/releases can be taken into use';

    public function handle(ReleaseCheck $check): int
    {
        $web = Cache::pull(ReleaseCheck::REQUESTED_KEY);
        if ($this->option('requested') === true && ! is_array($web)) {
            return self::SUCCESS;
        }
        Cache::put(ReleaseCheck::RUNNING_KEY, true, now()->addMinutes(15));
        try {
            $result = $check->run(is_array($web) && is_string($web['php'] ?? null) ? $web['php'] : PHP_VERSION, is_array($web) && is_int($web['user'] ?? null) ? $web['user'] : null);
        } finally {
            Cache::forget(ReleaseCheck::RUNNING_KEY);
        }
        foreach ($result['problems'] as $problem) {
            $this->error(Str::of(__('core:updates.problem.'.$problem['key'], $problem['args']))->replaceMatches('/[\x{2066}-\x{2069}]/u', '')->toString());
        }
        if ($result['problems'] === []) {
            $this->info(__('core:updates.release.fits', ['from' => $result['from'], 'to' => $result['to']]));
        }

        return $result['problems'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
