<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use App\I18n\TenantLanguages;
use App\I18n\UsStates;
use App\Models\User;
use App\Modules\TenantModules;
use App\Support\TextTable;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Absences\Domain\Overtime;
use Modules\Absences\Domain\OvertimeLaw;
use Modules\Absences\Domain\PayStatus;
use Modules\Absences\Domain\WorkCalendar;

/**
 * Overtime of the law by work week, for payroll in the United States (PRD-US-06).
 */
class OvertimeController extends Controller
{
    public function index(Request $request, Overtime $overtime, WorkCalendar $calendar): Response
    {
        [$from, $to] = self::period($request, $calendar);

        return Inertia::render('Absences::Overtime', [
            'from' => $from, 'to' => $to, 'today' => $calendar->today(),
            'rows' => $overtime->weeks($from, $to),
            'people' => self::people(),
            'statuses' => PayStatus::STATUSES, 'rules' => OvertimeLaw::RULES, 'states' => self::states(),
            'tabs' => AbsenceController::tabs($this->currentUser($request)),
        ]);
    }

    public function update(Request $request, string $person, Overtime $overtime): RedirectResponse
    {
        self::set($request, $person, $this->currentUser($request), $overtime);

        return back();
    }

    public function export(Request $request, Overtime $overtime, WorkCalendar $calendar, AuditLog $audit): HttpResponse
    {
        [$from, $to] = self::period($request, $calendar);
        $hours = fn (int $minutes): string => sprintf('%d.%02d', intdiv($minutes, 60), intdiv(($minutes % 60) * 100 + 30, 60));
        // Money goes to others: no language that nobody has read (S-1773).
        $locale = app(TenantLanguages::class)->official(app()->getLocale());
        $rows = array_map(fn (array $r): array => [$r['name'], $r['week'], (string) __('absences:pay.status.'.$r['status'], [], $locale), $hours($r['regular']), $hours($r['half']), $hours($r['double'])], $overtime->weeks($from, $to));
        $audit->record('absences.overtime_exported', null, ['from' => $from, 'to' => $to], $this->currentUser($request));

        return TextTable::response("overtime-{$from}-{$to}", 'csv', array_map(fn (string $c): string => (string) __("absences:pay.{$c}", [], $locale), ['person', 'week', 'status_label', 'regular', 'half', 'double']), $rows);
    }

    #[ApiOperation(summary: 'Booked minutes by work week as the law pays them ("from", "to", default the month before): regular, at one and a half and at double the rate. Whole weeks the period touches, people with a pay status only.', scope: 'absences:read', permission: 'absences.manage', response: ['type' => 'object', 'required' => ['data', 'states'], 'properties' => ['states' => ['type' => 'object', 'description' => 'By two letters: states where the rule "us" counts, and those whose own rule is not supported.', 'required' => ['federal', 'unsupported'], 'properties' => ['federal' => ['type' => 'array', 'items' => ['type' => 'string']], 'unsupported' => ['type' => 'array', 'items' => ['type' => 'string']]]], 'data' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['person' => ['type' => 'string'], 'name' => ['type' => 'string'], 'week' => ['type' => 'string', 'format' => 'date'], 'status' => ['type' => 'string'], 'rule' => ['type' => ['string', 'null']], 'regular' => ['type' => 'integer'], 'half' => ['type' => 'integer'], 'double' => ['type' => 'integer']]]]]], tag: 'absences')]
    public function apiIndex(Request $request, Overtime $overtime, WorkCalendar $calendar): JsonResponse
    {
        return response()->json(['data' => $overtime->weeks(...self::period($request, $calendar)), 'states' => ['federal' => OvertimeLaw::federalStates(), 'unsupported' => OvertimeLaw::UNSUPPORTED]]);
    }

    #[ApiOperation(summary: 'Overtime of the law by work week as a CSV file for payroll ("from", "to", default the month before), as the page gives it. Whole weeks the period touches: a week over the end of a month stands in the files of both months, so take such a week once. At most a year from "from". Every download is audited.', scope: 'absences:read', permission: 'absences.manage', response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], invalid: true)]
    public function apiExport(Request $request, Overtime $overtime, WorkCalendar $calendar, AuditLog $audit): HttpResponse
    {
        return $this->export($request, $overtime, $calendar, $audit);
    }

    #[ApiOperation(summary: 'Set whether the law gives a person overtime from a day on, and by which rules.', scope: 'absences:write', permission: 'absences.manage', response: ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string']]], request: ['type' => 'object', 'required' => ['valid_from', 'status'], 'properties' => ['valid_from' => ['type' => 'string', 'format' => 'date'], 'status' => ['type' => 'string', 'enum' => PayStatus::STATUSES], 'rule' => ['type' => ['string', 'null'], 'enum' => [...OvertimeLaw::RULES, null]]]], tag: 'absences')]
    public function apiUpdate(Request $request, string $person, Overtime $overtime): JsonResponse
    {
        return response()->json(['id' => self::set($request, $person, $this->currentUser($request), $overtime)->id]);
    }

    /** @return array{federal: string, unsupported: string} the names, in one line each */
    private static function states(): array
    {
        $names = fn (string ...$codes): string => implode(', ', array_intersect_key(UsStates::NAMES, array_flip($codes)));

        return ['federal' => $names(...OvertimeLaw::federalStates()), 'unsupported' => $names(...OvertimeLaw::UNSUPPORTED)];
    }

    private static function set(Request $request, string $person, User $actor, Overtime $overtime): PayStatus
    {
        $user = User::query()->whereNull('anonymized_at')->whereNotIn('user_type', ['portal', 'service'])->findOrFail($person);
        AllowanceController::refuseOwn($user, $actor, 'status');
        $request->validate(['valid_from' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'], 'status' => ['required', Rule::in(PayStatus::STATUSES)], 'rule' => ['nullable', Rule::in(OvertimeLaw::RULES)]]);

        return $overtime->set($user, $request->string('valid_from')->toString(), $request->string('status')->toString(), $request->filled('rule') ? $request->string('rule')->toString() : null, $actor);
    }

    /** @return array{0: string, 1: string} the month before unless chosen; at most a year */
    private static function period(Request $request, WorkCalendar $calendar): array
    {
        abort_unless(app(TenantModules::class)->isEnabled('timesheets'), 404);
        $request->validate(['from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'], 'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from']]);
        if ($request->filled('from')) {
            $from = $request->string('from')->toString();

            return [$from, min($request->string('to')->toString(), CarbonImmutable::parse($from, 'UTC')->addYear()->toDateString())];
        }
        $month = CarbonImmutable::parse($calendar->today(), 'UTC')->startOfMonth()->subMonth();

        return [$month->toDateString(), $month->endOfMonth()->toDateString()];
    }

    /** @return list<array{id: string, name: string, status: string|null, rule: string|null, valid_from: string|null}> everybody with the newest status */
    private static function people(): array
    {
        $statuses = PayStatus::query()->orderBy('valid_from')->get()->keyBy('user_id');

        return array_values(User::query()->whereNull('deactivated_at')->whereNotIn('user_type', ['portal', 'service'])->orderBy('name')->orderBy('id')->get()->map(function (User $u) use ($statuses): array {
            $s = $statuses->get($u->id);

            return ['id' => $u->id, 'name' => $u->name, 'status' => $s?->status, 'rule' => $s?->rule, 'valid_from' => $s?->valid_from->toDateString()];
        })->all());
    }
}
