<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Http;

use App\Api\ApiOperation;
use App\Authorization\RoleManager;
use App\Http\Controllers\Controller;
use App\I18n\TenantLanguages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\ServiceDesk\Domain\Clocks;
use Modules\ServiceDesk\Domain\Desk;
use Modules\ServiceDesk\Domain\RequestType;
use Modules\ServiceDesk\Domain\RequestTypes;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\Work\Contracts\Tasks;

class SettingsApiController extends Controller
{
    private const array TEXT = ['type' => 'string'];

    private const array NONE = ['type' => ['string', 'null']];

    private const array YES = ['type' => 'boolean'];

    private const array TEXTS = ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'description' => 'By language.'];

    private const array PUBLIC = ['type' => 'string', 'enum' => ServiceRequest::STATUSES];

    private const array DAYS = ['type' => 'integer', 'minimum' => 0, 'maximum' => 365, 'description' => 'Days after closing in which a customer can open a request again; 0 for never.'];

    private const array PAUSES = ['type' => 'boolean', 'description' => 'The clocks of a request stand still in this status; they always do while it waits for the customer.'];

    private const array OWNER = ['type' => 'boolean', 'description' => 'Customers read who is in charge of them, by the name "staff_names" allows; never while that is "team".'];

    private const array DEPUTIES = ['type' => 'boolean', 'description' => 'The deputy of an approved absence takes over the requests of who is away.'];

    private const array RULES_CLOSE = ['type' => 'boolean', 'description' => 'Rules may close requests of customers who do not answer, always after a reminder; off as long as nobody switched it on.'];

    private const array RATINGS = ['type' => 'boolean', 'description' => 'Contacts are asked how satisfied they are, 24 hours after a request was closed; only about what is closed after it was switched on.'];

    private const array RATING_KINDS = ['type' => 'array', 'items' => self::TEXT, 'description' => 'Kinds of requests they are asked about; empty for all.'];

    private const array LIMITS = [
        'limit_requests' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'description' => 'Requests one account of the portal may send in an hour.'], 'limit_messages' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'description' => 'Messages of one account, or of one sender by mail, in an hour.'],
        'limit_sender' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'description' => 'New requests of one sender by mail in 24 hours; more mails wait for a person.'], 'limit_mails' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10_000, 'description' => 'Mails of all senders that become requests or messages by themselves in 24 hours; more wait for a person.'],
    ];

    private const array NOTE = [...self::TEXTS, 'description' => 'What customers read where they write a new request, about AI and their data, by language. Empty: nothing.'];

    private const array SETTINGS = ['type' => 'object', 'required' => ['staff_names', 'welcome', 'two_factor'], 'properties' => [
        'staff_names' => ['type' => 'string', 'enum' => ['team', 'first', 'full'], 'description' => 'What customers read as the name of who answers.'], 'shows_owner' => self::OWNER, 'deputies_take' => self::DEPUTIES, 'rules_close' => self::RULES_CLOSE, 'ratings' => self::RATINGS, 'rating_kinds' => self::RATING_KINDS, 'welcome' => self::TEXTS, 'ai_note' => self::NOTE, 'two_factor' => ['type' => 'boolean', 'description' => 'Accounts of customers need a second factor.'], 'reopen_days' => self::DAYS, ...self::LIMITS,
        'storage' => ['type' => 'object', 'description' => 'Files of customers, in MB, and how much they may take.', 'properties' => ['used' => ['type' => 'integer'], 'share' => ['type' => 'integer']]],
        'workflows' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'name' => self::TEXT, 'statuses' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['key' => self::TEXT, 'name' => self::TEXT, 'public_status' => self::PUBLIC, 'pauses' => self::PAUSES]]]]]],
        'public_statuses' => ['type' => 'array', 'items' => self::PUBLIC],
    ]];

    private const array KIND = [
        'name' => self::TEXTS, 'description' => self::TEXTS, 'icon' => ['type' => 'string', 'enum' => RequestTypes::ICONS], 'issue_type_id' => ['type' => ['string', 'null'], 'description' => 'Type of the task; null for the usual one of the project.'], 'priority' => ['type' => 'string', 'enum' => Tasks::PRIORITIES],
        'skills' => ['type' => 'array', 'maxItems' => 20, 'items' => self::TEXT, 'description' => 'What somebody must know for it, out of the skills of the people of queues; for rules that give requests out.'],
        'only_requester' => ['type' => 'boolean', 'description' => 'Colleagues of the requester never see these.'], 'active' => self::YES,
        'questions' => ['type' => 'array', 'maxItems' => RequestTypes::QUESTIONS, 'items' => ['type' => 'object', 'required' => ['kind', 'label', 'required'], 'properties' => ['id' => self::NONE, 'kind' => ['type' => 'string', 'enum' => RequestTypes::KINDS], 'label' => self::TEXTS, 'required' => self::YES, 'field_id' => ['type' => ['string', 'null'], 'description' => 'Own field of the task the answer fills.'], 'options' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::NONE, 'label' => self::TEXTS]]]]]],
    ];

    private const array KIND_IN = ['type' => 'object', 'required' => ['name', 'icon', 'priority', 'only_requester', 'active', 'questions'], 'properties' => self::KIND];

    private const array KIND_OUT = ['type' => 'object', 'required' => ['id', 'name', 'questions', 'active'], 'properties' => ['id' => self::TEXT, ...self::KIND, 'missing' => ['type' => 'array', 'items' => self::TEXT, 'description' => 'Languages of the company in which a text is missing.']]];

    #[ApiOperation(summary: 'What customers see: names of staff, greeting, and the word for each status of a workflow.', scope: 'servicedesk:read', permission: 'servicedesk.portal.manage', response: self::SETTINGS, tag: 'servicedesk')]
    public function edit(Desk $desk, Tasks $tasks): JsonResponse
    {
        return response()->json(SettingsController::values($desk, $tasks));
    }

    #[ApiOperation(summary: 'Set names of staff, greeting and second factor of customers.', scope: 'servicedesk:write', permission: 'servicedesk.portal.manage', response: self::SETTINGS, request: ['type' => 'object', 'required' => ['staff_names', 'welcome', 'two_factor'], 'properties' => ['staff_names' => ['type' => 'string', 'enum' => ['team', 'first', 'full']], 'shows_owner' => self::OWNER, 'deputies_take' => self::DEPUTIES, 'rules_close' => self::RULES_CLOSE, 'ratings' => self::RATINGS, 'rating_kinds' => self::RATING_KINDS, 'welcome' => self::TEXTS, 'ai_note' => self::NOTE, 'two_factor' => self::YES, 'reopen_days' => self::DAYS, ...self::LIMITS]], tag: 'servicedesk')]
    public function update(Request $request, Desk $desk, Tasks $tasks, RoleManager $roles, TenantLanguages $languages): JsonResponse
    {
        SettingsController::saved($request, $desk, $roles, $languages, $this->currentUser($request));

        return response()->json(SettingsController::values($desk, $tasks));
    }

    #[ApiOperation(summary: 'Set the word customers read for statuses of a workflow, and in which of them the clocks of a request stand still. A mark counts from now on, also for requests that are in the status already.', scope: 'servicedesk:write', permission: 'servicedesk.portal.manage', response: self::SETTINGS, request: ['type' => 'object', 'required' => ['statuses'], 'properties' => ['statuses' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['workflow_id', 'status', 'public_status'], 'properties' => ['workflow_id' => self::TEXT, 'status' => self::TEXT, 'public_status' => self::PUBLIC, 'pauses' => self::PAUSES]]]]], tag: 'servicedesk')]
    public function statuses(Request $request, Desk $desk, Tasks $tasks, Clocks $clocks): JsonResponse
    {
        SettingsController::savedStatuses($request, $desk, $tasks, $clocks, $this->currentUser($request));

        return response()->json(SettingsController::values($desk, $tasks));
    }

    #[ApiOperation(summary: 'Kinds of requests with their questions.', scope: 'servicedesk:read', permission: 'servicedesk.request_types.manage', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::KIND_OUT]]], tag: 'servicedesk')]
    public function types(RequestTypes $types): JsonResponse
    {
        return response()->json(['data' => SettingsController::list($types)]);
    }

    #[ApiOperation(summary: 'Add a kind of request.', scope: 'servicedesk:write', permission: 'servicedesk.request_types.manage', response: self::KIND_OUT, status: 201, request: self::KIND_IN, tag: 'servicedesk')]
    public function storeType(Request $request, RequestTypes $types, TenantLanguages $languages): JsonResponse
    {
        return response()->json(SettingsController::type($types->save(null, SettingsController::typeInput($request, $languages), $this->currentUser($request)), $types), 201);
    }

    #[ApiOperation(summary: 'Change a kind of request. Requests that were sent keep the questions and answers of then.', scope: 'servicedesk:write', permission: 'servicedesk.request_types.manage', response: self::KIND_OUT, request: self::KIND_IN, tag: 'servicedesk')]
    public function updateType(Request $request, string $type, RequestTypes $types, TenantLanguages $languages): JsonResponse
    {
        return response()->json(SettingsController::type($types->save(RequestType::query()->findOrFail($type), SettingsController::typeInput($request, $languages), $this->currentUser($request)), $types));
    }
}
