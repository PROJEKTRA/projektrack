<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One absence of one person, from a day to a day (S-0998). Never deleted.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $user_id
 * @property string $type
 * @property CarbonInterface $start_date
 * @property CarbonInterface $end_date
 * @property bool $half_start
 * @property bool $half_end
 * @property int $halves working days, in halves; 0 for hours
 * @property string|null $from_time by the hour, on one day (S-1854)
 * @property string|null $to_time
 * @property int|null $minutes hours that pass between them
 * @property string $status requested, approved, rejected or cancelled
 * @property string|null $note
 * @property string|null $deputy_id
 * @property string|null $first_by the first of two approvals (PRD-ABS-03)
 * @property CarbonInterface|null $first_at
 * @property string|null $decided_by null when nobody else could decide
 * @property CarbonInterface|null $decided_at
 * @property string|null $decision_note encrypted, as it may tell about health
 */
#[Fillable(['user_id', 'type', 'start_date', 'end_date', 'half_start', 'half_end', 'halves', 'from_time', 'to_time', 'minutes', 'status', 'note', 'deputy_id', 'first_by', 'first_at', 'decided_by', 'decided_at', 'decision_note'])]
class AbsenceRequest extends Model
{
    use BelongsToTenant, HasUlids;

    /** Type => counted from the vacation, reason private, at work all the same. */
    public const array TYPES = [
        'vacation' => ['vacation' => true, 'private' => false, 'works' => false],
        'sick' => ['vacation' => false, 'private' => true, 'works' => false],
        'personal' => ['vacation' => false, 'private' => true, 'works' => false],
        'overtime' => ['vacation' => false, 'private' => false, 'works' => false],
        'training' => ['vacation' => false, 'private' => false, 'works' => true],
        'travel' => ['vacation' => false, 'private' => false, 'works' => true],
        'remote' => ['vacation' => false, 'private' => false, 'works' => true],
    ];

    /** Types a company may allow by the hour; a sick note is by the day. */
    public const array HOURLY = ['vacation', 'personal', 'overtime'];

    /** @return list<string> types that count as worked; at work the person books the hours, and time off for overtime uses them up */
    public static function creditedTypes(): array
    {
        return array_values(array_diff(self::awayTypes(), ['overtime']));
    }

    /** States that hold the days of the person. */
    public const array LIVE = ['requested', 'approved'];

    /** @return list<string> types on which the person books no time */
    public static function awayTypes(): array
    {
        return array_keys(array_filter(self::TYPES, fn (array $t): bool => ! $t['works']));
    }

    /** @return array{from: string, to: string} first and last day for a notice, by the hour with the times */
    public function span(): array
    {
        $hours = fn (?string $time): string => $time === null ? '' : " {$time}";

        return ['from' => $this->start_date->toDateString().$hours($this->from_time), 'to' => $this->end_date->toDateString().$hours($this->to_time)];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Absences are cancelled, not deleted.'));
    }

    protected function casts(): array
    {
        return ['start_date' => 'date', 'end_date' => 'date', 'half_start' => 'boolean', 'half_end' => 'boolean', 'halves' => 'integer', 'minutes' => 'integer', 'note' => 'encrypted', 'decision_note' => 'encrypted', 'first_at' => 'datetime', 'decided_at' => 'datetime'];
    }
}
