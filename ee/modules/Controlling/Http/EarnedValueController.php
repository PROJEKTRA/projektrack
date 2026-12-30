<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Controlling\Domain\EarnedValue;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\Projects;

/** Earned value and the forecast of a project (S-1918). */
class EarnedValueController extends Controller
{
    private const array AMOUNT = ['type' => ['integer', 'null'], 'description' => 'In minor units; null when it is not known.'];

    private const array INDEX = ['type' => ['integer', 'null'], 'description' => 'In whole hundredths, 81 for 0.81; null when it is not known.'];

    private const array NAMES = ['type' => 'array', 'items' => ['type' => 'string']];

    private const array FORECAST = ['type' => 'object', 'required' => ['day', 'percent_complete', 'hours', 'without_planned_hours'], 'properties' => [
        'day' => ['type' => 'string', 'format' => 'date'], 'percent_complete' => ['type' => 'integer'],
        'hours' => ['type' => 'object', 'required' => ['planned_minutes', 'earned_minutes', 'approved_minutes', 'outside_minutes', 'at_completion_minutes', 'difference_minutes'], 'properties' => [
            'planned_minutes' => ['type' => 'integer'], 'earned_minutes' => ['type' => 'integer', 'description' => 'Planned hours times percent complete.'], 'approved_minutes' => ['type' => 'integer'],
            'outside_minutes' => ['type' => 'integer', 'description' => 'Approved on work packages without planned hours.'],
            'at_completion_minutes' => ['type' => ['integer', 'null'], 'description' => 'Planned times approved, divided by earned; null while nothing is earned.'], 'difference_minutes' => ['type' => ['integer', 'null']],
        ]],
        'without_planned_hours' => self::NAMES, 'without_planned_cost' => self::NAMES, 'without_days' => self::NAMES,
        'cost' => ['type' => 'object', 'description' => 'Only for who may see cost, with the scope rates:read.', 'required' => ['currency', 'planned_minor', 'planned_value_minor', 'earned_minor', 'actual_minor', 'outside_minor', 'without_cost', 'expenses_other', 'cost_index', 'time_index', 'at_completion_minor', 'difference_minor'], 'properties' => [
            'currency' => ['type' => 'string'], 'planned_minor' => ['type' => 'integer'], 'planned_value_minor' => self::AMOUNT, 'earned_minor' => ['type' => 'integer'], 'actual_minor' => self::AMOUNT,
            'outside_minor' => ['type' => 'integer', 'description' => 'Cost of work packages without a planned cost; not in the other figures.'], 'without_cost' => ['type' => 'integer', 'description' => 'Entries without a cost.'], 'expenses_other' => ['type' => 'integer', 'description' => 'Expenses in another currency that should be in the cost; with one the cost is not known.'],
            'cost_index' => self::INDEX, 'time_index' => self::INDEX, 'at_completion_minor' => self::AMOUNT, 'difference_minor' => self::AMOUNT,
        ]],
    ]];

    public function __construct(private readonly EarnedValue $values, private readonly Projects $projects, private readonly TenantContext $tenant) {}

    public function index(Request $request, string $project): Response
    {
        $user = $this->currentUser($request);
        $model = $this->project($user, $project);

        return Inertia::render('Controlling::EarnedValue', ['project' => ['id' => $model->id, 'number' => $model->number, 'name' => $model->name], 'forecast' => $this->values->of($model, $user, $this->today($user))]);
    }

    #[ApiOperation(summary: 'What the work done so far is worth in the plan and what the project will take in the end, in hours and, for who may see cost, in money: planned value, earned value, cost index, time index and cost at completion of today.', scope: 'controlling:read', permission: 'controlling.view', response: self::FORECAST, tag: 'controlling', notFound: true)]
    public function show(Request $request, string $project): JsonResponse
    {
        $user = $this->currentUser($request);

        return response()->json($this->values->of($this->project($user, $project), $user, $this->today($user)));
    }

    /** A project the person may not open is not there. */
    private function project(User $user, string $id): Project
    {
        $project = $this->projects->visibleTo($user)->findOrFail(strtolower($id));
        abort_unless($user->can('controlling.view', $project), 404);

        return $project;
    }

    private function today(User $user): string
    {
        return now($user->timezone ?? $this->tenant->current()->timezone)->toDateString();
    }
}
