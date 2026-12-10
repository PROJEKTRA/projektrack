<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Models\User;
use App\Modules\TenantModules;
use Modules\Projects\Contracts\ProjectOrigin;

final class QuoteOrigin implements ProjectOrigin
{
    public function __construct(private readonly TenantModules $modules) {}

    public function of(string $projectId, User $viewer): ?array
    {
        if (! $this->modules->isEnabled('quotes') || ! $viewer->can('quotes.view')) {
            return null;
        }
        $quote = Quote::query()->where('project_id', $projectId)->first();

        return $quote === null ? null : ['label' => $quote->number, 'href' => route('quotes.show', $quote->id, absolute: false)];
    }
}
