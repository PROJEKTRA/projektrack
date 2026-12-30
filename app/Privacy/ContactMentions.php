<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Privacy;

use App\Tenancy\TenantContext;

/**
 * Finds a contact without an account in texts, by the address and by the names the areas know. A name of one word does
 * not say who is meant: other people have it too, and so do things.
 */
final readonly class ContactMentions
{
    public function __construct(private TenantContext $tenant) {}

    /** @return list<string> */
    public function of(string $email): array
    {
        $names = [];
        foreach (app()->tagged(ContactRecords::TAG) as $records) {
            array_push($names, ...($records instanceof NamesContacts ? $records->names($email) : []));
        }

        return array_values(array_unique([$email, ...array_filter(array_map(trim(...), $names), fn (string $name): bool => preg_match('/\S\s+\S/u', $name) === 1)]));
    }

    /** What stands in place of the person. */
    public function former(): string
    {
        return trim(__('core:privacy.former_contact', ['number' => ''], $this->tenant->current()->default_locale));
    }
}
