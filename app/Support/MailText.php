<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Support;

/** Words a person typed for a mail. */
final class MailText
{
    /**
     * One typed line, so that Markdown reads it as text. Only what would become
     * formatting or a link gets a backslash: the plain text part of the mail
     * shows them, and amounts must stay readable.
     */
    public static function line(string $line): string
    {
        return (string) preg_replace(['/([\\\\`*_\[\]<>#|~])/', '/^([-+=])/', '/^(\d+)([.)])/'], ['\\\\$1', '\\\\$1', '$1\\\\$2'], trim($line));
    }
}
