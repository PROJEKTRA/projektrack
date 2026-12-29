<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\SecondLook;

use App\Notifications\AppNotice;

/** Tells who may say yes that somebody asks, and who asked what the answer was. */
final class SecondLookNotice extends AppNotice
{
    /** @param 'asked'|'approved'|'refused' $what */
    public function __construct(private readonly string $module, private readonly string $what, private readonly string $document, private readonly string $name, private readonly string $link) {}

    public function type(): string
    {
        return "{$this->module}.second_look";
    }

    public function message(): string
    {
        return "core:second_look.notice.{$this->what}";
    }

    public function arguments(): array
    {
        return ['document' => $this->document, 'name' => $this->name];
    }

    public function url(): string
    {
        return $this->link;
    }
}
