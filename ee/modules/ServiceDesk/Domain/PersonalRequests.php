<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Authorization\UserType;
use App\Models\User;
use App\Privacy\PersonalRecords;

/** What a person wrote to or as a customer (S-1982), by the account. Names are read from the account, so they go with it. */
final readonly class PersonalRequests implements PersonalRecords
{
    public function __construct(private CustomerWords $words) {}

    public function area(): string
    {
        return 'servicedesk';
    }

    public function export(User $person): array
    {
        return [...$this->words->of($person), ...$this->words->mailsTo($person->email)];
    }

    /** Nobody has to finish anything first, but whoever removes the person reads it and says why. */
    public function open(User $person): array
    {
        if ($person->user_type !== UserType::Portal) {
            return [];
        }
        $companies = array_values(PortalAccount::query()->where('user_id', $person->id)->get()->map(fn (PortalAccount $t): string => $t->company_id)->all());

        return array_map(fn (string $text): array => ['text' => $text, 'waits' => false], [...$this->words->open($person), ...$this->words->warnings($person->email), ...$this->words->quoted($person, $companies)]);
    }

    public function forget(User $person, string $former): void
    {
        $this->words->forget($person);
    }
}
