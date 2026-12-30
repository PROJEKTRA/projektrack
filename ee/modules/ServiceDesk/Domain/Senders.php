<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Authorization\UserType;
use App\Models\User;
use App\Privacy\OneAddress;
use Modules\Crm\Contracts\ContactDirectory;

/** Who an address belongs to. A mail alone never proves it. */
final readonly class Senders
{
    public function __construct(private ContactDirectory $contacts, private PortalAccounts $accounts) {}

    /**
     * Contacts who may write from this address, one for each customer. Whether somebody has access is decided by
     * PortalAccounts: a contact whose access ended is none.
     *
     * @return list<array{company_id: string, contact_id: string, name: string}>
     */
    public function contacts(string $email): array
    {
        $found = [];
        foreach ($this->known($email) as $person) {
            if (mb_strtolower((string) $this->accounts->recipient(self::unsaved($person['company_id'], $person['contact_id']))[0]) === $email) {
                $found[$person['company_id']] ??= $person;
            }
        }

        return array_values($found);
    }

    /** Whether the address stands anywhere among the customers, also without access. */
    public function isKnown(string $email): bool
    {
        return $this->known($email) !== [];
    }

    /** @return list<string> names of the people of customers with this address */
    public function names(string $email): array
    {
        return array_values(array_unique(array_filter(array_column($this->known($email), 'name'))));
    }

    /** The account of the portal of a contact, when it works. */
    public function account(string $companyId, ?string $contactId): ?User
    {
        return $contactId === null ? null : $this->accounts->reader(self::unsaved($companyId, $contactId));
    }

    public function reaches(string $companyId, ?string $contactId, string $email): bool
    {
        return $contactId !== null && mb_strtolower((string) $this->accounts->recipient(self::unsaved($companyId, $contactId))[0]) === $email;
    }

    /** Whether mails about this request go to the address now. */
    public function isReader(ServiceRequest $request, string $email): bool
    {
        return mb_strtolower((string) $this->accounts->recipient($request)[0]) === $email;
    }

    public function staff(string $email): ?User
    {
        return OneAddress::rows(User::query()->whereNotIn('user_type', [UserType::Portal, UserType::Service])->whereNull('deactivated_at'), 'email', $email)->first();
    }

    /** @return list<array{company_id: string, contact_id: string, name: string}> */
    private function known(string $email): array
    {
        $found = array_map(fn (array $c): array => ['company_id' => $c['company_id'], 'contact_id' => $c['id'], 'name' => $c['name']], $this->contacts->withAddress($email));
        // An account keeps its address when the contact gets another one.
        $accounts = OneAddress::rows(User::query()->where('user_type', UserType::Portal), 'email', $email)->modelKeys();
        foreach (PortalAccount::query()->whereIn('user_id', $accounts)->orderBy('id')->get() as $tie) {
            $found[] = ['company_id' => $tie->company_id, 'contact_id' => $tie->contact_id, 'name' => $this->contacts->find($tie->contact_id)['name'] ?? ''];
        }

        return $found;
    }

    private static function unsaved(string $companyId, string $contactId): ServiceRequest
    {
        return (new ServiceRequest)->forceFill(['company_id' => $companyId, 'contact_id' => $contactId]);
    }
}
