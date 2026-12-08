<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Console;

use Illuminate\Database\Migrations\Migrator;

/**
 * Migrations of the database against those of this release, for
 * projektrack:install and a migrate by hand (BL-030, BL-047).
 */
final class MigrationState
{
    /** @return array{ran: list<string>, pending: list<string>, unknown: list<string>} */
    public static function of(Migrator $migrator): array
    {
        if (! $migrator->repositoryExists()) {
            return ['ran' => [], 'pending' => [], 'unknown' => []];
        }

        $known = array_keys($migrator->getMigrationFiles([database_path('migrations'), ...$migrator->paths()]));
        $ran = array_values(array_map(strval(...), $migrator->getRepository()->getRan()));

        return [
            'ran' => $ran,
            'pending' => array_values(array_diff($known, $ran)),
            'unknown' => array_values(array_diff($ran, $known)),
        ];
    }
}
