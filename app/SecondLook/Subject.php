<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\SecondLook;

use Illuminate\Database\Eloquent\Model;

/** What a second person is asked about: one document and what is to happen with it. */
final readonly class Subject
{
    /**
     * @param  string  $module  its setting "approval_from" and its right "approve" count
     * @param  string  $mark  a hash of all the person has to look at
     * @param  int  $amountMinor  what counts for the limit; its sign does not
     * @param  string  $name  the number of the document, or what stands for it
     * @param  list<string>  $authors  who wrote it and who changed it
     * @param  array<string, mixed>  $details
     * @param  int|null  $version  where a document has them
     */
    public function __construct(
        public string $module,
        public Model $record,
        public string $action,
        public string $mark,
        public int $amountMinor,
        public string $currency,
        public string $name,
        public string $url,
        public array $authors,
        public array $details = [],
        public ?int $version = null,
    ) {}
}
