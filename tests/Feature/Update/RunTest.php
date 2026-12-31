<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Backup\BackupFile;
use Tests\Support\SmallSite;

require_once __DIR__.'/helpers.php';

/*
 * S-1878 to S-1880: the process that exchanges the files, run for real by the
 * scheduler of a small installation in a folder of its own, with a web server.
 * With the whole program and a database: tests/amp/update.sh.
 */

beforeEach(function () {
    $this->site = SmallSite::make($this->app);
    config(['backup.public_key' => BackupFile::generateKeys()['public']]);
    $this->site->start();
    $this->before = $this->site->program();
    $this->site->release('0.31.1', ['config/new.php' => '<?php']);
    $this->site->ask(updateOperator());
});

afterEach(fn () => $this->site->remove());

/** The version before runs again, with the data of before, and everybody can work. */
function expectAsBefore(SmallSite $site, array $before): void
{
    expect($site->program())->toBe($before)
        ->and($site->read('storage/data'))->toBe('as before')
        ->and(is_file($site->path('storage/framework/maintenance.php')))->toBeFalse()
        ->and($site->page())->toBe('0.31.0')
        ->and($site->read('.env'))->toBe('APP_KEY=synthetic')
        ->and(is_file($site->path('storage/update/due')))->toBeFalse();
}

it('S-1879 exchanges the files, changes the database and opens the pages with the new version', function () {
    expect($this->site->cron())->toBe(0)->and($this->site->state()['phase'])->toBe('done')
        // The order of the steps; only the exchange lets the new version speak.
        ->and($this->site->calls())->toBe(['0.31.0 prepare', '0.31.0 projektrack:backup', '0.31.0 snapshot', '0.31.1 migrate', '0.31.1 finish'])
        ->and($this->site->page())->toBe('0.31.1')->and($this->site->read('storage/data'))->toBe('changed');
    $now = $this->site->program();
    expect($now)->toHaveKeys(['config/new.php', 'public/build/0.31.1.js', '.env'])->not->toHaveKeys(['public/build/old.js', 'public/build/0.31.0.js', 'app/OnlyOld.php', 'artisan.next'])
        // What the host put there stays.
        ->and($now['public/.well-known/acme'])->toBe($this->before['public/.well-known/acme'])->and($now['.env'])->toBe($this->before['.env'])
        ->and($this->site->read('artisan'))->toContain('// 0.31.1')->and($this->site->read('VERSION'))->toBe("0.31.1\n")
        ->and(is_file($this->site->path('storage/framework/maintenance.php')))->toBeFalse()->and(is_file($this->site->path('storage/update/due')))->toBeFalse();
    // The next run of the scheduler is one like any other.
    $this->site->cron();
    expect($this->site->calls())->toHaveCount(6)->and($this->site->calls()[5])->toBe('0.31.1 schedule:run');
});

it('S-1879 shows everybody the page for maintenance, without a name, and lets nobody in between', function () {
    $this->site->cron();
    $seen = json_decode((string) $this->site->read('storage/seen.json'), true);
    $headers = strtolower(implode("\n", $seen['headers']));
    expect($seen['headers'][0])->toContain('503')->and($headers)->toContain('x-robots-tag: noindex')->toContain('content-security-policy: ')->toContain('retry-after')->not->toContain('x-update-version')
        ->and($seen['page'])->toContain('<html')->not->toContain('0.31')->and(preg_match('/projektra|laravel/i', $seen['page'].$headers))->toBe(0)
        // The installer is refused, and another run of the scheduler does nothing.
        ->and($seen['installer'])->toBeFalse()->and($seen['cron'])->toBe(0)->and(implode($this->site->calls()))->not->toContain('schedule:run');
});

it('S-1879 waits until the web server forgets the old files', function () {
    $this->site->write('storage/stale', '2');
    expect($this->site->cron())->toBe(0)->and($this->site->state()['phase'])->toBe('done')->and($this->site->read('storage/stale'))->toBe('0');
});

it('S-1879 opens nothing for a wrong code', function () {
    copy(app_path('Update/maintenance.php'), $this->site->path('storage/framework/maintenance.php'));
    $ask = fn (string $code): string => $this->site->page('X-Update-Code: '.$code);
    expect($ask('wrong'))->toContain('<html')->and($ask(''))->toContain('<html')->and($ask($this->site->state()['code']))->toBe('0.31.0');
});

it('S-1879 lets jobs that run end first', function () {
    $file = $this->site->path('storage/framework/schedule.lock');
    $calls = $this->site->path('storage/calls');
    $job = proc_open([PHP_BINARY, '-r', '$l = fopen($argv[1], "c"); flock($l, LOCK_SH); touch($argv[2]); sleep(3); file_put_contents($argv[2], "the job ended\n", FILE_APPEND);', $file, $calls], [], $pipes);
    while (! is_file($calls)) {
        usleep(50_000);
        clearstatcache();
    }
    $this->site->cron();
    proc_close($job);
    expect($this->site->calls()[0])->toBe('the job ended')->and($this->site->state()['phase'])->toBe('done');
});

it('S-1879 runs one update at a time', function () {
    $lock = fopen($this->site->path('storage/update/lock'), 'c');
    flock($lock, LOCK_EX);
    expect($this->site->cron())->toBe(0)->and($this->site->calls())->toBe([])->and($this->site->state()['phase'])->toBe('requested');
    fclose($lock);
});

it('S-1879 also runs where the host took functions away', function () {
    expect($this->site->cron('-d', 'disable_functions=set_time_limit,ignore_user_abort,curl_exec', 'artisan', 'schedule:run'))->toBe(0)
        ->and($this->site->said)->not->toContain('Fatal')->and($this->site->state()['phase'])->toBe('done');
});

it('S-1879 runs nothing from the storage in the Docker stack', function () {
    $_ENV['PROJEKTRACK_STACK'] = 'docker';
    try {
        $this->site->cron();
    } finally {
        unset($_ENV['PROJEKTRACK_STACK']);
    }
    expect($this->site->state()['phase'])->toBe('requested')->and($this->site->calls())->toBe(['0.31.0 schedule:run']);
});

it('S-1879 says once an hour when somebody else takes the turn of the scheduler', function () {
    unlink($this->site->path('storage/update/due'));
    $lock = fopen($this->site->path('storage/framework/schedule.lock'), 'c');
    flock($lock, LOCK_EX);
    $this->site->cron();
    $this->site->cron();
    fclose($lock);
    expect($this->site->calls())->toBe([])->and(substr_count((string) $this->site->read('storage/logs/schedule.log'), 'schedule.lock'))->toBe(1);
});

it('S-1880 takes itself back when a step fails', function (string $file, string $step, bool $changed) {
    $this->site->write('storage/'.$file, '');
    $this->site->cron();
    $state = $this->site->state();
    expect($state['phase'])->toBe('failed')->and($state['failed'])->toBe($step)->and($state['told'])->toBeTrue();
    expectAsBefore($this->site, $this->before);
    $calls = $this->site->calls();
    expect(end($calls))->toBe('0.31.0 report')->and(in_array('0.31.0 put-back', $calls, true))->toBe($changed);
    if (in_array($step, ['prepare', 'backup'], true)) {
        // Nobody was kept from working.
        expect($state)->not->toHaveKey('closed');
    }
})->with([
    'the release cannot be unpacked' => ['fail-prepare', 'prepare', false],
    'the backup' => ['fail-projektrack_backup', 'backup', false],
    'the snapshot' => ['fail-snapshot', 'snapshot', false],
    'the files' => ['fail-exchange-public_index.php', 'exchange', false],
    'the database' => ['fail-migrate', 'migrate', true],
    'the new version answers with an error' => ['fail-web', 'check', true],
]);

it('S-1880 goes back with the next run of the scheduler when the process was ended', function (string $place, bool $goesOn = false) {
    $this->site->write('storage/kill-'.$place, '');
    expect($this->site->cron())->toBe(137)->and(is_file($this->site->path('storage/kill-'.$place)))->toBeFalse();
    // Without a class or a file of the new version, whatever is there now.
    $this->site->cron();
    if ($goesOn) {
        expect($this->site->state()['phase'])->toBe('done')->and($this->site->page())->toBe('0.31.1');

        return;
    }
    expect($this->site->state()['phase'])->toBe('failed');
    expectAsBefore($this->site, $this->before);
})->with([
    ...array_map(fn (string $place): array => [$place], ['before-prepare', 'after-prepare', 'before-backup', 'after-backup', 'before-close', 'after-close', 'before-snapshot', 'after-snapshot', 'before-exchange', 'exchange-public_index.php', 'half-app', 'half-public_build', 'half-composer.json', 'after-exchange', 'before-migrate', 'after-migrate', 'before-check', 'after-check']),
    // From here the new version is known to be well.
    ['finish', true],
]);

it('S-1880 goes on with going back when that is ended too', function (string $place) {
    $this->site->write('storage/fail-migrate', '');
    $this->site->write('storage/kill-undo-'.$place, '');
    expect($this->site->cron())->toBe(137);
    $this->site->cron();
    expect($this->site->state()['phase'])->toBe('failed');
    expectAsBefore($this->site, $this->before);
})->with(['app', 'config', 'public_index.php', 'artisan']);

it('S-1880 keeps the pages closed when going back fails as well, and says what to do', function () {
    $this->site->write('storage/fail-migrate', '');
    $this->site->write('storage/fail-put-back', '');
    foreach (range(1, 4) as $i) {
        $this->site->cron();
    }
    $state = $this->site->state();
    expect($state['phase'])->toBe('stuck')->and($state['help'])->toContain('php storage/update/run.php back')
        ->and(is_file($this->site->path('storage/framework/maintenance.php')))->toBeTrue()->and($this->site->read('storage/data'))->toBe('half')->and($this->site->read('storage/kept'))->toBe('as before');
    // The scheduler starts no job in a half changed database.
    $calls = $this->site->calls();
    $this->site->cron();
    expect($this->site->calls())->toBe($calls);

    unlink($this->site->path('storage/fail-put-back'));
    expect($this->site->cron('storage/update/run.php', 'back'))->toBe(0)->and($this->site->said)->toContain('Version 0.31.0 runs again.');
    expectAsBefore($this->site, $this->before);
});

it('S-1880 writes no data and no password into the file with the state or the log', function () {
    $this->site->write('storage/fail-migrate', '');
    $this->site->cron();
    $state = $this->site->state();
    expect(array_keys($state))->toEqualCanonicalizing(['id', 'from', 'to', 'phase', 'by', 'requested', 'code', 'url', 'started', 'step', 'entries', 'closed', 'changed', 'failed', 'attempts', 'opened', 'finished', 'told'])
        ->and($this->site->read('storage/logs/update.log'))->toContain('Failed: migrate')->toContain('It failed.')->not->toContain('synthetic');
});

it('S-1878 goes back to the version before after people have worked', function () {
    $this->site->cron();
    $this->site->write('storage/data', 'worked with the new one');
    $this->site->state(['phase' => 'back', 'by_hand' => true, 'attempts' => 0]);
    touch($this->site->path('storage/update/due'));
    expect($this->site->cron())->toBe(0);
    expectAsBefore($this->site, $this->before);
    // Nobody works on while the data is put back.
    expect($this->site->calls())->toContain('0.31.0 put-back')->and($this->site->read('storage/seen-back'))->toContain('503')
        ->and($this->site->state())->toMatchArray(['phase' => 'failed', 'told' => true]);
});
