<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/*
 * Runs an update and takes it back (S-1878 to S-1880). A copy of it lies in
 * storage/update, so it belongs to neither version. It loads no class and no
 * file of the program: whatever needs the program runs as a process of its
 * own. Every step is written down before it begins; when the process is ended
 * at any point, the next run of the scheduler (see artisan) finds that and
 * goes back.
 *
 *   php storage/update/run.php        go on with what is written down
 *   php storage/update/run.php back   go back once more after three failures
 */

const UPDATE_STEPS = ['prepare', 'backup', 'close', 'snapshot', 'exchange', 'migrate', 'check'];

/** How often going back is tried before the pages stay closed for good. */
const UPDATE_ATTEMPTS = 3;

/** @param array<string, mixed> $state */
function update_save(string $base, array $state): void
{
    $file = $base.'/storage/update/state.json';
    $mask = umask(0077);
    $out = @fopen($file.'.part', 'wb');
    umask($mask);
    $json = json_encode($state, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($out === false || fwrite($out, $json) !== strlen($json) || ! fsync($out) || ! fclose($out) || ! rename($file.'.part', $file)) {
        // Nothing goes on that is not written down; the next run goes back.
        throw new RuntimeException('The state of the update cannot be written. Is the disk full?');
    }
}

/** @return array<string, mixed>|null */
function update_state(string $base): ?array
{
    $state = json_decode((string) @file_get_contents($base.'/storage/update/state.json'), true);

    /** @var array<string, mixed>|null $state */
    return is_array($state) ? $state : null;
}

/** @param array<string, mixed> $state */
function update_word(array $state, string $key): string
{
    return is_string($state[$key] ?? null) ? $state[$key] : '';
}

/** @param array<string, mixed> $state */
function update_number(array $state, string $key): int
{
    return is_int($state[$key] ?? null) ? $state[$key] : 0;
}

function update_log(string $base, string $line, bool $talk = false): void
{
    $file = $base.'/storage/logs/update.log';
    $mask = umask(0077);
    @file_put_contents($file, gmdate('Y-m-d H:i:s').' '.$line."\n", FILE_APPEND);
    umask($mask);
    if ($talk) {
        echo $line."\n";
    }
}

/**
 * Waits for a lock and keeps it.
 *
 * @return resource|null
 */
function update_lock(string $file, int $seconds)
{
    $lock = @fopen($file, 'c');
    if ($lock === false) {
        return null;
    }
    // Nobody else on the server can hold it.
    @chmod($file, 0600);
    for ($end = time() + $seconds; ! flock($lock, LOCK_EX | LOCK_NB); usleep(500_000)) {
        if (time() >= $end) {
            fclose($lock);

            return null;
        }
    }

    return $lock;
}

/**
 * The program as a process of its own. What it says goes into the log.
 *
 * @param  list<string>  $arguments
 */
function update_child(string $base, string $script, array $arguments, bool $talk, int $seconds = 3600): bool
{
    $log = $base.'/storage/logs/update.log';
    $from = (int) @filesize($log);
    $process = @proc_open([PHP_BINARY, $base.'/'.$script, ...$arguments, '--no-interaction', '--no-ansi'], [['pipe', 'r'], ['file', $log, 'a'], ['file', $log, 'a']], $pipes, $base);
    if ($process === false) {
        update_log($base, 'PHP could not start a process.', $talk);

        return false;
    }
    fclose($pipes[0]);
    $end = time() + $seconds;
    do {
        usleep(200_000);
        $status = proc_get_status($process);
        if ($status['running'] && time() >= $end) {
            proc_terminate($process, 9);
            update_log($base, 'The process took too long and was ended.', $talk);
        }
    } while ($status['running'] && time() < $end + 10);
    proc_close($process);
    if ($talk) {
        echo (string) @file_get_contents($log, false, null, $from);
    }

    return ! $status['running'] && $status['exitcode'] === 0;
}

/**
 * Asks over the web which version answers and whether it is well: twice in a
 * row, as a web server can answer from several processes.
 *
 * @param  array<string, mixed>  $state
 * @return bool|null null when nothing answered at all
 */
function update_answers(array $state, string $version, int $seconds): ?bool
{
    $heard = null;
    $well = 0;
    for ($end = time() + $seconds; true; sleep(2)) {
        [$status, $answer] = update_ask(update_word($state, 'url').'/login', update_word($state, 'code'));
        if ($status > 0) {
            $heard = false;
        }
        $well = $status === 200 && $answer === $version ? $well + 1 : 0;
        if ($well === 2) {
            return true;
        }
        if (time() >= $end) {
            return $heard;
        }
    }
}

/** @return array{int, string} status (0: no answer) and the version it names */
function update_ask(string $url, string $code): array
{
    $version = '';
    if (! function_exists('curl_init') || ! function_exists('curl_exec')) {
        $context = stream_context_create(['http' => ['header' => 'X-Update-Code: '.$code, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30]]);
        $said = @file_get_contents($url, false, $context) === false ? [] : (http_get_last_response_headers() ?? []);
        foreach ($said as $line) {
            if (stripos($line, 'X-Update-Version:') === 0) {
                $version = trim(substr($line, 17));
            }
        }

        return [preg_match('#^HTTP/\S+ (\d+)#', $said[0] ?? '', $status) === 1 ? (int) $status[1] : 0, $version];
    }
    $curl = curl_init($url === '' ? 'http://localhost' : $url);
    if ($curl === false) {
        return [0, ''];
    }
    curl_setopt_array($curl, [
        CURLOPT_HTTPHEADER => ['X-Update-Code: '.$code],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HEADERFUNCTION => function ($curl, string $line) use (&$version): int {
            if (stripos($line, 'X-Update-Version:') === 0) {
                $version = trim(substr($line, 17));
            }

            return strlen($line);
        },
    ]);
    curl_exec($curl);

    return [(int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $version];
}

/** Moves something aside; two updates never meet the same name. */
function update_aside(string $base, string $path): bool
{
    $trash = $base.'/storage/update/trash';
    @mkdir($trash, 0700);

    return @rename($path, $trash.'/'.bin2hex(random_bytes(8)));
}

/** Where the name of a file that is being run cannot be given away, its content is replaced. */
function update_move(string $from, string $to): bool
{
    return @rename($from, $to) || (is_file($from) && @copy($from, $to) && @unlink($from));
}

/** Views made from the other version. */
function update_forget_views(string $base): void
{
    foreach (glob($base.'/storage/framework/views/*.php') ?: [] as $file) {
        @unlink($file);
    }
}

/**
 * @param  array<string, mixed>  $state
 * @return list<array{path: string, had: bool}>
 */
function update_entries(array $state): array
{
    $entries = [];
    foreach (is_array($state['entries'] ?? null) ? $state['entries'] : [] as $entry) {
        if (is_array($entry) && is_string($entry['path'] ?? null) && is_bool($entry['had'] ?? null)) {
            $entries[] = ['path' => $entry['path'], 'had' => $entry['had']];
        }
    }

    return $entries;
}

/**
 * The old files go to storage/update/old and the new ones take their place.
 * A single file is there at any moment, so public/index.php always answers.
 *
 * @param  array<string, mixed>  $state
 */
function update_exchange(string $base, array $state): bool
{
    [$new, $old] = [$base.'/storage/update/new', $base.'/storage/update/old'];
    if (! @mkdir($old.'/public', 0700, true) && ! is_dir($old.'/public')) {
        return false;
    }
    foreach (update_entries($state) as ['path' => $path, 'had' => $had]) {
        $here = $base.'/'.$path;
        if ($had) {
            $kept = is_dir($here) && ! is_link($here)
                ? @rename($here, $old.'/'.$path)
                : @copy($here, $old.'/'.$path.'.part') && @touch($old.'/'.$path.'.part', (int) filemtime($here)) && @rename($old.'/'.$path.'.part', $old.'/'.$path);
            if (! $kept) {
                return false;
            }
        }
        if (file_exists($new.'/'.$path) ? ! @rename($new.'/'.$path, $here) : (is_file($here) && ! @unlink($here))) {
            return false;
        }
    }
    update_forget_views($base);

    // The scheduler starts with "artisan": the one from before stays until the update is through.
    return @copy($base.'/artisan', $old.'/artisan') && @rename($new.'/artisan', $base.'/artisan.next');
}

/**
 * Can be run again from any point it was stopped at.
 *
 * @param  array<string, mixed>  $state
 */
function update_undo(string $base, array $state): bool
{
    $old = $base.'/storage/update/old';
    foreach ([...update_entries($state), ['path' => 'artisan', 'had' => true]] as ['path' => $path, 'had' => $had]) {
        $here = $base.'/'.$path;
        if ($had && file_exists($old.'/'.$path)) {
            if (is_dir($here) || is_dir($old.'/'.$path)) {
                if (file_exists($here) && ! update_aside($base, $here)) {
                    return false;
                }
            }
            if (! update_move($old.'/'.$path, $here)) {
                return false;
            }
        }
        if (! $had && file_exists($here) && ! update_aside($base, $here)) {
            return false;
        }
    }
    @unlink($base.'/artisan.next');
    update_forget_views($base);

    return true;
}

/** @param array<string, mixed> $state */
function update_close(string $base, array &$state): bool
{
    $state['closed'] = time();
    update_save($base, $state);

    return @copy($base.'/storage/update/maintenance.php', $base.'/storage/framework/maintenance.part') && @rename($base.'/storage/framework/maintenance.part', $base.'/storage/framework/maintenance.php');
}

/** @param array<string, mixed> $state */
function update_step(string $base, string $step, array &$state, bool $talk): bool
{
    $child = fn (string $script, string ...$arguments): bool => update_child($base, $script, array_values($arguments), $talk);
    switch ($step) {
        case 'prepare':
            if (! $child('artisan', 'projektrack:update:step', 'prepare')) {
                return false;
            }
            $entries = json_decode((string) @file_get_contents($base.'/storage/update/entries.json'), true);
            $state['entries'] = is_array($entries) ? $entries : [];
            update_save($base, $state);

            return $entries !== null && update_entries($state) !== [];
        case 'backup':
            return $child('artisan', 'projektrack:backup');
        case 'close':
            return update_close($base, $state);
        case 'snapshot':
            return $child('artisan', 'projektrack:update:step', 'snapshot');
        case 'exchange':
            return update_exchange($base, $state);
        case 'migrate':
            $state['changed'] = true;
            update_save($base, $state);

            return $child('artisan.next', 'projektrack:update:step', 'migrate');
        default:
            return update_answers($state, update_word($state, 'to'), 180) === true;
    }
}

/** @param array<string, mixed> $state */
function update_forward(string $base, array $state, bool $talk): int
{
    $state['phase'] = 'running';
    $state['started'] = time();
    foreach (UPDATE_STEPS as $step) {
        $state['step'] = $step;
        update_save($base, $state);
        update_log($base, 'Step: '.$step, $talk);
        if (! update_step($base, $step, $state, $talk)) {
            update_log($base, 'Failed: '.$step, $talk);
            $state['failed'] = $step;

            return update_back($base, $state, $talk);
        }
    }
    $state['phase'] = 'committed';
    $state['attempts'] = 0;
    update_save($base, $state);

    return update_finish($base, $state, $talk);
}

/**
 * The new version is well: from here it only goes forward.
 *
 * @param  array<string, mixed>  $state
 */
function update_finish(string $base, array $state, bool $talk): int
{
    if (is_file($base.'/artisan.next') && ! update_move($base.'/artisan.next', $base.'/artisan')) {
        update_log($base, 'The file artisan of the new version could not be put in its place; it lies there as artisan.next.', $talk);
    }
    @unlink($base.'/storage/framework/maintenance.php');
    $state['opened'] ??= time();
    $state['attempts'] = update_number($state, 'attempts') + 1;
    $state['finished'] ??= time();
    update_save($base, $state);
    // The entry in the audit log; the program runs also without it.
    if (! update_child($base, 'artisan', ['projektrack:update:step', 'finish'], $talk) && $state['attempts'] < UPDATE_ATTEMPTS) {
        return 1;
    }
    $state['phase'] = 'done';
    update_save($base, $state);
    @unlink($base.'/storage/update/due');
    update_log($base, 'Version '.update_word($state, 'to').' runs.', $talk);

    return 0;
}

/**
 * The version before, with the data of before.
 *
 * @param  array<string, mixed>  $state
 */
function update_back(string $base, array $state, bool $talk): int
{
    $state['phase'] = 'back';
    $state['attempts'] = update_number($state, 'attempts') + 1;
    if ($state['attempts'] > UPDATE_ATTEMPTS) {
        $state['phase'] = 'stuck';
        $state['help'] = 'Going back failed three times. The pages stay closed and the snapshot in storage/snapshots stays. Read storage/logs/update.log, remove the cause (often a full disk or a database that does not answer) and run: php storage/update/run.php back. Do not delete anything in storage/update or storage/snapshots, and do not open the pages by hand.';
        update_save($base, $state);
        update_log($base, $state['help'], $talk);

        return 1;
    }
    $state['help'] = 'The update is taken back now. When this stays for more than an hour, look whether the scheduler runs, and read storage/logs/update.log.';
    update_save($base, $state);
    update_log($base, 'Going back to version '.update_word($state, 'from').'.', $talk);
    // People work with the new version until now: nobody may write into data that is being put back.
    if (($state['by_hand'] ?? false) === true && ! is_file($base.'/storage/framework/maintenance.php') && ! update_close($base, $state)) {
        update_log($base, 'The pages could not be closed.', $talk);

        return 1;
    }
    if (! update_undo($base, $state)) {
        update_log($base, 'The files could not be put back.', $talk);

        return 1;
    }
    if (($state['changed'] ?? false) === true && ! update_child($base, 'artisan', ['projektrack:update:step', 'put-back'], $talk)) {
        update_log($base, 'The data could not be put back.', $talk);

        return 1;
    }
    if (isset($state['closed'])) {
        // A server that does not reach itself does not keep the pages closed; a wrong version does.
        if (update_answers($state, update_word($state, 'from'), 120) === false) {
            update_log($base, 'The web server does not answer with the version before.', $talk);

            return 1;
        }
        @unlink($base.'/storage/framework/maintenance.php');
        $state['opened'] = time();
    }
    $state['phase'] = 'failed';
    $state['attempts'] = 0;
    $state['finished'] = time();
    unset($state['help']);
    update_save($base, $state);

    return update_report($base, $state, $talk);
}

/**
 * Tells the operator, and deletes what is not needed any more.
 *
 * @param  array<string, mixed>  $state
 */
function update_report(string $base, array $state, bool $talk): int
{
    $state['attempts'] = update_number($state, 'attempts') + 1;
    update_save($base, $state);
    if (! update_child($base, 'artisan', ['projektrack:update:step', 'report'], $talk) && $state['attempts'] < UPDATE_ATTEMPTS) {
        return 1;
    }
    $state['told'] = true;
    update_save($base, $state);
    @unlink($base.'/storage/update/due');
    update_log($base, 'Version '.update_word($state, 'from').' runs again.', $talk);

    return 0;
}

/** @return int 0 when nothing is left to do */
function update_run(string $base, bool $again, bool $talk): int
{
    // One at a time; a second one leaves without a word.
    $mine = update_lock($base.'/storage/update/lock', 0);
    if ($mine === null) {
        return 0;
    }
    $state = update_state($base);
    $phase = $state === null ? '' : update_word($state, 'phase');
    if ($state === null || $phase === 'done' || ($phase === 'failed' && ($state['told'] ?? false) === true)) {
        @unlink($base.'/storage/update/due');

        return 0;
    }
    if ($phase === 'stuck') {
        if (! $again) {
            return 1;
        }
        $state['attempts'] = 0;
    }
    // Jobs that run now end first; no other run of the scheduler and no installation begins.
    $jobs = update_lock($base.'/storage/framework/schedule.lock', 900);
    $install = $jobs === null ? null : update_lock($base.'/storage/framework/install.lock', 900);
    if ($install === null) {
        update_log($base, 'Waiting for the jobs that run.', $talk);

        return 1;
    }
    if ($phase === 'running') {
        update_log($base, 'The update was ended in step '.update_word($state, 'step').'.', $talk);
        $state['failed'] ??= update_word($state, 'step');
        $state['stopped'] = true;
    }

    return match ($phase) {
        'requested' => update_forward($base, $state, $talk),
        'committed' => update_finish($base, $state, $talk),
        'failed' => update_report($base, $state, $talk),
        default => update_back($base, $state, $talk),
    };
}

// Hosts often take these two away, and a call of one that is gone would end every run of the scheduler.
if (function_exists('ignore_user_abort')) {
    ignore_user_abort(true);
}
if (function_exists('set_time_limit')) {
    set_time_limit(0);
}
// By hand it says what it does; under the scheduler the log says it.
$updateArguments = is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [];
$updateByHand = ($updateArguments[1] ?? '') !== 'schedule:run';
exit(update_run(dirname(__DIR__, 2), ($updateArguments[1] ?? '') === 'back', $updateByHand));
