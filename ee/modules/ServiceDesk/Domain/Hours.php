<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Absences\Contracts\HolidayRegions;

/** Hours of service of a company (S-1899). Without the module Absences only its own days count as days off. */
final readonly class Hours
{
    /** As many as somebody can still tell apart. */
    public const int MOST = 20;

    public function __construct(private Container $app, private TenantModules $modules, private AuditLog $audit, private TenantContext $tenant) {}

    /** @return list<string> regions of public holidays to choose from; only "none" without the module Absences */
    public function regions(): array
    {
        return $this->holidays()?->regions() ?? ['none'];
    }

    public function time(ServiceHours $hours): ServiceTime
    {
        $holidays = $this->holidays();
        // As they are now: the hours can be changed while time is still counted by those of before.
        [$region, $companyDays] = [$hours->region, $hours->company_days];

        return new ServiceTime(
            $hours->timezone,
            array_combine(range(1, 7), $hours->week),
            array_column($hours->days, 'spans', 'date'),
            fn (string $from, string $to): array => $holidays?->daysOff($region, $from, $to, $companyDays) ?? [],
        );
    }

    /** The hours a request is served in: those it is counted by, else the first of the company, else Monday to Friday from 8 to 16. */
    public function of(ServiceRequest $request): ServiceTime
    {
        $hours = ServiceHours::query()->find($request->agreement['hours_id'] ?? '') ?? ServiceHours::query()->orderBy('id')->first();

        return $hours !== null ? $this->time($hours) : new ServiceTime($this->tenant->current()->timezone, array_fill_keys(range(1, 5), [[480, 960]]), [], fn (): array => []);
    }

    /**
     * @param  array{name: string, timezone: string, region: string, company_days: bool, week: list<list<array{0: int, 1: int}>>, days: list<array{date: string, name: string, spans: list<array{0: int, 1: int}>}>}  $values
     *
     * @throws ValidationException
     */
    public function save(?ServiceHours $hours, array $values, User $actor): ServiceHours
    {
        return DB::transaction(function () use ($hours, $values, $actor): ServiceHours {
            if (ServiceHours::query()->where('name', $values['name'])->when($hours !== null, fn (Builder $q) => $q->whereKeyNot($hours?->id))->exists()) {
                throw ValidationException::withMessages(['name' => __('servicedesk:errors.hours_name')]);
            }
            if ($hours === null && ServiceHours::query()->count() >= self::MOST) {
                throw ValidationException::withMessages(['name' => __('servicedesk:errors.hours_most', ['count' => self::MOST])]);
            }
            $hours ??= new ServiceHours;
            $hours->fill($values);
            $changed = array_keys($hours->getDirty());
            $hours->save();
            $this->audit->record('servicedesk.hours_changed', $hours, ['name' => $hours->name, 'fields' => $changed], $actor);

            return $hours;
        });
    }

    /** @throws ValidationException while targets or requests are counted by them */
    public function delete(ServiceHours $hours, User $actor): void
    {
        DB::transaction(function () use ($hours, $actor): void {
            ServiceHours::query()->lockForUpdate()->findOrFail($hours->id);
            if (TargetSet::query()->where('service_hours_id', $hours->id)->exists() || ServiceClock::query()->where('service_hours_id', $hours->id)->exists()) {
                throw ValidationException::withMessages(['hours' => __('servicedesk:errors.hours_used')]);
            }
            $hours->delete();
            $this->audit->record('servicedesk.hours_deleted', $hours, ['name' => $hours->name], $actor);
        });
    }

    public function holidays(): ?HolidayRegions
    {
        return $this->app->bound(HolidayRegions::class) && $this->modules->isEnabled('absences') ? $this->app->make(HolidayRegions::class) : null;
    }
}
