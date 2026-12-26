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
 * @phpstan-type ReportLine array{package: string, role: string, rate: string, currency: string, minutes: int, surcharge: string|null, entry: string|null}
 * @phpstan-type InvoiceSource array{id: string, number: string, label: string, version: int, project_id: string, from: string, to: string, locale: string, amounts: array<string, int>, lines: list<ReportLine>, entries: list<string>}
 */
interface ApprovedReports
{
    /**
     * An approved report version that is not outdated and the last of its number,
     * with amounts and every entry valued, whose entries are those of its approval,
     * locked until the transaction ends. The sealed lines with a rate, and the ids
     * of its billable entries. A report the user may not see is missing (404); any
     * other report is refused on "report_id".
     *
     * @return InvoiceSource
     */
    public function forInvoice(string $reportId, User $user): array;

    /** Whether the version is still approved, not outdated and the last of its number. */
    public function isCurrent(string $reportId): bool;

    /**
     * What an issued invoice names: the label of the version, for example
     * "SR-2026-0012 v2", and the SHA-256 of its sealed content.
     *
     * @return array{label: string, hash: string}
     */
    public function reference(string $reportId): array;
}
