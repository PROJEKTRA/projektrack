<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Automation\Http;

use App\Api\ApiOperation;
use App\Automation\Automations;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Automation\Domain\Definition;
use Modules\Automation\Domain\Engine;
use Modules\Automation\Domain\Rule;
use Modules\Automation\Domain\Rules;

class RuleApiController extends Controller
{
    private const array TEXT = ['type' => 'string'];

    private const array NULLABLE = ['type' => ['string', 'null']];

    private const array FREE = ['type' => 'object', 'additionalProperties' => true];

    private const array STEPS = ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['do', 'settings'], 'properties' => ['do' => self::TEXT, 'settings' => self::FREE]]];

    private const array CONDITIONS = ['type' => 'array', 'description' => 'For triggers about invoices, absences and time; all must hold. "op" is min or below for amounts and numbers, is or not for lists. An amount needs its currency.', 'items' => ['type' => 'object', 'required' => ['field', 'op', 'value'], 'properties' => ['field' => self::TEXT, 'op' => ['type' => 'string', 'enum' => ['min', 'below', 'is', 'not']], 'value' => ['oneOf' => [self::TEXT, ['type' => 'array', 'items' => self::TEXT]]], 'currency' => self::TEXT]]];

    private const array CONTENT = ['name' => self::TEXT, 'project_id' => self::NULLABLE, 'trigger' => self::TEXT, 'on' => self::FREE, 'query' => self::TEXT, 'conditions' => self::CONDITIONS, 'steps' => self::STEPS];

    private const array RULE = ['type' => 'object', 'required' => ['id', 'name', 'enabled', 'version', 'trigger', 'steps'], 'properties' => ['id' => self::TEXT, ...self::CONTENT, 'owner' => self::TEXT, 'enabled' => ['type' => 'boolean'], 'paused' => self::NULLABLE, 'version' => ['type' => 'integer'], 'next_run' => self::NULLABLE, 'hidden' => ['type' => 'boolean', 'description' => 'The conditions ask for what the user may not know: they are left out, and so are the runs.'], 'wrong' => ['type' => 'object', 'additionalProperties' => self::TEXT, 'description' => 'What a rule saved earlier says that cannot be taken any more, for example a price nobody can read: the message by its place, such as "steps.0.settings.price". Empty when all is well.']]];

    private const array ID = ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => self::TEXT]];

    private const array LOG = ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['do' => self::TEXT, 'what' => self::TEXT, 'ok' => ['type' => 'boolean']]]];

    #[ApiOperation(summary: 'The automation rules the user may see.', scope: 'automation:read', permission: 'automation.view', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::FREE]]], tag: 'automation')]
    public function index(Request $request, Rules $rules, Definition $definition): JsonResponse
    {
        $user = $this->currentUser($request);
        abort_if($rules->projects($user, 'automation.view') === [], 403);

        return response()->json(['data' => RuleController::rows($rules, $definition, $user)]);
    }

    #[ApiOperation(summary: 'Triggers and steps a rule can have, with their settings and the words for texts. Query: project_id for a rule of one project.', scope: 'automation:read', permission: 'automation.manage', response: ['type' => 'object', 'required' => ['triggers', 'actions'], 'properties' => ['triggers' => ['type' => 'array', 'items' => self::FREE], 'actions' => ['type' => 'array', 'items' => self::FREE]]], tag: 'automation')]
    public function choices(Request $request, Rules $rules, Definition $definition): JsonResponse
    {
        $user = $this->currentUser($request);

        return response()->json(RuleController::offered($definition, $user, RuleController::project($request, $rules, $user)));
    }

    #[ApiOperation(summary: 'A rule as it is now.', scope: 'automation:read', permission: 'automation.view', response: self::RULE, tag: 'automation')]
    public function show(Request $request, string $rule, Rules $rules): JsonResponse
    {
        return response()->json(RuleController::details($rules->find($rule, $this->currentUser($request)), $rules, $this->currentUser($request)));
    }

    #[ApiOperation(summary: 'The last 50 runs of a rule.', scope: 'automation:read', permission: 'automation.logs.view', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'status' => ['type' => 'string', 'enum' => ['done', 'failed', 'skipped', 'stopped', 'waiting', 'running']], 'item' => self::NULLABLE, 'person' => self::NULLABLE, 'version' => ['type' => 'integer'], 'at' => self::TEXT, 'resume_at' => self::NULLABLE, 'log' => self::LOG]]]]], tag: 'automation')]
    public function runs(Request $request, string $rule, Rules $rules): JsonResponse
    {
        $user = $this->currentUser($request);

        return response()->json(['data' => RuleController::log($rules->find($rule, $user), $user) ?? abort(403)]);
    }

    #[ApiOperation(summary: 'Make a rule. It is off until it is switched on, and does only what its owner may do.', scope: 'automation:write', permission: 'automation.manage', response: self::ID, status: 201, request: ['type' => 'object', 'required' => ['name', 'trigger', 'steps'], 'properties' => self::CONTENT], tag: 'automation')]
    public function store(Request $request, Rules $rules): JsonResponse
    {
        return response()->json(['id' => RuleController::save($request, null, $rules, $this->currentUser($request))->id], 201);
    }

    #[ApiOperation(summary: 'Change a rule; the user becomes its owner. "version" is the one you started from.', scope: 'automation:write', permission: 'automation.manage', response: self::RULE, request: ['type' => 'object', 'required' => ['name', 'trigger', 'steps', 'version'], 'properties' => [...self::CONTENT, 'version' => ['type' => 'integer']]], tag: 'automation')]
    public function update(Request $request, string $rule, Rules $rules): JsonResponse
    {
        return response()->json(RuleController::details(RuleController::save($request, $rule, $rules, $this->currentUser($request)), $rules, $this->currentUser($request)));
    }

    #[ApiOperation(summary: 'Switch a rule on or off. On also ends a pause and makes the user its owner.', scope: 'automation:write', permission: 'automation.manage', response: self::ID, request: ['type' => 'object', 'required' => ['enabled'], 'properties' => ['enabled' => ['type' => 'boolean']]], tag: 'automation')]
    public function switch(Request $request, string $rule, Rules $rules): JsonResponse
    {
        RuleController::turn($request, $rule, $rules, $this->currentUser($request));

        return response()->json(['id' => $rule]);
    }

    #[ApiOperation(summary: 'Delete a rule with its runs.', scope: 'automation:write', permission: 'automation.manage', response: ['type' => 'object', 'properties' => ['deleted' => ['type' => 'boolean']]], tag: 'automation')]
    public function destroy(Request $request, string $rule, Rules $rules): JsonResponse
    {
        $user = $this->currentUser($request);
        $rules->delete($rules->find($rule, $user, 'automation.manage'), $user);

        return response()->json(['deleted' => true]);
    }

    #[ApiOperation(summary: 'Say what a rule would do for an item, for example "PRO-12", without doing it.', scope: 'automation:write', permission: 'automation.manage', response: ['type' => 'object', 'required' => ['holds', 'log'], 'properties' => ['item' => self::NULLABLE, 'holds' => ['type' => 'boolean'], 'log' => self::LOG]], request: ['type' => 'object', 'required' => ['trigger', 'steps'], 'properties' => [...self::CONTENT, 'item' => self::TEXT]], tag: 'automation')]
    public function try(Request $request, Rules $rules, Definition $definition, Engine $engine, Automations $automations): JsonResponse
    {
        return response()->json(RuleController::trial($request, $rules, $definition, $engine, $automations, $this->currentUser($request)));
    }

    #[ApiOperation(summary: 'Start a rule with the trigger "by hand" on an item. The log is empty for who may not see the runs of the rule.', scope: 'automation:write', permission: 'automation.run_manual', response: ['type' => 'object', 'required' => ['status', 'log'], 'properties' => ['status' => self::TEXT, 'log' => self::LOG]], request: ['type' => 'object', 'required' => ['item'], 'properties' => ['item' => self::TEXT]], tag: 'automation')]
    public function start(Request $request, string $rule, Engine $engine): JsonResponse
    {
        $user = $this->currentUser($request);
        $run = RuleController::launch($request, $rule, $engine, $user);

        return response()->json(['status' => $run->status, 'log' => RuleController::readsLog(Rule::query()->findOrFail($run->automation_rule_id), $user) ? $run->log : []]);
    }
}
