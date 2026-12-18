<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/*
 * tests/upgrade/run.sh empties the database of the environment (migrate:fresh): it
 * must never start on a database that is not meant for it. The start tag below does
 * not exist, so whatever passes the guard stops at the first step and nothing is emptied.
 */

/** @param array<string, string|false> $env false removes a variable of this process from the script's */
function upgradeRun(array $env): Process
{
    $bash = (new ExecutableFinder)->find('bash');
    expect($bash)->not->toBeNull();

    $process = new Process([$bash, 'tests/upgrade/run.sh'], dirname(__DIR__, 2), ['UPGRADE_FROM' => 'v0.0.0-no-such-tag', ...$env]);
    $process->run();

    return $process;
}

it('refuses to empty a database whose name does not say it is for tests, outside of CI', function (): void {
    foreach (['projektrack', ''] as $database) {
        $run = upgradeRun(['DB_DATABASE' => $database, 'CI' => false]);

        expect($run->getExitCode())->toBe(2)
            ->and($run->getErrorOutput())->toContain('Refusing to run migrate:fresh');
    }
});

it('lets a database named for tests, or a run in CI, pass the guard', function (): void {
    foreach ([['DB_DATABASE' => 'projektrack_upgrade_test', 'CI' => false], ['DB_DATABASE' => 'projektrack', 'CI' => 'true']] as $env) {
        $run = upgradeRun($env);

        expect($run->getErrorOutput())->not->toContain('Refusing to run migrate:fresh');
    }
});
