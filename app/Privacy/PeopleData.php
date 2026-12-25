<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Privacy;

use App\Audit\AuditLog;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use ZipArchive;

/** The data of a person as a file (S-1765), and a person who left made anonymous (S-1766). */
final readonly class PeopleData
{
    public function __construct(private AuditLog $audit, private TenantContext $tenant) {}

    /** A ZIP with one JSON file for each area. */
    public function export(User $person, User $by): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'person');
        try {
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('The file of the person cannot be written.');
            }
            foreach ($this->areas() as $records) {
                $zip->addFromString($records->area().'.json', json_encode($records->export($person), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            }
            if (! $zip->close()) {
                throw new RuntimeException('The file of the person cannot be written.');
            }
            $bytes = (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
        $this->audit->record('privacy.exported', $person, [], $by);

        return $bytes;
    }

    /** @return 'anonymous'|'active'|'open'|'ready' */
    public function state(User $person): string
    {
        return match (true) {
            $person->anonymized_at !== null => 'anonymous',
            $person->deactivated_at === null => 'active',
            $this->open($person) !== [] => 'open',
            default => 'ready',
        };
    }

    /** @return list<string> */
    public function open(User $person): array
    {
        $open = [];
        foreach ($this->areas() as $records) {
            $open = [...$open, ...$records->open($person)];
        }

        return $open;
    }

    /**
     * The name goes, the accounts stay. The name typed in confirms that the right person is meant.
     */
    public function anonymize(User $person, string $name, User $by): User
    {
        return DB::transaction(function () use ($person, $name, $by): User {
            $locked = User::query()->whereKey($person->id)->lockForUpdate()->firstOrFail();
            $state = $this->state($locked);
            abort_if($state === 'anonymous', 403);
            if ($state !== 'ready') {
                throw ValidationException::withMessages(['name' => __("core:privacy.not_{$state}")]);
            }
            if (Str::lower(trim($name)) !== Str::lower(trim($locked->name))) {
                throw ValidationException::withMessages(['name' => __('core:privacy.wrong_name')]);
            }
            foreach ($this->areas() as $records) {
                $records->forget($locked);
            }
            $number = User::query()->whereNotNull('anonymized_at')->count() + 1;
            $locked->forceFill([
                'name' => __('core:privacy.former', ['number' => $number], $this->tenant->current()->default_locale),
                'email' => 'former-'.$number.'@anonymous.invalid', 'email_verified_at' => null,
                'password' => Str::random(64), 'remember_token' => null, 'must_change_password' => false,
                'two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null,
                'locale' => null, 'format_locale' => null, 'timezone' => null, 'tour_seen_at' => null, 'anonymized_at' => now(),
            ])->save();
            $this->audit->record('privacy.anonymized', $locked, [], $by);

            return $locked;
        });
    }

    /** @return iterable<PersonalRecords> */
    private function areas(): iterable
    {
        /** @var iterable<PersonalRecords> $areas */
        $areas = app()->tagged(PersonalRecords::TAG);

        return $areas;
    }
}
