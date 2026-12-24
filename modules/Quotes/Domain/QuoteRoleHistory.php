<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use Modules\Rates\Contracts\JobRoleUse;

/** The quote lines that keep a work role from being deleted (S-1746). */
final class QuoteRoleHistory implements JobRoleUse
{
    public function history(array $roleIds, array $held, array $inProjects = []): array
    {
        $counts = [];
        foreach (QuoteLine::query()->whereIn('job_role_id', $roleIds)->toBase()->select('job_role_id')->selectRaw('count(*) as uses')->groupBy('job_role_id')->get() as $row) {
            if (is_string($row->job_role_id) && is_numeric($row->uses)) {
                $counts[$row->job_role_id]['quote_lines'] = (int) $row->uses;
            }
        }

        return $counts;
    }

    public function assignments(array $roleIds): array
    {
        return [];
    }

    public function release(string $roleId): array
    {
        return [];
    }
}
