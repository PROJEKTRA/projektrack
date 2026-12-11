<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

use App\Modules\TenantModules;

/**
 * Where modules register what they bring to the plan of a project. A
 * switched-off module brings nothing.
 */
final class PlanSources
{
    /** @var array<string, array{string, class-string<PlanSource>}> by type */
    private array $sources = [];

    /** @param class-string<PlanSource> $source */
    public function add(string $module, string $type, string $source): void
    {
        $this->sources[$type] = [$module, $source];
    }

    /** @return array<string, PlanSource> */
    public function all(): array
    {
        $found = [];
        foreach ($this->sources as $type => [$module, $class]) {
            $source = app(TenantModules::class)->isEnabled($module) ? app()->make($class) : null;
            if ($source instanceof PlanSource) {
                $found[$type] = $source;
            }
        }

        return $found;
    }
}
