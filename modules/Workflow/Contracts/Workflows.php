<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Workflow\Contracts;

/**
 * The workflows of the current tenant, for modules whose items run on one.
 */
interface Workflows
{
    /** @return list<array{id: string, name: string}> */
    public function choices(): array;

    /** The workflow as published now; null when there is none. */
    public function find(string $id): ?Workflow;

    /** The workflow made from a shipped template, made now when the tenant has none yet. */
    public function standard(string $template): Workflow;
}
