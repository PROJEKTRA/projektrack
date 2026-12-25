<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Privacy;

use App\Models\SharedLink;

/** Links meant for an address (S-1783). The link stays until it ends, without the address. */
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
        return ['links' => array_values(SharedLink::query()->whereRaw('lower(recipient) = ?', [$email])->orderBy('id')->get()->map(fn (SharedLink $l): array => [
            'at' => $l->created_at?->toIso8601ZuluString(), 'until' => $l->expires_at->toIso8601ZuluString(), 'last_opened' => $l->last_accessed_at?->toIso8601ZuluString(),
        ])->all())];
    }

    public function forget(string $email): void
    {
        SharedLink::query()->whereRaw('lower(recipient) = ?', [$email])->update(['recipient' => null]);
    }
}
