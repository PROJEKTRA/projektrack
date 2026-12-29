<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Backup;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use RuntimeException;

/** Makes the keys for backups and writes the public ones into .env, once (S-1879). */
final class BackupKeys
{
    public function __construct(private readonly string $env) {}

    public static function set(): bool
    {
        return is_string(config('backup.public_key')) && config('backup.public_key') !== '';
    }

    /** @return array{secret: string, verify: string} what must not stay on the server */
    public function make(): array
    {
        $text = (string) @file_get_contents($this->env);
        // Never over a key that is there: the backups made with it could not be read any more.
        if (self::set() || preg_match('/^[ \t]*BACKUP_PUBLIC_KEY[ \t]*=[ \t]*[^\s#]/m', $text) === 1) {
            throw new RuntimeException('There is a key already.');
        }
        if ($text === '' || ! is_writable($this->env)) {
            throw new RuntimeException('.env cannot be written.');
        }
        $keys = BackupFile::generateKeys();
        foreach (['BACKUP_PUBLIC_KEY' => $keys['public'], 'BACKUP_SIGNING_KEY' => $keys['signing']] as $name => $value) {
            $count = 0;
            $text = (string) preg_replace("/^[ \t]*{$name}[ \t]*=.*$/m", "{$name}={$value}", $text, 1, $count);
            if ($count === 0) {
                $text = rtrim($text)."\n{$name}={$value}\n";
            }
        }
        File::replace($this->env, $text, fileperms($this->env) & 0777);
        if (app()->configurationIsCached()) {
            Artisan::call('config:clear');
        }

        return ['secret' => $keys['secret'], 'verify' => $keys['verify']];
    }
}
