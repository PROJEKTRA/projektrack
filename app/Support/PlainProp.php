<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Support;

use JsonSerializable;

/**
 * Many rows of plain values for a page. Inertia looks at every single value of an array for closures and
 * lazy props, which takes longer than reading a thousand rows; an object it opens once and leaves alone.
 */
final readonly class PlainProp implements JsonSerializable
{
    /** @param  array<array-key, mixed>  $rows  no closures and no lazy props in it */
    public function __construct(private array $rows, private bool $opened = false) {}

    /** @return self|array<array-key, mixed> */
    public function jsonSerialize(): self|array
    {
        return $this->opened ? $this->rows : new self($this->rows, true);
    }
}
