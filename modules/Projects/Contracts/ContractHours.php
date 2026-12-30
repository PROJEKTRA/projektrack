<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

use App\Models\User;

/** The hours planned for a whole contract in the month or quarter of today (S-1908), for pages of other modules. For staff only. */
interface ContractHours
{
    /**
     * Null: nothing planned, or nothing the person should know. Who may not see budgets and does not lead the project reads no hours ("periods" is
     * null), only whom to ask once they are used up ("ask", '' when nobody leads the project). A contract that has ended, is
     * closed or has not started has no hours, for everybody.
     *
     * @return array{contract: string, not_running: array{why: string, on: string|null}|null, periods: list<array{period: string, from: string|null, to: string|null, minutes: int, used_minutes: int, waiting_minutes: int|null, left_minutes: int, part: bool}>|null, ask: string|null}|null
     */
    public function of(string $contractId, User $user): ?array;
}
