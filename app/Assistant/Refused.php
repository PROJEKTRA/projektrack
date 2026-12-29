<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Assistant;

use RuntimeException;

/** Why nothing can be proposed, in the words of the person. */
final class Refused extends RuntimeException
{
    /** @param 'cannot'|'not_allowed'|'no_match' $why */
    public function __construct(public readonly string $why, string $message = '')
    {
        parent::__construct($message);
    }

    /** @param string $text id of the string that says what was not found */
    public static function noMatch(string $text): self
    {
        $message = __($text);

        return new self('no_match', is_string($message) ? $message : '');
    }

    public static function notAllowed(): self
    {
        return new self('not_allowed');
    }
}
