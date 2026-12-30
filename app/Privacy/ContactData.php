<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Privacy;

use App\Audit\AuditLog;
use App\Authorization\UserType;
use App\Models\User;

/** The data of somebody outside the company, by e-mail address: as a file, and removed (S-1783). */
final readonly class ContactData
{
    public function __construct(private AuditLog $audit, private PeopleData $people, private AccountRecords $accounts) {}

    /** @return list<array{label: string, count: int}> areas that know the address */
    public function found(string $email): array
    {
        return array_values(array_map(fn (array $area): array => ['label' => $area['label'], 'count' => $area['count']], $this->counts(self::exact($email))));
    }

    /** @return list<string> what stops working when the person is removed */
    public function warnings(string $email): array
    {
        // An account of the company is not touched here; its data and its name have a page of their own.
        $account = OneAddress::rows(User::query()->whereNull('anonymized_at'), 'email', self::exact($email))->first();
        $warnings = $account === null ? [] : [__($account->user_type === UserType::Portal ? 'core:privacy.contact.portal_account' : 'core:privacy.contact.account')];
        foreach ($this->areas() as $records) {
            $warnings = $records instanceof WarnsOfRemoval ? [...$warnings, ...$records->warnings(self::exact($email))] : $warnings;
        }

        return $warnings;
    }

    /** A ZIP with one JSON file for each area. */
    public function export(string $email, User $by): string
    {
        $files = [];
        foreach ($this->areas() as $records) {
            $files[$records->area()] = $records->export(self::exact($email));
        }
        // The account of a contact goes with the address, so its sign-ins are handed out here as well (S-1982).
        $account = OneAddress::rows(User::query()->where('user_type', UserType::Portal), 'email', self::exact($email))->first();
        if ($account !== null) {
            $files[$this->accounts->area()] = $this->accounts->export($account);
        }
        $bytes = PeopleData::zip($files);
        // Without the address: the audit log cannot forget it.
        $this->audit->record('privacy.contact_exported', null, ['records' => array_sum(array_map(fn (array $kinds): int => array_sum(array_map(count(...), $kinds)), $files))], $by);

        return $bytes;
    }

    /** @return list<array{label: string, count: int}> what stays */
    public function forget(string $email, User $by): array
    {
        $email = self::exact($email);
        // The entry is written with the removal or not at all.
        $left = $this->people->oneAtATime(function () use ($email, $by): array {
            $before = $this->counts($email);
            // The account of a contact of a customer, with all it wrote (S-1982).
            foreach (OneAddress::rows(User::query()->where('user_type', UserType::Portal), 'email', $email) as $account) {
                $this->people->removeContact($account, $by);
            }
            foreach ($this->areas() as $records) {
                $records->forget($email);
            }
            $left = $this->counts($email);
            $areas = [];
            foreach ($before as $area => $was) {
                $areas[$area] = $was['count'] - ($left[$area]['count'] ?? 0);
            }
            $this->audit->record('privacy.contact_removed', null, ['removed' => array_sum($areas), 'stays' => array_sum(array_column($left, 'count')), 'areas' => array_filter($areas)], $by);

            return $left;
        });

        return array_values(array_map(fn (array $area): array => ['label' => $area['label'], 'count' => $area['count']], $left));
    }

    private static function exact(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /** @return array<string, array{label: string, count: int}> by area, only those that know the address */
    private function counts(string $email): array
    {
        $found = [];
        foreach ($this->areas() as $records) {
            $count = array_sum(array_map(count(...), $records->export($email)));
            if ($count > 0) {
                $found[$records->area()] = ['label' => $records->label(), 'count' => $count];
            }
        }

        return $found;
    }

    /** @return list<ContactRecords> links last: the others find answers by them; texts that only name the person first, while the others know the name */
    private function areas(): array
    {
        /** @var iterable<ContactRecords> $tagged */
        $tagged = app()->tagged(ContactRecords::TAG);
        $areas = [...$tagged];
        usort($areas, fn (ContactRecords $a, ContactRecords $b): int => [$a instanceof ContactLinks, ! $a instanceof MentionsContacts] <=> [$b instanceof ContactLinks, ! $b instanceof MentionsContacts]);

        return $areas;
    }
}
