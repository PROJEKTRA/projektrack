<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Automation\Domain;

use App\Notifications\AppNotice;

/**
 * Words a rule sends to a person, or trouble with a rule.
 */
class RuleNotice extends AppNotice
{
    /** @param array<string, scalar> $args */
    public function __construct(private readonly string $kind, private readonly string $text, private readonly array $args, private readonly ?string $link) {}

    public function type(): string
    {
        return $this->kind;
    }

    public function message(): string
    {
        return $this->text;
    }

    /** @return array<string, scalar> */
    public function arguments(): array
    {
        return $this->args;
    }

    public function url(): ?string
    {
        return $this->link;
    }
}
