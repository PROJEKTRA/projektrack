<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Contracts;

/**
 * Contacts of customers, for a module that gives them an account (S-1893).
 *
 * @phpstan-type Person array{id: string, company_id: string, name: string, email: string|null}
 */
interface ContactDirectory
{
    /** @return Person|null */
    public function find(string $id): ?array;

    /** @return list<Person> contacts of the customer by name */
    public function of(string $companyId): array;

    /** @return list<Person> contacts of all customers with exactly this address */
    public function withAddress(string $email): array;
}
