<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Privacy;

use App\Models\SharedLink;
use App\Support\Lists;

/** Links meant for an address (S-1783). Where the address is no proof, the link ends and forgets it. */
final class ContactLinks implements ContactRecords
{
    public function area(): string
    {
        return 'links';
    }

    public function label(): string
    {
        return __('core:privacy.contact.links');
    }

    public function export(string $email): array
    {
        return ['links' => array_values(OneAddress::rows(SharedLink::query(), 'recipient', $email)->map(fn (SharedLink $l): array => [
            'at' => $l->created_at?->toIso8601ZuluString(), 'until' => $l->expires_at->toIso8601ZuluString(), 'last_opened' => $l->last_accessed_at?->toIso8601ZuluString(),
        ])->all())];
    }

    public function forget(string $email): void
    {
        $ids = Lists::strings(OneAddress::rows(SharedLink::query(), 'recipient', $email)->modelKeys());
        $proven = [];
        foreach (app()->tagged(ContactRecords::TAG) as $records) {
            $proven = $records instanceof ProvenLinks ? [...$proven, ...$records->proven($ids)] : $proven;
        }
        $gone = array_values(array_diff($ids, $proven));
        // Without its address no rule for sharing can judge a link, so it ends.
        SharedLink::query()->whereIn('id', $gone)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        SharedLink::query()->whereIn('id', $gone)->update(['recipient' => null]);
    }
}
