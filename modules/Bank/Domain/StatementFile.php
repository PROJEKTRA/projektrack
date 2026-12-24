<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Domain;

/**
 * Chooses the reader by what the file is: XML is CAMT.053, text with tagged fields is MT940, any other text is CSV read with the columns the person chose (S-1727).
 *
 * @phpstan-import-type Statement from Camt053
 */
final class StatementFile
{
    /**
     * @param  array<array-key, mixed>|null  $mapping  the columns of a CSV file; without them a CSV file is refused with a request for them
     * @return array{format: string, statements: list<Statement>}
     */
    public static function parse(string $content, ?array $mapping = null, string $currency = ''): array
    {
        if (strlen($content) > Camt053::MAX_BYTES) {
            throw new StatementRefused('file_size');
        }
        if (str_starts_with(ltrim($content, "\xEF\xBB\xBF \t\r\n"), '<')) {
            return ['format' => 'camt053', 'statements' => Camt053::parse($content)];
        }
        if (preg_match('/^:20:/m', $content) === 1) {
            return ['format' => 'mt940', 'statements' => Mt940::parse($content)];
        }
        if ($mapping === null) {
            throw new StatementRefused('csv_mapping');
        }

        return ['format' => 'csv', 'statements' => Csv::parse($content, Csv::mapping($mapping), $currency)];
    }
}
