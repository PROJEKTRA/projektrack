<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Contracts;

use App\Models\User;
use Carbon\CarbonInterface;

/**
 * What other modules may ask about customers of the current tenant.
 */
interface CompanyDirectory
{
    /** @return list<array{id: string, number: string, name: string}> active customers by name */
    public function choices(): array;

    /** @return array<string, string> the currency of each active customer, by its id */
    public function currencies(): array;

    /** @return list<string> the names of all companies, also of those one no longer works with */
    public function allNames(): array;

    /**
     * Everything a document needs, as it is on the day.
     *
     * @return array{id: string, number: string, name: string, document_locale: string, currency: string, payment_days: int, einvoice_format: string, leitweg_id: string|null, email: string|null, tax: array{tax_status: string, country_code: string, vat_id: string|null, tax_number: string|null}|null, address: array{line1: string, line2: string|null, postal_code: string|null, city: string, region: string|null, country_code: string}|null}|null
     */
    public function billing(string $id, string $onDate): ?array;

    /**
     * A sales tax exemption certificate that counts in a US state on a day.
     *
     * @return array{number: string, state: string|null}|null
     */
    public function exemption(string $id, string $state, string $onDate): ?array;

    /** How invoices get to the company: email, portal or paper (S-1803). */
    public function invoiceChannel(string $id): string;

    /**
     * Those of the companies that get no invoices by mail.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function byHand(array $ids): array;

    /** @return list<string> addresses of contacts that receive invoices */
    public function invoiceRecipients(string $id): array;

    /**
     * Addresses of all contacts, for documents that are not invoices.
     *
     * @param  CarbonInterface|null  $before  only those the customer had before then already
     * @return list<string>
     */
    public function contactAddresses(string $id, ?CarbonInterface $before = null): array;

    public function isActive(string $id): bool;

    /**
     * A new prospect with contact, address and tax status; refused when the
     * address or VAT ID is known already (GS-01).
     *
     * @param  array<array-key, mixed>  $input
     * @return string its id
     */
    public function startProspect(array $input, User $actor): string;

    /** Restarts the time after which an unused prospect is erased. */
    public function touchProspect(string $id): void;

    /** Keeps the address as a contact of the company, unless it is one already; without a name the address stands for it. */
    public function rememberContact(string $companyId, string $email, User $actor, string $name = ''): void;

    /** Whether the data of this prospect was erased; nothing is agreed with it any more. */
    public function erased(string $id): bool;

    /** Makes a prospect a customer; nothing for any other company. */
    public function convertProspect(string $id, ?User $actor): void;

    /** The person in charge of the company; null when nobody is, or the person has left (S-2002). */
    public function owner(string $id): ?User;

    /** Still a prospect, not yet a customer. */
    public function isProspect(string $id): bool;

    /** The active company with this VAT ID, else the only one with exactly this name; null when there is none. */
    public function find(string $vatId, string $name): ?string;

    /**
     * @param  list<string>  $ids
     * @return array<string, string> id => name
     */
    public function names(array $ids): array;

    /**
     * Companies whose name holds the text, for the search of other lists.
     *
     * @return list<string>
     */
    public function search(string $text): array;

    /**
     * What the last answer of a public register says about this number on an invoice without tax, for a service
     * of that day (Y-m-d): "invalid", "differs", "unchecked" or null (S-1799).
     */
    public function vatIdHint(string $id, string $vatId, string $country, string $day): ?string;

    /** Whether a VAT number has the form of its country, however it is spaced. */
    public function isVatId(string $vatId, string $country): bool;
}
