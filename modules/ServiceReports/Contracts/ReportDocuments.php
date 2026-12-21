<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Contracts;

use App\Models\User;

/**
 * Approved reports as documents, for a module that shows them to a customer.
 *
 * @phpstan-type ReportDocument array{id: string, label: string, project_id: string, from: string, to: string, locale: string, with_amounts: bool, hash: string, current: bool}
 * @phpstan-type ReportPage array{title: string, seller: string, buyer: string, facts: list<array{label: string, value: string}>, columns: list<array{label: string, number: bool}>, rows: list<list<string>>, totals: list<array{label: string, value: string}>}
 */
interface ReportDocuments
{
    /** The newest approved reports read at once. */
    public const int LIMIT = 200;

    /**
     * Approved reports the user may see, with a further permission in their
     * project, newest first. "current" is false when the time changed since or
     * a newer version exists.
     *
     * @return list<ReportDocument>
     */
    public function approved(User $user, string $permission): array;

    /**
     * One of them; a report that is not approved or that the user may not see
     * is missing (404).
     *
     * @return ReportDocument
     */
    public function get(string $reportId, User $user, string $permission): array;

    /**
     * An approved report without a user, for a link made for it; locked until
     * the transaction ends when asked for.
     *
     * @return ReportDocument|null
     */
    public function find(string $reportId, bool $lock = false): ?array;

    /**
     * The sealed content in the words and formats of the report.
     *
     * @return ReportPage
     */
    public function page(string $reportId): array;

    /** @return array{name: string, bytes: string} the PDF stored at the approval */
    public function pdf(string $reportId): array;

    /** The stored PDF prints an hour budget the user may not see, so they may not hand it to a customer (BL-124). */
    public function closedTo(string $reportId, User $user): bool;
}
