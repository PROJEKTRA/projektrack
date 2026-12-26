<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Http;

use App\Authorization\OnBehalf;
use App\Authorization\StandIn;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Lists;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Timesheets\Contracts\BookingRoles;
use Modules\Timesheets\Contracts\RatesSetByHand;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timesheets;

/**
 * Submitted time the user may decide on (S-0947). Never the own.
 */
class ApprovalController extends Controller
{
    /** Entries on the page; what is not shown cannot be decided. */
    public const int SHOWN = 500;

    public function index(Request $request, Timesheets $timesheets, ProjectDirectory $projects, OnBehalf $behalf): Response
    {
        $user = $this->currentUser($request);
        abort_unless($timesheets->decides($user), 403);
        // Whom and which month there is something of to decide on (S-1825). A choice that is empty by now is none.
        // Read once and plainly: with DISTINCT some databases went through all time ever booked.
        $pending = $timesheets->pendingFor($user)->toBase()->get(['user_id', 'work_date']);
        $people = User::query()->whereIn('id', $pending->pluck('user_id')->unique())->orderBy('name')->orderBy('id')->get(['id', 'tenant_id', 'name']);
        $names = $people->pluck('name', 'id');
        $months = array_values(array_unique(array_map(fn (string $day): string => substr($day, 0, 7), Lists::strings($pending->pluck('work_date')))));
        sort($months);
        $person = $people->contains('id', $request->query('person')) ? $request->string('person')->toString() : null;
        $month = in_array($request->query('month'), $months, true) ? $request->string('month')->toString() : null;
        $seen = now()->toIso8601String();
        [$entries, $left] = self::waiting($timesheets, $user, $person, $month);
        $packages = $projects->workPackages(array_values($entries->map(fn (TimeEntry $e): string => $e->work_package_id)->unique()->all()));

        $byHand = array_flip(app(RatesSetByHand::class)->among(array_values($entries->map(fn (TimeEntry $e): string => $e->id)->all())));

        // Which job it was changes the price, so the approver sees its name (BL-113).
        // Time without one is priced at the main job when approved.
        $roles = app(BookingRoles::class);
        $main = [];
        foreach ($entries->groupBy('user_id') as $id => $of) {
            $main[$id] = $roles->ofAll((string) $id, Lists::strings($of->pluck('project_id')->unique()));
        }
        $jobOf = fn (TimeEntry $e): ?string => $e->job_role_id ?? $main[$e->user_id][$e->project_id][0]['id'] ?? null;
        $jobs = $roles->names($entries->map($jobOf)->all());
        $for = $timesheets->decidesFor($user, array_values($entries->map(fn (TimeEntry $e): string => $e->id)->all()));

        return Inertia::render('Timesheets::Approvals', [
            'people' => $people->map(fn (User $u): array => ['value' => $u->id, 'text' => $u->name])->all(),
            'months' => $months,
            'filters' => ['person' => $person ?? '', 'month' => $month ?? ''],
            'left' => $left,
            // Whose deputy the user is today (S-1844).
            'standsFor' => array_map(fn (StandIn $s): array => ['name' => $s->person->name, 'until' => $s->until], $behalf->people($user, 'timesheets.approve')),
            // Sent back with a decision, so nothing handed in again meanwhile is approved unseen.
            'seen' => $seen,
            'entries' => $entries->map(fn (TimeEntry $e): array => [
                ...$e->only(['id', 'duration_minutes', 'billable_minutes', 'description']),
                'date' => $e->work_date->toDateString(),
                'user' => $names->get($e->user_id) ?? '',
                'package' => ($packages[$e->work_package_id]['code'] ?? '').' '.($packages[$e->work_package_id]['name'] ?? ''),
                'project' => $packages[$e->work_package_id]['project'] ?? '',
                'rate_by_hand' => isset($byHand[$e->id]),
                'role' => $jobs[$jobOf($e) ?? ''] ?? null,
                'for' => isset($for[$e->id]) ? $for[$e->id]->name : null,
            ])->all(),
        ]);
    }

    public function decide(Request $request, Timesheets $timesheets): RedirectResponse
    {
        $count = self::decided($request, $timesheets, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('timesheets:decided', ['count' => $count])]);

        return to_route('timesheets.approvals.index', array_filter(['person' => $request->query('person'), 'month' => $request->query('month')], fn (mixed $v): bool => is_string($v) && $v !== ''));
    }

    /**
     * What waits for this person, the oldest of each person first, at most as many as fit on the page.
     *
     * @return array{0: Collection<int, TimeEntry>, 1: int} the entries, and how many more there are
     */
    public static function waiting(Timesheets $timesheets, User $user, ?string $person, ?string $month): array
    {
        $query = $timesheets->pendingFor($user)->when($person !== null, fn (Builder $q) => $q->where('user_id', $person))
            ->when($month !== null, fn (Builder $q) => $q->whereDate('work_date', '>=', "{$month}-01")->whereDate('work_date', '<=', CarbonImmutable::parse("{$month}-01", 'UTC')->endOfMonth()->toDateString()));
        $entries = (clone $query)->orderBy('user_id')->orderBy('work_date')->orderBy('id')->limit(self::SHOWN)->get();
        $timesheets->foresee($entries);

        return [$entries, $entries->count() < self::SHOWN ? 0 : $query->count() - self::SHOWN];
    }

    /** Approve or return what was chosen, for the page and the API. */
    public static function decided(Request $request, Timesheets $timesheets, User $user): int
    {
        abort_unless($timesheets->decides($user), 403);
        /** @var array{ids: list<string>, decision: string, reason?: string|null, seen?: string|null} $data */
        $data = Validator::make($request->all(), [
            'ids' => ['required', 'list', 'min:1', 'max:'.self::SHOWN],
            'ids.*' => ['ulid'],
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'reason' => ['nullable', 'required_if:decision,reject', 'string', 'max:500'],
            'seen' => ['nullable', 'date'],
        ])->validate();

        return $data['decision'] === 'approve' ? $timesheets->approve($user, $data['ids'], $request->date('seen')?->utc()) : $timesheets->reject($user, $data['ids'], $data['reason'] ?? '');
    }
}
