<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Domain;

use App\Privacy\OneAddress;
use Modules\Crm\Contracts\ContactDirectory;

final class Contacts implements ContactDirectory
{
    public function find(string $id): ?array
    {
        $contact = Contact::query()->find($id);

        return $contact === null ? null : self::person($contact);
    }

    public function of(string $companyId): array
    {
        return array_values(Contact::query()->where('company_id', $companyId)->orderBy('last_name')->orderBy('first_name')->orderBy('id')->get()->map(self::person(...))->all());
    }

    public function withAddress(string $email): array
    {
        return array_values(OneAddress::rows(Contact::query(), 'email_normalized', mb_strtolower($email))->map(self::person(...))->all());
    }

    /** @return array{id: string, company_id: string, name: string, email: string|null} */
    private static function person(Contact $contact): array
    {
        return ['id' => $contact->id, 'company_id' => $contact->company_id, 'name' => trim("{$contact->first_name} {$contact->last_name}"), 'email' => $contact->email_normalized];
    }
}
