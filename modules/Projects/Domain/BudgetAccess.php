<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Authorization\Permissions;
use App\Authorization\ProjectMemberships;
use App\Models\User;

/** Which of many projects a person may see the budget of (projects.budget.view, BL-124). */
final class BudgetAccess
{
    public const string PERMISSION = 'projects.budget.view';

    public function __construct(
        private readonly Permissions $permissions,
        private readonly ProjectMemberships $memberships,
    ) {}

    /**
     * Asked once for all, then only for the projects the person is a member of.
     *
     * @param  array<array-key, string>  $ids
     * @return array<string, bool> by project id
     */
    public function of(User $user, array $ids): array
    {
        if ($this->permissions->allows($user, self::PERMISSION)) {
            return array_fill_keys($ids, true);
        }
        $member = array_flip($this->memberships->projectIds($user));
        $may = [];
        foreach ($ids as $id) {
            $may[$id] = isset($member[$id]) && $this->permissions->allows($user, self::PERMISSION, $id);
        }

        return $may;
    }
}
