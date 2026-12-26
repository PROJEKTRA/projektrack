<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Search;

/** One result of the global search: a title, a number or key, and where it opens. */
final readonly class SearchHit
{
    /** @param array{url: string, data: array<string, mixed>, done: string, undone: string}|null $action */
    public function __construct(
        public string $id,
        public string $title,
        public ?string $code,
        public string $url,
        /** What choosing it does in the palette in place of opening the address: a PUT of these data (S-1847). */
        public ?array $action = null,
    ) {}

    /** @return array{id: string, title: string, code: string|null, url: string, action?: array{url: string, data: array<string, mixed>, done: string, undone: string}} */
    public function toArray(bool $forPage = true): array
    {
        return ['id' => $this->id, 'title' => $this->title, 'code' => $this->code, 'url' => $this->url, ...($this->action === null || ! $forPage ? [] : ['action' => $this->action])];
    }
}
