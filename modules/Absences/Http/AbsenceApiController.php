<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\SavedViews\MovingMonth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Absences\Domain\Absences;
use Modules\Absences\Domain\Approvers;
use Modules\Absences\Domain\CarryOver;
use Modules\Absences\Domain\CompanyDay;
use Modules\Absences\Domain\Conflicts;
use Modules\Absences\Domain\TeamCalendar;
use Modules\Absences\Domain\WorkCalendar;

class AbsenceApiController extends Controller
{
    /** The team calendar; "months" of a person only in the view of a year, "off" and "absences" in the others. */
    private const array TEAM = ['type' => 'object', 'required' => ['more', 'days', 'people'], 'properties' => [
        'more' => ['type' => 'boolean'],
        'days' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['date', 'weekend', 'planned', 'there'], 'properties' => ['date' => ['type' => 'string', 'format' => 'date'], 'weekend' => ['type' => 'boolean'], 'planned' => ['type' => 'integer'], 'there' => ['type' => 'integer']]]],
        'people' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'name'], 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string'], 'hours' => ['type' => 'object', 'description' => 'Minutes to work in the period shown without ("full") and with ("free") approved absences, not in the view of a year; "assumed" when some of the days count with eight hours because no working time is set. Only of the token user and with the right to see the sort of an absence.', 'required' => ['full', 'free', 'assumed'], 'properties' => ['full' => ['type' => 'integer'], 'free' => ['type' => 'integer'], 'assumed' => ['type' => 'boolean']]], 'months' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['month', 'away', 'elsewhere', 'waiting'], 'properties' => ['month' => ['type' => 'string'], 'away' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']], 'elsewhere' => ['type' => 'object', 'description' => 'Work from another place, on a journey or in a training: no days absent.', 'additionalProperties' => ['type' => 'integer']], 'waiting' => ['type' => 'integer'], 'minutes' => ['type' => 'integer', 'description' => 'Absences by the hour'], 'waiting_minutes' => ['type' => 'integer']]]]]]],
    ]];

    private const array ROW = [
        'type' => 'object',
        'required' => ['id', 'type', 'start_date', 'end_date', 'halves'],
        'properties' => ['id' => ['type' => 'string'], 'type' => ['type' => 'string'], 'start_date' => ['type' => 'string', 'format' => 'date'], 'end_date' => ['type' => 'string', 'format' => 'date'], 'half_start' => ['type' => 'boolean'], 'half_end' => ['type' => 'boolean'], 'halves' => ['type' => 'integer', 'description' => '0 for an absence by the hour'], 'from_time' => ['type' => ['string', 'null'], 'description' => 'HH:MM, by the hour'], 'to_time' => ['type' => ['string', 'null']], 'minutes' => ['type' => ['integer', 'null']], 'note' => ['type' => ['string', 'null']], 'deputy' => ['type' => ['string', 'null']]],
    ];

    private const array CONFLICTS = ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['kind', 'name', 'from', 'to', 'waiting'], 'properties' => ['kind' => ['type' => 'string', 'enum' => ['person', 'milestone', 'sprint']], 'name' => ['type' => 'string'], 'project' => ['type' => ['string', 'null']], 'from' => ['type' => 'string', 'format' => 'date'], 'to' => ['type' => 'string', 'format' => 'date'], 'from_time' => ['type' => 'string', 'description' => 'HH:MM; only when somebody is away by the hour'], 'to_time' => ['type' => 'string'], 'waiting' => ['type' => 'boolean']]]];

    private const array ROWS = ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => [...self::ROW, 'properties' => [...self::ROW['properties'], 'person' => ['type' => 'string'], 'first_by' => ['type' => ['string', 'null']], 'waits_for' => ['type' => ['string', 'null']], 'booked' => ['type' => 'integer', 'description' => 'Whole days of the request with time already booked'], 'conflicts' => self::CONFLICTS]]]]];

    private const array HALVES = ['entitled' => ['type' => 'integer'], 'carried' => ['type' => 'integer'], 'approved' => ['type' => 'integer'], 'requested' => ['type' => 'integer'], 'left' => ['type' => 'integer'], 'available' => ['type' => 'integer', 'description' => 'Earned so far; only when vacation accrues'], 'minutes' => ['type' => 'object', 'description' => 'Minutes beside the half days, by figure; only with leave by the hour', 'additionalProperties' => ['type' => 'integer']], 'day_minutes' => ['type' => 'integer', 'description' => 'What one day is for the person; only with minutes']];

    private const array BALANCE = ['type' => 'object', 'required' => ['left'], 'properties' => self::HALVES];

    private const array PEOPLE = ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'name', 'left'], 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string'], 'region' => ['type' => ['string', 'null']], 'approver_id' => ['type' => ['string', 'null']], ...self::HALVES]]]]];

    private const array CARRY = ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'name', 'carried', 'carries', 'waiting', 'done', 'known', 'by_hand', 'came', 'overdrawn'], 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string'], 'carried' => ['type' => 'integer'], 'carries' => ['type' => 'integer'], 'waiting' => ['type' => 'integer'], 'done' => ['type' => 'boolean'], 'known' => ['type' => 'boolean', 'description' => 'Whether there is a year before to carry from; false for who was added later, they stay as they are'], 'by_hand' => ['type' => 'boolean', 'description' => 'A number entered by hand that a run for everybody replaces'], 'came' => ['type' => ['string', 'null'], 'format' => 'date', 'description' => 'Added in the year before without vacation days of their own there: the whole vacation of the company counts'], 'overdrawn' => ['type' => 'integer', 'description' => 'Taken in the year before beyond what there was; not taken off the new year'], 'minutes' => ['type' => 'object', 'description' => 'Minutes beside the half days, by figure; only with leave by the hour', 'additionalProperties' => ['type' => 'integer']], 'day_minutes' => ['type' => 'integer', 'description' => 'What one day is for the person; only with minutes']]]]]];

    private const array CARRIED = ['type' => 'object', 'required' => ['data', 'waiting'], 'properties' => [...self::PEOPLE['properties'], 'waiting' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'name', 'halves', 'minutes'], 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string'], 'halves' => ['type' => 'integer'], 'minutes' => ['type' => 'integer', 'description' => 'Beside the half days, by the hour']]]]]];

    private const array DAYS = ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'day', 'name'], 'properties' => ['id' => ['type' => 'string'], 'day' => ['type' => 'string', 'format' => 'date'], 'name' => ['type' => 'string']]]]]];

    #[ApiOperation(summary: 'Absences of the token user that touch a year ("year", default this one) and the vacation of that year, in half days.', scope: 'absences:read', permission: 'absences.request', response: ['type' => 'object', 'required' => ['data', 'vacation'], 'properties' => ['data' => ['type' => 'array', 'items' => self::ROW], 'vacation' => self::BALANCE]], tag: 'absences')]
    public function index(Request $request, Absences $absences, WorkCalendar $calendar): JsonResponse
    {
        $user = $this->currentUser($request);
        $year = AbsenceController::year($request, $calendar);

        return response()->json(['data' => AbsenceController::own($user, $year, $absences), 'vacation' => $absences->balance($user->id, $year)]);
    }

    #[ApiOperation(
        summary: 'Ask for an absence. Weekends, public holidays of the region and company days are not counted. Approved at once when nobody else could decide. With "from_time" and "to_time" by the hour on one day, when the company allows it, for vacation, personal reasons and time off for overtime.',
        scope: 'absences:write',
        permission: 'absences.request',
        response: ['type' => 'object', 'required' => ['id', 'status', 'halves'], 'properties' => ['id' => ['type' => 'string'], 'status' => ['type' => 'string'], 'halves' => ['type' => 'integer'], 'minutes' => ['type' => ['integer', 'null']]]],
        request: ['type' => 'object', 'required' => ['type', 'start_date', 'end_date'], 'properties' => ['type' => ['type' => 'string', 'enum' => ['vacation', 'sick', 'personal', 'overtime', 'training', 'travel', 'remote']], 'start_date' => ['type' => 'string', 'format' => 'date'], 'end_date' => ['type' => 'string', 'format' => 'date'], 'half_start' => ['type' => 'boolean'], 'half_end' => ['type' => 'boolean'], 'from_time' => ['type' => ['string', 'null'], 'description' => 'HH:MM'], 'to_time' => ['type' => ['string', 'null']], 'note' => ['type' => ['string', 'null']], 'deputy_id' => ['type' => ['string', 'null']]]],
        tag: 'absences',
    )]
    public function store(Request $request, Absences $absences): JsonResponse
    {
        return response()->json($absences->request($this->currentUser($request), AbsenceController::input($request))->only(['id', 'status', 'halves', 'minutes']));
    }

    #[ApiOperation(
        summary: 'Cancel an absence: the own one before it begins, or as an approver the one of somebody else with a "reason".',
        scope: 'absences:write',
        response: ['type' => 'object', 'required' => ['id', 'status'], 'properties' => ['id' => ['type' => 'string'], 'status' => ['type' => 'string']]],
        request: ['type' => 'object', 'properties' => ['reason' => ['type' => ['string', 'null']]]],
        tag: 'absences',
    )]
    public function cancel(Request $request, string $absence, Absences $absences): JsonResponse
    {
        $row = AbsenceController::cancelled($request, $this->currentUser($request), $absence, $absences);

        return response()->json(['id' => $row->id, 'status' => 'cancelled']);
    }

    #[ApiOperation(summary: 'End the deputy of an absence that is not over, the own one or as an approver: days and state stay, the deputy decides no longer.', scope: 'absences:write', response: ['type' => 'object', 'required' => ['id', 'deputy_id'], 'properties' => ['id' => ['type' => 'string'], 'deputy_id' => ['type' => 'null']]], notFound: true, tag: 'absences')]
    public function endDeputy(Request $request, string $absence, Absences $absences): JsonResponse
    {
        $row = AbsenceController::withoutDeputy($this->currentUser($request), $absence, $absences);

        return response()->json(['id' => $row->id, 'deputy_id' => $row->deputy_id]);
    }

    #[ApiOperation(summary: 'A month ("month", YYYY-MM, "this" or "last", default this one) of the people the token user may see; with "view=quarter" that month and the two after it, with "view=year" its year with the half days of each month in place of the single days; with "project_id" only those who were in a project the token user may choose, on their days in it, with "department_id" only the people of a department. "planned" and "there" of a day are half days: who would work and who does. The type is "absent" unless the token user may know it, and then every absence counts as not there.', scope: 'absences:read', permission: 'absences.request', response: self::TEAM, notFound: true, tag: 'absences')]
    public function team(Request $request, TeamCalendar $team, WorkCalendar $calendar): JsonResponse
    {
        $user = $this->currentUser($request);
        $month = MovingMonth::of($request->query('month'), $calendar->today()) ?? substr($calendar->today(), 0, 7);
        $months = AbsenceController::months($request->query('view'));
        $project = AbsenceController::project($request, $request->filled('project_id') ? $team->projects($user) : []);

        $department = AbsenceController::department($request, $request->filled('department_id') ? $team->departments($user) : []);

        return response()->json($months === 12 ? $team->year($user, (int) substr($month, 0, 4), $project, $department) : $team->month($user, $month, $months, $project, $department));
    }

    #[ApiOperation(summary: 'Absences of others that wait for a decision of the token user.', scope: 'absences:read', response: self::ROWS, tag: 'absences')]
    public function approvals(Request $request, Absences $absences, Conflicts $conflicts, Approvers $chosen): JsonResponse
    {
        $user = $this->currentUser($request);
        AbsenceController::ensureApprover($user);

        return response()->json(['data' => AbsenceController::waiting($user, $absences, $conflicts, $chosen)]);
    }

    #[ApiOperation(summary: 'What an absence of the token user from a day ("from") to a day ("to") would meet: people of the same projects who are away, milestones and sprints. It only warns.', scope: 'absences:read', permission: 'absences.request', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => self::CONFLICTS]], tag: 'absences')]
    public function conflicts(Request $request, Conflicts $conflicts): JsonResponse
    {
        return response()->json(['data' => AbsenceController::conflicts($request, $this->currentUser($request), $conflicts)]);
    }

    #[ApiOperation(
        summary: 'Approve or reject waiting absences; a rejection needs a reason. With two approvals, the first one leaves the request waiting. Ids that do not wait for the token user are skipped.',
        scope: 'absences:write',
        response: ['type' => 'object', 'required' => ['decided'], 'properties' => ['decided' => ['type' => 'integer']]],
        request: ['type' => 'object', 'required' => ['ids', 'decision'], 'properties' => ['ids' => ['type' => 'array', 'items' => ['type' => 'string']], 'decision' => ['type' => 'string', 'enum' => ['approve', 'reject']], 'reason' => ['type' => ['string', 'null']]]],
        tag: 'absences',
    )]
    public function decide(Request $request, Absences $absences): JsonResponse
    {
        return response()->json(['decided' => AbsenceController::decision($request, $this->currentUser($request), $absences)]);
    }

    #[ApiOperation(summary: 'Vacation of a year ("year", default this one) and region of every person, in half days.', scope: 'absences:read', permission: 'absences.manage', response: self::PEOPLE, tag: 'absences')]
    public function people(Request $request, Absences $absences, WorkCalendar $calendar): JsonResponse
    {
        return response()->json(['data' => AllowanceController::people(AbsenceController::year($request, $calendar), $absences)]);
    }

    #[ApiOperation(
        summary: 'Set the vacation of a person in a year (half days), the region of the public holidays and who decides on absences; a null region is the one of the company, a null approver everybody with the right. What is left out stays.',
        scope: 'absences:write',
        permission: 'absences.manage',
        response: self::BALANCE,
        request: ['type' => 'object', 'required' => ['year', 'halves', 'carried_halves'], 'properties' => ['year' => ['type' => 'integer'], 'halves' => ['type' => 'integer'], 'carried_halves' => ['type' => 'integer'], 'region' => ['type' => ['string', 'null']], 'approver_id' => ['type' => ['string', 'null']]]],
        tag: 'absences',
    )]
    public function updatePerson(Request $request, string $person, Absences $absences, AuditLog $audit): JsonResponse
    {
        $user = User::query()->whereNull('anonymized_at')->whereNotIn('user_type', ['portal', 'service'])->findOrFail($person);
        $year = AllowanceController::save($request, $user, $this->currentUser($request), $audit);

        return response()->json($absences->balance($user->id, $year));
    }

    #[ApiOperation(summary: 'What the carry-over would do for a year ("year", default this one), in half days: carried now, carried after it, and in requests of the year before nobody decided on. "done" is true when it ran for the person.', scope: 'absences:read', permission: 'absences.manage', response: self::CARRY, tag: 'absences')]
    public function carryPreview(Request $request, CarryOver $carryOver, WorkCalendar $calendar): JsonResponse
    {
        $request->validate(['year' => ['nullable', 'integer', 'min:2001', 'max:2099']]);

        return response()->json(['data' => $carryOver->preview(AbsenceController::year($request, $calendar))]);
    }

    #[ApiOperation(summary: 'Carry what was left of the year before into a year, up to the cap of the settings, for everybody or only for "people" (refused for a number entered by hand and for who was added later). From December of the year before on. Replaces what was carried before. Days in requests nobody decided on stay out; "waiting" names them.', scope: 'absences:write', permission: 'absences.manage', response: self::CARRIED, request: ['type' => 'object', 'required' => ['year'], 'properties' => ['year' => ['type' => 'integer'], 'people' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']]]], tag: 'absences')]
    public function carry(Request $request, Absences $absences, CarryOver $carryOver): JsonResponse
    {
        $year = AllowanceController::carryOver($request, $this->currentUser($request), $carryOver);
        $waiting = array_filter($carryOver->preview($year), fn (array $row): bool => $row['waiting'] > 0 || ($row['minutes']['waiting'] ?? 0) > 0);

        return response()->json(['data' => AllowanceController::people($year, $absences), 'waiting' => array_values(array_map(fn (array $row): array => ['id' => $row['id'], 'name' => $row['name'], 'halves' => $row['waiting'], 'minutes' => $row['minutes']['waiting'] ?? 0], $waiting))]);
    }

    #[ApiOperation(summary: 'Days off of the whole company in a year ("year", default this one).', scope: 'absences:read', permission: 'absences.manage', response: self::DAYS, tag: 'absences')]
    public function companyDays(Request $request, WorkCalendar $calendar): JsonResponse
    {
        return response()->json(['data' => AllowanceController::days(AbsenceController::year($request, $calendar))]);
    }

    #[ApiOperation(
        summary: 'Add a day off for the whole company. Absences asked for before keep their days.',
        scope: 'absences:write',
        permission: 'absences.manage',
        response: ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string']]],
        request: ['type' => 'object', 'required' => ['day', 'name'], 'properties' => ['day' => ['type' => 'string', 'format' => 'date'], 'name' => ['type' => 'string']]],
        tag: 'absences',
    )]
    public function storeDay(Request $request, AuditLog $audit): JsonResponse
    {
        return response()->json(['id' => AllowanceController::addDay($request, $this->currentUser($request), $audit)->id]);
    }

    #[ApiOperation(summary: 'Remove a day off of the company.', scope: 'absences:write', permission: 'absences.manage', response: ['type' => 'object', 'required' => ['removed'], 'properties' => ['removed' => ['type' => 'boolean']]], tag: 'absences')]
    public function destroyDay(Request $request, string $company_day, AuditLog $audit): JsonResponse
    {
        AllowanceController::removeDay(CompanyDay::query()->findOrFail($company_day), $this->currentUser($request), $audit);

        return response()->json(['removed' => true]);
    }
}
