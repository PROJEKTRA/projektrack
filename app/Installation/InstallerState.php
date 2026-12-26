<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Installation;

/**
 * Who may use the pages of the installer, and how far they are (S-1874).
 * There is no database and no session yet, so both stand in two files of
 * storage/app that only their owner can read: the code for the person, and
 * the hash of what the browser got for it, the wrong tries and the steps
 * done. Every change holds the lock of the second file.
 */
class InstallerState
{
    private const int TRIES = 5;

    private const int WAIT = 15 * 60;

    private const int VALID = 24 * 3600;

    /** Without letters and digits that look like others: 100 bits in 20 of them. */
    private const string LETTERS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /** As it is named on the page. */
    public const string CODE_FILE = 'storage/app/install-code.txt';

    public function codeFile(): string
    {
        return storage_path('app/install-code.txt');
    }

    private function file(): string
    {
        return storage_path('app/install-state.json');
    }

    /** Makes the code when there is none or the last one is a day old. False when the folder cannot be written. */
    public function ready(): bool
    {
        return $this->change(function (array $state): array {
            $made = $state['made'] ?? null;
            if (is_file($this->codeFile()) && is_int($made) && now()->getTimestamp() - $made < self::VALID) {
                return $state;
            }
            $letters = '';
            for ($i = 0; $i < 20; $i++) {
                $letters .= self::LETTERS[random_int(0, strlen(self::LETTERS) - 1)];
            }
            $mask = umask(0077);
            // A new file: an old one could have been made readable for others.
            @unlink($this->codeFile());
            $written = @file_put_contents($this->codeFile(), implode('-', str_split($letters, 5))."\n");
            umask($mask);

            // The steps done stay; who had the old code is asked again.
            return $written === false ? $state : ['made' => now()->getTimestamp(), 'tries' => 0, 'wait' => 0, 'browser' => null] + $state;
        }) && is_file($this->codeFile());
    }

    /** Seconds until a code is taken again, 0 when now. */
    public function waits(): int
    {
        $wait = $this->read()['wait'] ?? 0;

        return is_int($wait) ? max(0, $wait - now()->getTimestamp()) : 0;
    }

    /** What the browser keeps for the right code, null for a wrong one or while it waits. */
    public function enter(#[\SensitiveParameter] string $code): ?string
    {
        $given = (string) preg_replace('/[^A-Z0-9]/', '', strtoupper($code));
        $token = null;
        $this->change(function (array $state) use ($given, &$token): array {
            $wait = $state['wait'] ?? 0;
            if (! is_int($wait) || $wait > now()->getTimestamp()) {
                return $state;
            }
            $right = str_replace('-', '', trim((string) @file_get_contents($this->codeFile())));
            if ($right !== '' && hash_equals($right, $given)) {
                $token = bin2hex(random_bytes(32));

                return ['tries' => 0, 'browser' => hash('sha256', $token)] + $state;
            }
            $tries = (is_int($state['tries'] ?? null) ? $state['tries'] : 0) + 1;

            return ($tries >= self::TRIES ? ['tries' => 0, 'wait' => now()->getTimestamp() + self::WAIT] : ['tries' => $tries]) + $state;
        });

        return $token;
    }

    /** Whether the browser entered the code that is valid now. */
    public function knows(#[\SensitiveParameter] string $token): bool
    {
        $browser = $this->read()['browser'] ?? null;

        return is_string($browser) && hash_equals($browser, hash('sha256', $token));
    }

    public function get(string $step): mixed
    {
        return $this->read()[$step] ?? null;
    }

    /** @param  array<string, mixed>  $steps */
    public function set(array $steps): bool
    {
        return $this->change(fn (array $state): array => $steps + $state);
    }

    /** Whether the pages were ever used here; no reading of a file. */
    public function exists(): bool
    {
        return is_file($this->file());
    }

    public function forget(): void
    {
        @unlink($this->codeFile());
        @unlink($this->file());
    }

    /** @return array<array-key, mixed> */
    private function read(): array
    {
        $file = $this->exists() ? @fopen($this->file(), 'r') : false;
        if ($file === false) {
            return [];
        }
        flock($file, LOCK_SH);
        $state = json_decode((string) stream_get_contents($file), true);
        fclose($file);

        return is_array($state) ? $state : [];
    }

    /** @param  \Closure(array<array-key, mixed>): array<array-key, mixed>  $change */
    private function change(\Closure $change): bool
    {
        $mask = umask(0077);
        $file = @fopen($this->file(), 'c+');
        umask($mask);
        if ($file === false) {
            return false;
        }
        flock($file, LOCK_EX);
        $state = json_decode((string) stream_get_contents($file), true);
        $state = is_array($state) ? $state : [];
        $new = $change($state);
        $written = true;
        if ($new !== $state) {
            $content = json_encode($new, JSON_THROW_ON_ERROR);
            rewind($file);
            $written = ftruncate($file, 0) && fwrite($file, $content) === strlen($content);
        }
        fclose($file);

        return $written;
    }
}
