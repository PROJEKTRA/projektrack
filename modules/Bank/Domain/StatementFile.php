<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Domain;

/**
 * Chooses the reader by what the file is: XML is CAMT.053, text with tagged fields is MT940 (S-1727).
 *
 * @phpstan-import-type Statement from Camt053
 */
final class StatementFile
{
    /** @return array{format: string, statements: list<Statement>} */
    public static function parse(string $content): array
    {
        if (str_starts_with(ltrim($content, "\xEF\xBB\xBF \t\r\n"), '<')) {
            return ['format' => 'camt053', 'statements' => Camt053::parse($content)];
        }

        return ['format' => 'mt940', 'statements' => Mt940::parse($content)];
    }
}
