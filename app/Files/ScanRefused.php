<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Files;

use Illuminate\Validation\ValidationException;

/**
 * An upload the malware scan refused: 'infected'; 'error' when the daemon could not judge this one file;
 * 'unavailable' or 'unreachable' when the daemon gave no usable answer, so that another try may work.
 */
final class ScanRefused extends ValidationException
{
    public string $reason = 'unavailable';

    /** @var array<string, string>|null what the audit log keeps of it: context, type and reason */
    public ?array $entry = null;

    public static function because(string $reason, string $field): self
    {
        $refused = self::withMessages([$field => __(match ($reason) {
            'infected' => 'core:files.error_infected',
            'error' => 'core:files.error_scan_error',
            default => 'core:files.error_scan_unavailable',
        })]);
        $refused->reason = $reason;

        return $refused;
    }

    /** The same refusal in other words. */
    public function saying(string $field, string $text): self
    {
        $refused = self::withMessages([$field => $text]);
        [$refused->reason, $refused->entry] = [$this->reason, $this->entry];

        return $refused;
    }
}
