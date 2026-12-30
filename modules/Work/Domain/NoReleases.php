<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use Modules\Work\Contracts\Releases;

/** Where no module has products. */
final class NoReleases implements Releases
{
    public function shown(): bool
    {
        return false;
    }

    public function choices(string $projectId): array
    {
        return [];
    }

    public function sized(string $projectId): bool
    {
        return false;
    }

    public function names(array $ids): array
    {
        return [];
    }

    public function initiative(array $issueIds): null
    {
        return null;
    }

    public function idea(string $issueId): null
    {
        return null;
    }

    public function order(string $projectId): null
    {
        return null;
    }

    public function problem(string $releaseId, string $projectId): string
    {
        return (string) __('work:errors.release');
    }
}
