<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Search;

/** One result of the global search: a title, a number or key, and where it opens. */
final readonly class SearchHit
{
    public function __construct(
        public string $id,
        public string $title,
        public ?string $code,
        public string $url,
    ) {}

    /** @return array{id: string, title: string, code: string|null, url: string} */
    public function toArray(): array
    {
        return ['id' => $this->id, 'title' => $this->title, 'code' => $this->code, 'url' => $this->url];
    }
}
