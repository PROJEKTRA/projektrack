<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Projects\Domain\HealthRules;
use Modules\Projects\Domain\Project;

/** When a project is amber or red (S-1921): for the company with the rights of the settings, for one project with those to manage it. */
class HealthRuleController extends Controller
{
    private const array LIMIT = ['type' => ['integer', 'null']];

    /** Why a light is not green, for every answer that has one. */
    public const array REASONS = ['type' => 'array', 'description' => 'Why the light is not green: every rule that made it so. "rule" is null for one you may not see.', 'items' => ['type' => 'object', 'required' => ['rule'], 'properties' => ['rule' => ['type' => ['string', 'null'], 'enum' => ['hours', 'budget', 'margin', 'milestones', 'packages', 'completion', null]], 'percent' => ['type' => 'integer', 'description' => 'Rounded.'], 'at_least' => ['type' => 'boolean', 'description' => 'Something has no value yet: it is this much or more.'], 'limit' => ['type' => 'integer', 'description' => 'The limit that was passed, in percent.'], 'side' => ['type' => 'string', 'enum' => ['from', 'above', 'below'], 'description' => 'On which side of the limit it is.'], 'name' => ['type' => 'string'], 'days' => ['type' => 'integer']]]];

    /** What could not be counted for a light. */
    public const array UNKNOWN = ['type' => 'array', 'description' => 'Rules that are on and could not be counted, or not in full, because something is missing. A budget of money that is already used too much is in the reasons as well. "no_income": the margin, because there is no income yet.', 'items' => ['type' => 'string', 'enum' => ['hours', 'budget', 'margin', 'milestones', 'packages', 'completion', HealthRules::NO_INCOME]]];

    private const array SCHEMA = ['type' => 'object', 'required' => ['rules'], 'properties' => ['rules' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['rule', 'may', 'mode', 'amber', 'red', 'inherited'], 'properties' => [
        'rule' => ['type' => 'string', 'enum' => ['hours', 'budget', 'margin', 'milestones', 'packages', 'completion']],
        'may' => ['type' => 'boolean', 'description' => 'Whether you may see and change it: only who may see its figures. If not, the rest is null.'],
        'mode' => ['type' => ['string', 'null'], 'enum' => [...HealthRules::MODES, null], 'description' => '"inherit": nothing is said here; the company only for "hours".'],
        'amber' => self::LIMIT, 'red' => self::LIMIT,
        'inherited' => ['type' => ['object', 'null'], 'description' => 'What holds in this project with "inherit"; null when it is off, and in the rules of the company.', 'properties' => ['amber' => ['type' => 'integer'], 'red' => ['type' => 'integer']]],
    ]]]]];

    private const array INPUT = ['type' => 'object', 'required' => ['rules'], 'properties' => ['rules' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'object', 'required' => ['rule', 'mode'], 'properties' => [
        'rule' => ['type' => 'string', 'enum' => ['hours', 'budget', 'margin', 'milestones', 'packages', 'completion']], 'mode' => ['type' => 'string', 'enum' => HealthRules::MODES],
        'amber' => [...self::LIMIT, 'description' => 'Needed with "on".'], 'red' => [...self::LIMIT, 'description' => 'Needed with "on"; never before amber.'],
    ]]]]];

    private const string MEANING = 'Limits: "hours" and "budget" in percent of the budget used (amber from, red above), "margin" in percent of the income (below), "milestones" and "packages" in days late (from), "completion" in percent the cost at completion is above the planned cost (above; needs the module Controlling).';

    public function __construct(private readonly HealthRules $rules) {}

    public function edit(Request $request): Response
    {
        return $this->page(null, $this->currentUser($request));
    }

    public function update(Request $request): RedirectResponse
    {
        $this->rules->save(null, $this->input($request), $this->currentUser($request));

        return $this->saved(to_route('projects.health_rules.edit'));
    }

    public function editProject(Request $request, string $project): Response
    {
        return $this->page(Project::query()->findOrFail($project), $this->currentUser($request));
    }

    public function updateProject(Request $request, string $project): RedirectResponse
    {
        $this->rules->save(Project::query()->findOrFail($project), $this->input($request), $this->currentUser($request));

        return $this->saved(to_route('projects.health_rules.project.edit', $project));
    }

    #[ApiOperation(summary: 'The rules of the company for the light of its projects (S-1921). The worst rule counts. While the hours say "inherit", each project is amber from its own "amber_percent" and red above its hour budget. '.self::MEANING, scope: 'projects:read', permission: 'core.settings.manage', response: self::SCHEMA, tag: 'projects')]
    public function apiShow(Request $request): JsonResponse
    {
        return response()->json(['rules' => $this->rules->said(null, $this->currentUser($request))]);
    }

    #[ApiOperation(summary: 'Set the rules of the company for the light of its projects. A rule that is not sent stays. One on figures you may not see is refused. Approved status reports keep their light. '.self::MEANING, scope: 'core:admin', permission: 'core.settings.manage', response: self::SCHEMA, request: self::INPUT, tag: 'projects', invalid: true)]
    public function apiUpdate(Request $request): JsonResponse
    {
        $this->rules->save(null, $this->input($request), $this->currentUser($request));

        return $this->apiShow($request);
    }

    #[ApiOperation(summary: 'The rules one project has instead of those of the company; "inherit" where it has none. '.self::MEANING, scope: 'projects:read', permission: 'projects.manage,project', response: self::SCHEMA, tag: 'projects', notFound: true)]
    public function apiShowProject(Request $request, string $project): JsonResponse
    {
        return response()->json(['rules' => $this->rules->said(Project::query()->findOrFail($project), $this->currentUser($request))]);
    }

    #[ApiOperation(summary: 'Set rules for one project alone; "inherit" goes back to those of the company. A rule that is not sent stays. One on figures you may not see is refused. '.self::MEANING, scope: 'projects:write', permission: 'projects.manage,project', response: self::SCHEMA, request: self::INPUT, tag: 'projects', notFound: true, invalid: true)]
    public function apiUpdateProject(Request $request, string $project): JsonResponse
    {
        $this->rules->save(Project::query()->findOrFail($project), $this->input($request), $this->currentUser($request));

        return $this->apiShowProject($request, $project);
    }

    private function page(?Project $project, User $user): Response
    {
        return Inertia::render('Projects::HealthRules', [
            'project' => $project?->only(['id', 'name']),
            'rules' => $this->rules->said($project, $user),
        ]);
    }

    private function saved(RedirectResponse $to): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __('projects:health_rules.saved')]);

        return $to;
    }

    /** @return list<array{rule: string, mode: string, amber: int|null, red: int|null}> */
    private function input(Request $request): array
    {
        $rules = [
            'rules' => ['required', 'list', 'max:'.count(HealthRules::RULES)],
            'rules.*' => ['array:rule,mode,amber,red'],
            'rules.*.rule' => ['required', 'string', 'distinct:strict', Rule::in($this->rules->rules())],
            'rules.*.mode' => ['required', 'string', Rule::in(HealthRules::MODES)],
        ];
        $sent = $request->input('rules');
        foreach (is_array($sent) ? $sent : [] as $i => $row) {
            $range = HealthRules::RULES[is_array($row) && is_string($row['rule'] ?? null) ? $row['rule'] : ''] ?? null;
            if ($range === null) {
                continue;
            }
            foreach (['amber', 'red'] as $field) {
                $rules["rules.{$i}.{$field}"] = ["required_if:rules.{$i}.mode,on", 'nullable', 'integer:strict', "between:{$range[0]},{$range[1]}"];
            }
        }
        $request->validate($rules);
        $limit = fn (mixed $value): ?int => is_int($value) ? $value : null;

        return array_values(array_map(function (mixed $row) use ($limit): array {
            $row = is_array($row) ? $row : [];

            return ['rule' => is_string($row['rule'] ?? null) ? $row['rule'] : '', 'mode' => is_string($row['mode'] ?? null) ? $row['mode'] : '', 'amber' => $limit($row['amber'] ?? null), 'red' => $limit($row['red'] ?? null)];
        }, $request->array('rules')));
    }
}
