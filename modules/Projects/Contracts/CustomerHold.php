<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

/**
 * A module that keeps things of the customer in a project, which must not become those of another customer when the
 * project changes hands. Implementations are tagged with TAG.
 */
interface CustomerHold
{
    public const string TAG = 'projects.customer_holds';

    /** Why the project cannot belong to this customer, in words for who changes it; null when it can. */
    public function against(string $projectId, string $companyId): ?string;
}
