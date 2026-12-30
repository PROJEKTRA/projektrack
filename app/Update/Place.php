<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Update;

use Symfony\Component\Process\Process;
use Throwable;

/** The folder of the installation an update works on, and what the server allows there (S-1877). */
class Place
{
    /** Never exchanged: the settings and everything that was uploaded or written. */
    public const array KEPT = ['.env', 'storage'];

    public function __construct(public readonly string $base) {}

    /** The folder of the update itself, readable by its owner only. */
    public function work(): string
    {
        $folder = $this->base.'/storage/update';
        if (! is_dir($folder)) {
            @mkdir($folder, 0700, true);
        }
        // It comes with the release, readable for others.
        @chmod($folder, 0700);

        return $folder;
    }

    public function freeSpace(): int
    {
        $free = @disk_free_space($this->base);

        return $free === false ? PHP_INT_MAX : (int) $free;
    }

    /**
     * What run.php cannot do without and hosts take away; it guards the others itself.
     *
     * @return list<string> those that are missing here
     */
    public function missing(): array
    {
        return array_values(array_filter(['proc_open', 'proc_get_status', 'proc_terminate', 'proc_close', 'fsync', 'flock', 'umask', 'chmod', 'usleep', 'sleep'], fn (string $name): bool => ! function_exists($name)));
    }

    /** The scheduler and the update start PHP as a process of its own. */
    public function startsProcess(): bool
    {
        if (! function_exists('proc_open')) {
            return false;
        }
        try {
            return (new Process([PHP_BINARY, '-r', 'exit(0);']))->run() === 0;
        } catch (Throwable) {
            return false;
        }
    }

    /** Goes on with what is written down for the update, and says what it does. */
    public function run(): int
    {
        $process = proc_open([PHP_BINARY, $this->work().'/run.php'], [['file', 'php://stdin', 'r'], ['file', 'php://stdout', 'w'], ['file', 'php://stderr', 'w']], $pipes, $this->base);

        return $process === false ? 1 : proc_close($process);
    }

    /** The files of the program are others by now, so this process ends without another one of them. */
    public function leave(int $code): never
    {
        exit($code);
    }

    /**
     * Tries on an empty folder what the update does with those of the program:
     * move it from there into storage and back.
     *
     * @return string|null the folder that cannot be changed
     */
    public function movable(): ?string
    {
        foreach ([$this->base, $this->base.'/public'] as $folder) {
            $name = '.update-'.bin2hex(random_bytes(4));
            $moved = @mkdir("{$folder}/{$name}", 0700) && @rename("{$folder}/{$name}", "{$this->work()}/{$name}") && @rename("{$this->work()}/{$name}", "{$folder}/{$name}");
            foreach ([$folder, $this->work()] as $where) {
                @rmdir("{$where}/{$name}");
            }
            if (! $moved) {
                return $folder;
            }
        }
        // Moving a folder writes its entry "..", so each one has to be writable too.
        foreach ([...(glob($this->base.'/*', GLOB_ONLYDIR) ?: []), ...(glob($this->base.'/public/*', GLOB_ONLYDIR) ?: [])] as $folder) {
            if (! is_writable($folder)) {
                return $folder;
            }
        }

        return null;
    }
}
