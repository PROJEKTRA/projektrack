<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Authorization\PortalEntry;
use App\Modules\TenantModules;

/** "Ideas" in the menu of the portal, where the visitor has something to read or to write (S-2071). */
final readonly class PortalIdeasEntry implements PortalEntry
{
    public function __construct(private TenantModules $modules, private PortalIdeas $ideas) {}

    public function entry(): ?array
    {
        return $this->modules->isEnabled('product') && $this->ideas->isThere() ? ['href' => '/portal/ideas', 'text' => __('product:portal.nav')] : null;
    }
}
