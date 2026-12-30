<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Authorization\UserType;
use App\Models\User;
use App\Privacy\ContactRecords;
use App\Privacy\OneAddress;
use App\Privacy\WarnsOfRemoval;
use Modules\Crm\Contracts\ContactDirectory;

/**
 * Requests of somebody of a customer, by the address (S-1982). The account of the portal with this address, and what
 * it wrote, is removed by the core together with it; here is what is left: mails to a contact without an account.
 */
final readonly class ContactRequests implements ContactRecords, WarnsOfRemoval
{
    public function __construct(private CustomerWords $words, private ContactDirectory $contacts) {}

    public function area(): string
    {
        return 'servicedesk';
    }

    public function label(): string
    {
        return __('servicedesk:module_name');
    }

    public function export(string $email): array
    {
        $person = $this->account($email);

        return [...($person === null ? [] : $this->words->of($person)), ...$this->words->mailsTo($email)];
    }

    public function forget(string $email): void
    {
        $this->words->forgetMails($email);
    }

    public function warnings(string $email): array
    {
        $person = $this->account($email);
        $contacts = $this->contacts->withAddress($email);
        $ties = PortalAccount::query()->with('user')->where(fn ($q) => $q->where('user_id', $person?->id)->orWhereIn('contact_id', array_column($contacts, 'id')))->get();
        $companies = array_values(array_unique([...array_column($contacts, 'company_id'), ...$ties->map(fn (PortalAccount $t): string => $t->company_id)->all()]));
        // Without an account the contact says the name.
        $named = $person ?? ($contacts === [] ? null : (new User)->forceFill(['name' => $contacts[0]['name'], 'email' => $email]));
        $others = $ties->map(fn (PortalAccount $t): ?User => $t->user)->filter(fn (?User $u): bool => $u !== null && $u->anonymized_at === null && $u->id !== $person?->id)->unique('id');

        return [
            ...($person === null ? [] : [...$this->words->open($person), ...$this->words->goes($person)]),
            ...$this->words->openByMail($email), ...$this->words->goesByMail($email),
            ...($named === null ? [] : $this->words->quoted($named, $companies)),
            // The contact got another address since. Whether it is the same person, somebody has to know.
            ...array_values($others->map(fn (?User $u): string => __('servicedesk:privacy.other_account', ['email' => $u->email ?? '']))->all()),
        ];
    }

    private function account(string $email): ?User
    {
        return OneAddress::rows(User::query()->where('user_type', UserType::Portal)->whereNull('anonymized_at'), 'email', $email)->first();
    }
}
