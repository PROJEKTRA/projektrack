<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Authorization\UserType;
use App\Models\User;
use App\Privacy\PersonalRecords;
use Modules\Crm\Contracts\ContactDirectory;

/** What a person wrote to or as a customer (S-1982), by the account. Names are read from the account, so they go with it. */
final readonly class PersonalRequests implements PersonalRecords
{
    public function __construct(private CustomerWords $words, private ContactDirectory $contacts) {}

    public function area(): string
    {
        return 'servicedesk';
    }

    public function export(User $person): array
    {
        return [...$this->words->of($person), ...$this->words->mailsTo($person->email)];
    }

    /** Nobody has to finish anything first. Whoever removes the person reads what is not solved and says why, and what goes and stays. */
    public function open(User $person): array
    {
        if ($person->user_type !== UserType::Portal) {
            return [];
        }
        $companies = array_values(PortalAccount::query()->where('user_id', $person->id)->get()->map(fn (PortalAccount $t): string => $t->company_id)->all());

        $contact = PortalAccount::query()->where('user_id', $person->id)->get()->contains(fn (PortalAccount $t): bool => $this->contacts->find($t->contact_id) !== null);

        return [
            ...array_map(fn (string $text): array => ['text' => $text, 'waits' => false], [...$this->words->open($person), ...$this->words->openByMail($person->email), ...$this->words->quoted($person, $companies)]),
            ...array_map(fn (string $text): array => ['text' => $text, 'waits' => false, 'told' => true], [...$this->words->goes($person), ...$this->words->goesByMail($person->email), ...($contact ? [__('servicedesk:privacy.contact_stays')] : [])]),
        ];
    }

    public function forget(User $person, string $former): void
    {
        $this->words->forget($person);
    }
}
