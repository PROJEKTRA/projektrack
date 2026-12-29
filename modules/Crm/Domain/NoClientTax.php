<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Domain;

use Modules\Crm\Contracts\ClientTax;

final class NoClientTax implements ClientTax
{
    public function of(array $tax, ?array $address, string $companyId): ?array
    {
        return null;
    }

    public function ownVatId(): string
    {
        return '';
    }

    public function ownName(): string
    {
        return '';
    }
}
