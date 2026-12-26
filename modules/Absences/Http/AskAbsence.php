<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Http;

use App\Assistant\Action;
use App\Assistant\Context;
use App\Assistant\Done;
use App\Assistant\Field;
use App\Assistant\Given;
use App\Assistant\Step;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Http\Request;
use Modules\Absences\Domain\AbsenceRequest;
use Modules\Absences\Domain\Absences;

/** "Vacation from 2 to 13 August" (S-1862). */
final class AskAbsence implements Action
{
    public function __construct(private readonly Absences $absences, private readonly Settings $settings) {}

    public function key(): string
    {
        return 'ask_absence';
    }

    public function module(): string
    {
        return 'absences';
    }

    public function shape(): string
    {
        return '{"action":"ask_absence","kind":one of "vacation","sick","personal","overtime" (time off for overtime),"training","travel","remote","first":first day,"last":last day,"from":time such as "09:00" when it is only some hours of one day,"to":time,"note":}';
    }

    public function takes(): array
    {
        return ['kind' => 'text', 'first' => 'day', 'last' => 'day', 'from' => 'time', 'to' => 'time', 'note' => 'text'];
    }

    public function scopes(): array
    {
        return ['absences:read', 'absences:write'];
    }

    public function may(User $user): bool
    {
        return $user->can('absences.request');
    }

    public function propose(User $user, Given $given, Context $context): Step
    {
        $kinds = array_keys(AbsenceRequest::TYPES);
        $kind = $given->one('kind', $kinds);
        $fields = [
            Field::choice('type', 'absences:field.type', Field::words('absences:type.', $kinds), value: $kind),
            Field::of('start_date', 'absences:field.start_date', $given->text('first'), true, 'day'),
            Field::of('end_date', 'absences:field.end_date', $given->text('last') ?? $given->text('first'), true, 'day'),
        ];
        // Said hours are never turned into a whole day without a word.
        if ($given->any('from', 'to')) {
            array_push($fields, Field::of('from_time', 'absences:field.from_time', $given->text('from'), true, 'time'), Field::of('to_time', 'absences:field.to_time', $given->text('to'), true, 'time'));
        }
        $fields[] = Field::of('note', 'absences:field.note', $given->text('note'), kind: 'long');

        return new Step($fields, note: $given->any('from', 'to') && $this->settings->get('absences.hourly') !== true ? (string) __('absences:assistant.no_hours') : null);
    }

    public function run(User $user, array $values): Done
    {
        $absence = $this->absences->request($user, AbsenceController::input(Request::create('/', 'POST', $values)));

        return new Done($absence->id, (string) __($absence->status === 'approved' ? 'absences:toast.approved_alone' : 'absences:toast.requested'), route('absences.index', ['year' => $absence->start_date->year], false));
    }
}
