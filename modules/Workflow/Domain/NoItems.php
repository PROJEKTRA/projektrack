<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Workflow\Domain;

use Modules\Workflow\Contracts\WorkflowItems;

final class NoItems implements WorkflowItems
{
    /** @return array{} */
    public function countByStatus(string $workflowId): array
    {
        return [];
    }

    public function uses(string $workflowId): bool
    {
        return false;
    }

    /** @return array{} */
    public function needs(): array
    {
        return [];
    }

    public function follow(string $workflowId, array $map, string $actorId): void {}
}
