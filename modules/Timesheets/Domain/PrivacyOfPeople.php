<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use App\Audit\AuditLog;
use App\Figures\SmallGroups;
use App\Models\AuditEntry;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Users\Department;
use App\Users\Departments;
use Illuminate\Support\Facades\Notification;
use Modules\Timesheets\Contracts\PeoplePrivacy;

/** The setting of the company about figures of people (S-2037), kept with the settings of the module. */
final readonly class PrivacyOfPeople implements PeoplePrivacy
{
    private const string LOOKED = 'timesheets.utilization.looked';

    public function __construct(private Settings $settings, private AuditLog $audit, private TenantModules $modules) {}

    public function step(): string
    {
        // Whatever is stored, only the two other words change how it starts.
        return match ($this->setting('people_figures')) {
            self::TEAMS => self::TEAMS,
            self::PEOPLE => self::PEOPLE,
            default => self::OWN,
        };
    }

    public function least(): int
    {
        $least = $this->setting('people_least');

        return max(SmallGroups::LEAST, is_int($least) ? $least : 0);
    }

    /** Asked by other modules too: with this one switched off there are no settings, and it is as at the start. */
    private function setting(string $name): mixed
    {
        return $this->modules->isEnabled('timesheets') ? $this->settings->get("timesheets.{$name}") : null;
    }

    public function mayLook(User $viewer, User $person): bool
    {
        return $viewer->id === $person->id || ($this->step() === self::PEOPLE && ($viewer->can('timesheets.view_utilization')
            || ($person->department_id !== null && Department::query()->whereKey($person->department_id)->where('lead_id', $viewer->id)->exists())));
    }

    public function looked(User $viewer, User $person): void
    {
        if ($viewer->id !== $person->id && ! AuditEntry::query()->where('action', self::LOOKED)->where('actor_id', $viewer->id)->where('subject_id', $person->id)->where('occurred_at', '>=', now()->startOfDay())->exists()) {
            $this->audit->record(self::LOOKED, $person, [], $viewer);
        }
    }

    /** @return list<array{name: string, day: string}> who looked at the figures of the person in the last year, the latest first */
    public function looksAt(User $person): array
    {
        $entries = AuditEntry::query()->where('action', self::LOOKED)->where('subject_id', $person->id)->where('occurred_at', '>=', now()->subYear())->orderByDesc('seq')->limit(50)->get();
        $names = User::query()->whereIn('id', $entries->pluck('actor_id')->unique())->pluck('name', 'id');

        $looks = [];
        foreach ($entries as $entry) {
            $name = $names[$entry->actor_id ?? ''] ?? null;
            $looks[] = ['name' => is_string($name) ? $name : '', 'day' => substr($entry->occurred_at, 0, 10)];
        }

        return $looks;
    }

    /** All people of the company learn that the step changed. */
    public function tell(): void
    {
        Notification::send(Departments::people()->whereNull('deactivated_at')->get(), new PrivacyChanged($this->step()));
    }
}
