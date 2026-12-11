<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

use App\Modules\TenantModules;

/** Where modules register their part of project templates, in the order they are made. */
final class TemplateParts
{
    /** @var array<string, class-string<TemplatePart>> by module */
    private array $parts = [];

    /** @param class-string<TemplatePart> $part */
    public function add(string $module, string $part): void
    {
        $this->parts[$module] = $part;
    }

    /** @return array<string, TemplatePart> of the modules that are switched on */
    public function all(): array
    {
        $found = [];
        foreach ($this->parts as $module => $class) {
            $part = app(TenantModules::class)->isEnabled($module) ? app()->make($class) : null;
            if ($part instanceof TemplatePart) {
                $found[$module] = $part;
            }
        }

        return $found;
    }
}
