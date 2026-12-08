<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Contracts;

use App\Models\User;

/**
 * Approved service reports as an invoice needs them (S-0961).
 *
 * @phpstan-type ReportLine array{package: string, role: string, rate: string, currency: string, minutes: int}
 * @phpstan-type InvoiceSource array{id: string, number: string, label: string, version: int, project_id: string, from: string, to: string, amounts: array<string, int>, lines: list<ReportLine>, entries: list<string>}
 */
interface ApprovedReports
{
    /**
     * An approved report version that is not outdated, with amounts and every
     * entry valued, locked until the transaction ends. The sealed lines with a
     * rate, and the ids of its billable entries. A report the user may not see
     * is missing (404); any other report is refused on "report_id".
     *
     * @return InvoiceSource
     */
    public function forInvoice(string $reportId, User $user): array;
}
