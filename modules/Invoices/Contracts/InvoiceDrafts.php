<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Contracts;

use App\Models\User;

/**
 * Lets other modules draft an invoice; a person checks and issues it.
 */
interface InvoiceDrafts
{
    /**
     * A draft for an order of another module. It keeps its currency: in another one it would not fit the order.
     *
     * @param  list<array{description: string, quantity: string, unit: string, unit_price: string, rate_class: string}>  $lines
     * @param  bool  $inAdvance  the service period may still run when it is issued; the person is warned
     * @return string id of the draft
     */
    public function draft(string $companyId, string $from, string $to, array $lines, User $actor, bool $inAdvance = false): string;

    /**
     * A draft with agreed lines and discounts in the agreed currency, with the
     * reference of what was agreed. Nothing is recalculated but the tax.
     * Documents made from the same agreement are named beside it: "confirmation" and "delivery" numbers.
     *
     * @param  list<array{description: string, quantity: string, unit: string, unit_price: string, rate_class: string, discount_ppm: int}>  $lines
     * @param  array<'confirmation'|'delivery', string>  $documents
     * @return string id of the draft
     */
    public function agreed(string $companyId, string $from, string $to, string $currency, array $lines, int $discountPpm, string $reference, User $actor, ?string $projectId = null, array $documents = []): string;

    /** Whether a down payment can be written by this seller (S-1823). */
    public function downPayments(): bool;

    /**
     * A draft of a down payment for something agreed: a percent of it, or an amount.
     *
     * @param  array<string, int>  $sums  net minor units of what was agreed, by tax class
     * @param  string  $number  of the quote, named on the document
     * @return string id of the draft
     */
    public function downPayment(string $companyId, ?string $projectId, string $currency, array $sums, ?int $percentPpm, ?int $amountMinor, string $number, User $actor): string;

    /**
     * The invoice that stands for this one: itself, or the replacement of a
     * corrected one. Null when it was discarded or cancelled without one.
     */
    public function standing(string $invoiceId): ?string;

    /**
     * Which of these exist and are not cancelled, so that they stand for themselves.
     *
     * @param  list<string>  $invoiceIds
     * @return list<string>
     */
    public function live(array $invoiceIds): array;

    /** @return list<string> the tax cases of the draft with their rates ("case ppm") as they would be issued today */
    public function taxCases(string $invoiceId): array;

    /** The internal note of the invoice, never printed. */
    public function note(string $invoiceId, string $note, User $actor): void;

    /** @return array<string, string> what keeps a draft from being issued, key => text */
    public function problems(string $invoiceId): array;

    /** Throw a draft away; refused once it is issued. */
    public function discard(string $invoiceId, User $actor): void;

    /** @return array{status: string, currency: string, net_minor: int, paid: bool, settled: bool, void: bool, due_date: string|null}|null paid: issued and nothing open; settled: paid, and nothing given back; void: cancelled, or credited and refunded in full */
    public function state(string $invoiceId): ?array;
}
