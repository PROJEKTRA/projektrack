<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain\Pql;

use RuntimeException;

/**
 * A query that cannot be understood. The message is for the person who wrote it.
 */
final class PqlError extends RuntimeException
{
    public static function at(string $why, string $word = ''): self
    {
        return new self((string) __("work:pql.error.{$why}", ['word' => mb_substr($word, 0, 60)]));
    }
}
