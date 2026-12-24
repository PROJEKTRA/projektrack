<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use Modules\Invoices\Contracts\CatalogItems;

/** The catalogue for other modules (S-1739). */
class CatalogReader implements CatalogItems
{
    public function forDraft(string $locale, string $currency): array
    {
        return CatalogItem::forDraft($locale, $currency);
    }

    public function known(array $ids): array
    {
        $out = [];
        foreach (CatalogItem::query()->whereKey($ids)->get(['id']) as $item) {
            $out[] = $item->id;
        }

        return $out;
    }
}
