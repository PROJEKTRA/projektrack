<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Authorization;

/** What an administrator is told about a right besides its name and explanation (S-1785). */
final readonly class PermissionInfo
{
    /** Why a right deserves a second look; "none" has no hint. */
    public const array RISKS = ['none', 'money', 'people', 'outside', 'final', 'security'];

    /**
     * @param  string  $risk  one of RISKS
     * @param  bool  $sensitive  it opens costs, rates, amounts or budgets
     * @param  list<string>  $needs  rights without which it does nothing
     * @param  bool  $project  a role in a project can give it for that project
     */
    public function __construct(
        public string $risk = 'none',
        public bool $sensitive = false,
        public array $needs = [],
        public bool $project = false,
    ) {}

    /**
     * @param  array<array-key, mixed>  $item
     */
    public static function read(array $item): ?self
    {
        $risk = $item['risk'] ?? 'none';
        $sensitive = $item['sensitive'] ?? false;
        $needs = $item['needs'] ?? [];
        $project = $item['project'] ?? false;
        if (array_diff(array_keys($item), ['risk', 'sensitive', 'needs', 'project']) !== [] || ! is_string($risk) || ! in_array($risk, self::RISKS, true)
            || ! is_bool($sensitive) || ! is_bool($project) || ! is_array($needs) || array_filter($needs, is_string(...)) !== $needs) {
            return null;
        }

        return new self($risk, $sensitive, array_values($needs), $project);
    }
}
