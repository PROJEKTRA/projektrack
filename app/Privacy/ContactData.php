<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Privacy;

use App\Audit\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** The data of somebody outside the company, by e-mail address: as a file, and removed (S-1783). */
final readonly class ContactData
{
    public function __construct(private AuditLog $audit) {}

    /** @return list<array{label: string, count: int}> areas that know the address */
    public function found(string $email): array
    {
        $found = [];
        foreach ($this->areas() as $records) {
            $count = array_sum(array_map(count(...), $records->export(mb_strtolower(trim($email)))));
            if ($count > 0) {
                $found[] = ['label' => $records->label(), 'count' => $count];
            }
        }

        return $found;
    }

    /** A ZIP with one JSON file for each area. */
    public function export(string $email, User $by): string
    {
        $files = [];
        foreach ($this->areas() as $records) {
            $files[$records->area()] = $records->export(mb_strtolower(trim($email)));
        }
        $bytes = PeopleData::zip($files);
        // Without the address: the audit log cannot forget it.
        $this->audit->record('privacy.contact_exported', null, ['records' => array_sum(array_map(fn (array $kinds): int => array_sum(array_map(count(...), $kinds)), $files))], $by);

        return $bytes;
    }

    /** @return list<array{label: string, count: int}> what stays */
    public function forget(string $email, User $by): array
    {
        $before = array_sum(array_column($this->found($email), 'count'));
        DB::transaction(function () use ($email): void {
            foreach ($this->areas() as $records) {
                $records->forget(mb_strtolower(trim($email)));
            }
        });
        $left = $this->found($email);
        $stays = array_sum(array_column($left, 'count'));
        $this->audit->record('privacy.contact_removed', null, ['removed' => $before - $stays, 'stays' => $stays], $by);

        return $left;
    }

    /** @return iterable<ContactRecords> */
    private function areas(): iterable
    {
        /** @var iterable<ContactRecords> $areas */
        $areas = app()->tagged(ContactRecords::TAG);

        return $areas;
    }
}
