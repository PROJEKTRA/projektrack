<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Automation\AutomationSource;
use App\Automation\Happened;
use App\I18n\Formats;

/** What products bring to rules (S-2067): a release is out. No step changes a product. */
final class ProductAutomation extends AutomationSource
{
    public function __construct(private readonly Formats $formats) {}

    public function triggers(): array
    {
        return [['key' => 'product.released', 'label' => 'product:auto.released', 'items' => null, 'permission' => 'product.view', 'settings' => [], 'values' => ['release.name', 'release.product', 'release.day']]];
    }

    public function released(Product $product, Release $release, string $actorId): void
    {
        event(new Happened('product.released', null, null, $actorId, [], [
            'release.name' => $release->label(), 'release.product' => $product->name, 'release.day' => $this->formats->for(null)->day((string) $release->released_on?->toDateString()),
        ]));
    }
}
