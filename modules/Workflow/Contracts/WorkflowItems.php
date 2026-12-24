<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Workflow\Contracts;

/**
 * The items that run on workflows, answered by the module that owns them.
 */
interface WorkflowItems
{
    /** @return array<string, int> items per status of a workflow */
    public function countByStatus(string $workflowId): array;

    /** Whether a workflow is used, also by a project without items yet. */
    public function uses(string $workflowId): bool;

    /** @return array<string, string> what a transition can ask for besides Workflow::REQUIRE, key => name */
    public function needs(): array;

    /**
     * Follow a newly published version: every item gets the status given for
     * its present one, with the category of that status. Runs inside the
     * transaction that publishes.
     *
     * @param  array<string, array{status: string, category: string}>  $map  by present status
     */
    public function follow(string $workflowId, array $map, string $actorId): void;
}
