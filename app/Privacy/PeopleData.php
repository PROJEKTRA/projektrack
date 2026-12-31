<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Privacy;

use App\Audit\AuditLog;
use App\Authorization\UserType;
use App\Models\AuditEntry;
use App\Models\User;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use App\Users\Departments;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use ZipArchive;

/** The data of a person as a file (S-1765), and a person who left made anonymous (S-1766). */
final readonly class PeopleData
{
    public function __construct(private AuditLog $audit, private TenantContext $tenant, private Settings $settings, private Departments $departments) {}

    /** A ZIP with one JSON file for each area. */
    public function export(User $person, User $by): string
    {
        $files = [];
        foreach ($this->areas() as $records) {
            $files[$records->area()] = $records->export($person);
        }
        $bytes = self::zip($files);
        $this->audit->record('privacy.exported', $person, [], $by);

        return $bytes;
    }

    /** @param array<string, array<string, list<array<string, mixed>>>> $areas by name of the file */
    public static function zip(array $areas): string
    {
        // All of it before the archive is opened: one left open by an error would be written after the file is gone.
        $files = [];
        foreach ($areas as $area => $records) {
            $files["{$area}.json"] = json_encode($records, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
        $path = (string) tempnam(sys_get_temp_dir(), 'person');
        try {
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('The file of the person cannot be written.');
            }
            foreach ($files as $name => $content) {
                $zip->addFromString($name, $content);
            }
            if (! $zip->close()) {
                throw new RuntimeException('The file of the person cannot be written.');
            }

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }

    /** @return 'anonymous'|'active'|'open'|'ready' */
    public function state(User $person): string
    {
        return match (true) {
            $person->anonymized_at !== null => 'anonymous',
            $person->deactivated_at === null => 'active',
            array_filter($this->open($person), fn (array $o): bool => $o['waits']) !== [] => 'open',
            default => 'ready',
        };
    }

    /** @return list<array{text: string, waits: bool, told?: bool}> */
    public function open(User $person): array
    {
        $open = [];
        foreach ($this->areas() as $records) {
            $open = [...$open, ...$records->open($person)];
        }

        return $open;
    }

    /**
     * The last day the name has to be kept: years after the person left, to the end of the calendar year.
     * Records of wages and expenses are only good with a name (accounting and labour law). Null: the time is over.
     */
    public function keptUntil(User $person): ?string
    {
        $years = $this->settings->get('core.person_name_years');
        $zone = $this->tenant->current()->timezone;
        // A contact of a customer has neither wages nor expenses here (S-1982).
        if ($person->user_type === UserType::Portal || $person->deactivated_at === null || ! is_int($years) || $years === 0) {
            return null;
        }
        $last = CarbonImmutable::instance($person->deactivated_at)->setTimezone($zone)->addYearsNoOverflow($years)->endOfYear();

        return $last->isPast() ? null : $last->toDateString();
    }

    /**
     * The name goes, the accounts stay. The name typed in confirms that the right person is meant. Before the
     * time is over, or with something the person left unfinished, a reason is needed; the audit log keeps it.
     */
    public function anonymize(User $person, string $name, ?string $reason, User $by): User
    {
        return $this->oneAtATime(fn (): User => $this->remove($person, $name, trim((string) $reason), $by));
    }

    /**
     * Two people never get the same number.
     *
     * @template T
     *
     * @param  Closure(): T  $remove  runs in a transaction
     * @return T
     */
    public function oneAtATime(Closure $remove): mixed
    {
        $lock = Cache::lock("privacy.anonymize:{$this->tenant->id()}", 300);
        $lock->block(10);
        try {
            return DB::transaction($remove);
        } finally {
            $lock->release();
        }
    }

    /**
     * The account of a contact goes with the data of its address (S-1982): whoever asked named the address, and an
     * account of the portal leaves no work of its own unfinished. Call it inside oneAtATime(). A prospect is erased
     * without that: should somebody else get the same number at this moment, nothing is saved, and the next run does it.
     */
    public function removeContact(User $person, ?User $by): void
    {
        $locked = User::query()->whereKey($person->id)->lockForUpdate()->firstOrFail();
        if ($locked->user_type === UserType::Portal && $locked->anonymized_at === null) {
            $this->blank($locked, null, '', $by);
        }
    }

    private function remove(User $person, string $name, string $reason, User $by): User
    {
        $locked = User::query()->whereKey($person->id)->lockForUpdate()->firstOrFail();
        $state = $this->state($locked);
        abort_if($state === 'anonymous', 403);
        if ($state !== 'ready') {
            throw ValidationException::withMessages(['name' => __("core:privacy.not_{$state}")]);
        }
        if (Str::lower(trim($name)) !== Str::lower(trim($locked->name))) {
            throw ValidationException::withMessages(['name' => __('core:privacy.wrong_name')]);
        }
        $until = $this->keptUntil($locked);
        if ($reason === '' && ($until !== null || array_filter($this->open($locked), fn (array $o): bool => ! ($o['told'] ?? false)) !== [])) {
            throw ValidationException::withMessages(['reason' => __('core:privacy.reason_needed')]);
        }
        // The reason stays in the audit log for good, so it must not hold what is removed.
        if (Mentions::hinted($reason, $locked)) {
            throw ValidationException::withMessages(['reason' => __('core:privacy.reason_name')]);
        }

        return $this->blank($locked, $until, $reason, $by);
    }

    private function blank(User $locked, ?string $until, string $reason, ?User $by): User
    {
        $number = User::query()->whereNotNull('anonymized_at')->count() + 1;
        $former = __($locked->user_type === UserType::Portal ? 'core:privacy.former_contact' : 'core:privacy.former', ['number' => $number], $this->tenant->current()->default_locale);
        foreach ($this->areas() as $records) {
            $records->forget($locked, $former);
        }
        if ($locked->department_id !== null) {
            // Months that are over keep the person, without a name.
            $this->departments->move([$locked->id], null);
        }
        $locked->forceFill([
            'name' => $former,
            'email' => 'former-'.$number.'@anonymous.invalid', 'email_verified_at' => null,
            'password' => Str::random(64), 'remember_token' => null, 'must_change_password' => false,
            'two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null,
            'locale' => null, 'format_locale' => null, 'timezone' => null, 'skills' => [], 'languages' => [], 'first_day' => null, 'last_day' => null, 'department_id' => null, 'tour_seen_at' => null, 'anonymized_at' => now(), 'deactivated_at' => $locked->deactivated_at ?? now(),
        ])->save();
        $this->audit->record('privacy.anonymized', $locked, ['kept_until' => $until, 'reason' => $reason === '' ? null : $reason], $by);

        return $locked;
    }

    /** Why the name was removed before the time was over; only for whoever may remove names. */
    public function reason(User $person): ?string
    {
        if ($person->anonymized_at === null) {
            return null;
        }
        $context = json_decode(AuditEntry::query()->where('action', 'privacy.anonymized')->where('subject_id', $person->id)->first()->context ?? '', true);

        return is_array($context) && is_string($context['reason'] ?? null) ? $context['reason'] : null;
    }

    /** @return iterable<PersonalRecords> */
    private function areas(): iterable
    {
        /** @var iterable<PersonalRecords> $areas */
        $areas = app()->tagged(PersonalRecords::TAG);

        return $areas;
    }
}
