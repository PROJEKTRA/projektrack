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
use App\Tenancy\TenantContext;
use App\Users\Department;
use App\Users\Departments;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Modules\Timesheets\Contracts\PeoplePrivacy;

/** The setting of the company about figures of people (S-2037), kept with the settings of the module. */
final readonly class PrivacyOfPeople implements PeoplePrivacy
{
    private const string LOOKED = 'timesheets.utilization.looked';

    public function __construct(private Settings $settings, private AuditLog $audit, private TenantModules $modules, private TenantContext $tenant) {}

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

    public function looked(User $viewer, User ...$people): void
    {
        $people = array_filter($people, fn (User $person): bool => $person->id !== $viewer->id);
        if ($people === []) {
            return;
        }
        $known = AuditEntry::query()->where('action', self::LOOKED)->where('actor_id', $viewer->id)->whereIn('subject_id', array_map(fn (User $person): string => $person->id, $people))->where('occurred_at', '>=', now($this->tenant->current()->timezone)->startOfDay()->utc())->pluck('subject_id')->all();
        foreach ($people as $person) {
            if (! in_array($person->id, $known, true)) {
                $this->audit->record(self::LOOKED, $person, [], $viewer);
            }
        }
    }

    /** @return list<array{name: string, count: int, day: string}> who looked at the figures of the person in the last year, how often and when last, the latest first */
    public function looksAt(User $person): array
    {
        $rows = AuditEntry::query()->where('action', self::LOOKED)->where('subject_id', $person->id)->where('occurred_at', '>=', now()->subYear())
            ->groupBy('actor_id')->selectRaw('actor_id, count(*) as looks, max(occurred_at) as last')->orderByDesc('last')->toBase()->get();
        $names = User::query()->whereIn('id', $rows->pluck('actor_id'))->pluck('name', 'id');

        $looks = [];
        foreach ($rows as $row) {
            $name = is_string($row->actor_id ?? null) ? $names[$row->actor_id] ?? null : null;
            $looks[] = [
                'name' => is_string($name) ? $name : '', 'count' => is_numeric($row->looks ?? null) ? (int) $row->looks : 0,
                'day' => CarbonImmutable::parse(is_string($row->last ?? null) ? $row->last : 'now', 'UTC')->setTimezone($this->tenant->current()->timezone)->toDateString(),
            ];
        }

        return $looks;
    }

    /** All people of the company learn that the step changed, or that fewer people are enough from now on. */
    public function tell(bool $fewer = false): void
    {
        Notification::send(Departments::people()->whereNull('deactivated_at')->get(), new PrivacyChanged($fewer ? 'least' : $this->step()));
    }
}
