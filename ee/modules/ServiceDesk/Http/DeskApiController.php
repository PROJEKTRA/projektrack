<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Files\FileStore;
use App\Http\Controllers\Controller;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\ServiceDesk\Domain\Handover;
use Modules\ServiceDesk\Domain\Placing;
use Modules\ServiceDesk\Domain\Queues;
use Modules\ServiceDesk\Domain\ReplyDraft;
use Modules\ServiceDesk\Domain\RequestFilter;
use Modules\ServiceDesk\Domain\RequestReader;
use Modules\ServiceDesk\Domain\Requests;
use Modules\ServiceDesk\Domain\RequestTypes;
use Modules\ServiceDesk\Domain\ServiceClock;
use Modules\ServiceDesk\Domain\ServiceQueue;
use Modules\ServiceDesk\Domain\ServiceRating;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\ServiceDesk\Domain\Sorter;
use Modules\ServiceDesk\Domain\Targets;
use Modules\Work\Contracts\Tasks;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DeskApiController extends Controller
{
    private const array TEXT = ['type' => 'string'];

    private const array NONE = ['type' => ['string', 'null']];

    private const array AT = ['type' => 'string', 'format' => 'date-time'];

    private const array MAYBE = ['type' => ['string', 'null'], 'format' => 'date-time'];

    private const array CLOCK = ['kind' => ['type' => 'string', 'enum' => ServiceClock::KINDS, 'description' => 'First reply or solution.'], 'state' => ['type' => 'string', 'enum' => ['running', 'paused', 'ended']], 'due_at' => self::MAYBE, 'left_minutes' => ['type' => ['integer', 'null'], 'description' => 'Minutes of service left.'], 'missed_at' => self::MAYBE];

    private const array ROW = ['id' => self::TEXT, 'number' => ['type' => 'string', 'description' => 'What the customer calls it, for example R-1042.'], 'subject' => self::TEXT, 'company' => self::TEXT, 'requester' => self::TEXT, 'public_status' => ['type' => 'string', 'enum' => ServiceRequest::STATUSES], 'arrived_at' => self::AT, 'channel' => ['type' => 'string', 'enum' => ServiceRequest::CHANNELS, 'description' => 'How it came.'], 'type' => self::NONE, 'task' => ['type' => ['object', 'null'], 'description' => 'null while the request waits for a project.', 'properties' => ['id' => self::TEXT, 'key' => self::TEXT, 'status' => self::TEXT, 'assignee' => self::NONE, 'project_id' => self::TEXT]], 'priority' => ['type' => 'string', 'enum' => Tasks::PRIORITIES, 'description' => 'Of its task; without one, of its kind.'], 'clock' => ['type' => ['object', 'null'], 'description' => 'The target that is due next; null without one.', 'properties' => self::CLOCK], 'sample' => ['type' => 'boolean', 'description' => 'Part of the sample of the service desk, not a request of a customer.']];

    private const array QUEUE_PARTS = ['name' => self::TEXT, 'sort' => ['type' => 'string', 'enum' => RequestFilter::SORTS], 'filter' => ['type' => 'object', 'description' => 'priority and status take several with commas between; assignee is me, none or an id.', 'properties' => ['company_id' => self::TEXT, 'request_type_id' => self::TEXT, 'channel' => ['type' => 'string', 'enum' => ServiceRequest::CHANNELS], 'project_id' => self::TEXT, 'priority' => self::TEXT, 'status' => self::TEXT, 'assignee' => self::TEXT]], 'head_id' => [...self::NONE, 'description' => 'Whom rules tell when something is wrong in it.'], 'handed_only' => ['type' => 'boolean', 'description' => 'Holds only what a rule handed to it.'], 'people' => ['type' => 'array', 'items' => self::TEXT, 'description' => 'Among whom a rule gives its requests out, in this order.']];

    private const array QUEUE = ['key' => ['type' => 'string', 'description' => 'What "queue" takes in the list of requests.'], ...self::QUEUE_PARTS, 'own' => ['type' => 'boolean', 'description' => 'Added by the company.']];

    private const array QUEUE_IN = ['type' => 'object', 'required' => ['name', 'filter', 'sort'], 'properties' => self::QUEUE_PARTS];

    private const array THING = ['type' => ['object', 'null'], 'properties' => ['id' => self::TEXT, 'name' => self::TEXT]];

    private const array SORTING = ['type' => ['object', 'null'], 'description' => 'The last proposal of AI for kind, queue and priority; null without one. No customer reads it.', 'properties' => ['state' => ['type' => 'string', 'enum' => ['proposed', 'set', 'accepted', 'changed', 'dismissed', 'undone', 'empty'], 'description' => 'set: by itself, for a rule. empty: AI was not sure of anything.'], 'rule' => [...self::NONE, 'description' => 'The rule that asked; null when a person did.'], 'by' => [...self::NONE, 'description' => 'Who decided.'], 'proposed' => ['type' => 'object', 'properties' => ['kind' => self::THING, 'queue' => self::THING, 'priority' => self::NONE]], 'set' => ['type' => ['object', 'array'], 'description' => 'What was changed in the request, by name.'], 'unsure' => ['type' => 'array', 'items' => self::TEXT, 'description' => 'What AI was not sure of.'], 'reason' => self::NONE, 'undo' => ['type' => 'boolean'], 'choices' => ['type' => ['object', 'null'], 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['value' => self::TEXT, 'text' => self::TEXT]]]]]];

    private const array DETAILS = ['type' => 'object', 'required' => ['id', 'number', 'subject', 'public_status', 'messages', 'history'], 'properties' => [
        ...self::ROW, 'company_id' => self::TEXT, 'only_requester' => ['type' => 'boolean'], 'solved_at' => ['type' => ['string', 'null'], 'format' => 'date-time'], 'said_solved_at' => ['type' => ['string', 'null'], 'format' => 'date-time', 'description' => 'The customer said it is solved, and the workflow asks staff for something before it closes.'], 'follows' => ['type' => ['object', 'null'], 'description' => 'The closed request this one is about.', 'properties' => ['id' => self::NONE, 'number' => self::TEXT]], 'mails_stopped' => ['type' => 'boolean', 'description' => 'The contact stopped the mails about this request.'], 'nobody_reads' => ['type' => 'boolean', 'description' => 'Nobody at the customer has access or gets mails: a reply is kept, and nobody reads it.'], 'staff_names' => ['type' => 'string', 'enum' => ['team', 'first', 'full']], 'delivery' => ['type' => ['object', 'null'], 'description' => 'Only when the last mail to the customer did not arrive: queued (it is tried again), failed, or bounced (the address gets nothing until somebody confirms it).', 'properties' => ['state' => ['type' => 'string', 'enum' => ['queued', 'failed', 'bounced']], 'email' => self::TEXT]], 'cover' => ['type' => ['object', 'null'], 'description' => 'Who stands in for the person who has it, and until which day; never why.', 'properties' => ['until' => ['type' => 'string', 'format' => 'date'], 'deputy' => self::TEXT]],
        'contact_id' => self::NONE, 'entered_by' => ['type' => ['string', 'null'], 'description' => 'Who of the company entered it for the customer.'],
        'hours' => ['type' => ['object', 'null'], 'description' => 'Hours planned for the contract of the request in the month or quarter of today; null without any. "periods" needs projects.budget.view or the lead of the project, and the scope projects:read. Without them only "ask" once the hours are used up: who leads the project. No customer reads them.', 'properties' => ['contract' => self::TEXT, 'not_running' => ['type' => ['object', 'null'], 'description' => 'The contract offers no hours today: it has ended, is closed, or has not started.', 'properties' => ['why' => ['type' => 'string', 'enum' => ['ended', 'closed', 'not_started']], 'on' => ['type' => ['string', 'null'], 'format' => 'date']]], 'periods' => ['type' => ['array', 'null'], 'items' => ['type' => 'object', 'properties' => ['period' => ['type' => 'string', 'enum' => ['month', 'quarter']], 'from' => ['type' => 'string', 'format' => 'date'], 'to' => ['type' => 'string', 'format' => 'date'], 'minutes' => ['type' => 'integer'], 'used_minutes' => ['type' => 'integer', 'description' => 'Approved working time before rounding.'], 'waiting_minutes' => ['type' => 'integer', 'description' => 'Booked and not approved yet.'], 'left_minutes' => ['type' => 'integer', 'description' => 'Below 0 when more is used than planned.'], 'part' => ['type' => 'boolean', 'description' => 'The contract starts within this period, which has the full hours all the same.']]]], 'ask' => self::NONE]],
        'time' => ['type' => 'object', 'properties' => ['minutes' => ['type' => 'integer', 'description' => 'On the task and its parts, by everybody.'], 'book' => ['type' => 'boolean'], 'today' => ['type' => 'string', 'format' => 'date'], 'roles' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'name' => self::TEXT]]]]],
        'clocks' => ['type' => ['object', 'null'], 'description' => 'Targets of the request and how far they are; null without any. No customer reads them.', 'properties' => ['from' => ['type' => 'string', 'enum' => Targets::SCOPES], 'contract' => self::NONE, 'replied' => ['type' => 'boolean', 'description' => 'Somebody wrote to the customer. The time for the first reply also ends when the request is solved without a word.'], 'clocks' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [...self::CLOCK, 'target_minutes' => ['type' => ['integer', 'null']], 'used_minutes' => ['type' => 'integer', 'description' => 'Minutes of service so far, without those it stood still.'], 'ended_at' => self::MAYBE]]]]],
        'steps' => ['type' => 'array', 'description' => 'Steps of the task you can take now that ask for nothing more.', 'items' => ['type' => 'object', 'properties' => ['to' => self::TEXT, 'name' => self::TEXT]]],
        'answers' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['label' => self::TEXT, 'value' => self::TEXT]]],
        'ratings' => ['type' => 'array', 'description' => 'How satisfied the contact is, one entry for each closing, the latest first; empty while nobody is asked.', 'items' => ['type' => 'object', 'properties' => [
            'state' => ['type' => 'string', 'enum' => ['answered', 'asked', 'lost', ...ServiceRating::REASONS], 'description' => 'lost: the mail with the question did not arrive. nobody, unwanted, recent: nobody was asked, because nobody gets mails about it, the address wants no questions, or it was asked in the last 30 days.'],
            'closed_at' => self::AT, 'score' => ['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => 5], 'comment' => ['type' => ['string', 'null']], 'answered_at' => ['type' => ['string', 'null'], 'format' => 'date-time'],
        ]]],
        'messages' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'side' => ['type' => 'string', 'enum' => ['customer', 'staff']], 'author' => self::TEXT, 'body' => self::NONE, 'by_mail' => ['type' => 'boolean', 'description' => 'It came by mail: nobody signed in, so the sender is what the mail says.'], 'rule' => ['type' => ['string', 'null'], 'description' => 'The name of the rule that wrote it.'], 'quoted' => ['type' => ['string', 'null'], 'description' => 'Earlier mails below the text, and what is longer than a message.'], 'held_back' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['name' => self::TEXT, 'why' => self::TEXT]], 'description' => 'Files of the mail that did not come through.'], 'removed_at' => self::NONE, 'removed_by' => self::NONE, 'at' => self::AT, 'files' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'name' => self::TEXT, 'bytes' => ['type' => 'integer'], 'scanned' => ['type' => 'boolean']]]]]]],
        'history' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'kind' => self::TEXT, 'at' => self::AT, 'by' => self::NONE, 'data' => ['type' => ['object', 'array']]]]],
        'sorting' => self::SORTING,
        'may' => ['type' => 'object', 'additionalProperties' => ['type' => 'boolean']],
    ]];

    private const array DONE = ['type' => 'object', 'required' => ['done'], 'properties' => ['done' => ['type' => 'boolean']]];

    #[ApiOperation(summary: 'Requests of customers you see, 50 per page ("page"), in the order of the queue. "queue": new (the usual: nobody has them yet), mine, waiting, open, solved, unplaced for those without a project, which needs servicedesk.agent, or the key of a queue of the company. With one of the filters it is all requests you see that fit: "q" (number, customer, who asked, or a word in subject, messages and notes), company_id, request_type_id, project_id, priority and status (several with commas), assignee (me, none or an id), older (days), sort (oldest, newest, priority, due).', scope: 'servicedesk:read', permission: 'servicedesk.view_queues', response: ['type' => 'object', 'required' => ['data', 'page', 'pages', 'total'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => self::ROW]], 'page' => ['type' => 'integer'], 'pages' => ['type' => 'integer'], 'total' => ['type' => 'integer']]], tag: 'servicedesk')]
    public function index(Request $request, RequestReader $reader, Queues $queues, RequestFilter $filter, RequestViews $views): JsonResponse
    {
        $user = $this->currentUser($request);
        $request->validate(array_map(fn (array $rule): array => ['sometimes', ...$rule], $filter->listRules()));
        [, $page] = DeskController::listed($request, $queues, $views->fit($request->query(), $user, ''), $user);

        return response()->json(['data' => $reader->rows($page->getCollection()), 'page' => $page->currentPage(), 'pages' => $page->lastPage(), 'total' => $page->total()]);
    }

    #[ApiOperation(summary: 'The requests of a queue or of a filter as a file, with the columns of the page: "format" is xlsx (the usual) or csv, the rest as in the list. At most 10 000.', scope: 'servicedesk:read', permission: 'servicedesk.view_queues', response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], tag: 'servicedesk')]
    public function export(Request $request, RequestReader $reader, Queues $queues, RequestFilter $filter, RequestViews $views, AuditLog $audit, TenantContext $tenant): Response
    {
        $request->validate(array_map(fn (array $rule): array => ['sometimes', ...$rule], $filter->listRules()));

        return DeskController::exported($request, $reader, $queues, $views, $audit, $tenant, $this->currentUser($request));
    }

    #[ApiOperation(summary: 'The queues of the service desk, each with the number of requests in it that you see.', scope: 'servicedesk:read', permission: 'servicedesk.view_queues', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [...self::QUEUE, 'count' => ['type' => 'integer']]]]]], tag: 'servicedesk')]
    public function queues(Request $request, Queues $queues): JsonResponse
    {
        return response()->json(['data' => array_map(fn (array $q): array => [...$q, 'filter' => (object) $q['filter']], $queues->counted($this->currentUser($request)))]);
    }

    #[ApiOperation(summary: 'Add a queue for everybody. Each person finds in it only requests they see.', scope: 'servicedesk:write', permission: 'servicedesk.portal.manage', response: ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => self::TEXT]], status: 201, request: self::QUEUE_IN, tag: 'servicedesk')]
    public function storeQueue(Request $request, Queues $queues, RequestFilter $filter): JsonResponse
    {
        return response()->json(['id' => DeskController::queue($request, null, $queues, $filter, $this->currentUser($request))->id], 201);
    }

    #[ApiOperation(summary: 'Change a queue of the company.', scope: 'servicedesk:write', permission: 'servicedesk.portal.manage', response: ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => self::TEXT]], request: self::QUEUE_IN, tag: 'servicedesk')]
    public function updateQueue(Request $request, string $queue, Queues $queues, RequestFilter $filter): JsonResponse
    {
        return response()->json(['id' => DeskController::queue($request, $queue, $queues, $filter, $this->currentUser($request))->id]);
    }

    #[ApiOperation(summary: 'Remove a queue of the company. Its requests stay.', scope: 'servicedesk:write', permission: 'servicedesk.portal.manage', response: self::DONE, tag: 'servicedesk')]
    public function destroyQueue(Request $request, string $queue, Queues $queues): JsonResponse
    {
        $queues->delete(ServiceQueue::query()->findOrFail($queue), $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'The kinds of requests in use, with the questions each of them asks. Without any kind there is one entry whose "id" is null.', scope: 'servicedesk:read', permission: 'servicedesk.view_queues', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::NONE, 'name' => self::TEXT, 'description' => self::TEXT, 'icon' => self::TEXT, 'questions' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'kind' => ['type' => 'string', 'enum' => RequestTypes::KINDS], 'label' => self::TEXT, 'required' => ['type' => 'boolean'], 'options' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'label' => self::TEXT]]]]]]]]]]], tag: 'servicedesk')]
    public function kinds(RequestTypes $types): JsonResponse
    {
        return response()->json(['data' => $types->offered()]);
    }

    #[ApiOperation(summary: 'Take a request that nobody has: you become the assignee of its task. When somebody has it already, the answer is 422 and says who.', scope: 'servicedesk:write', permission: 'servicedesk.agent', response: self::DONE, tag: 'servicedesk')]
    public function take(Request $request, string $item, RequestReader $reader, Tasks $tasks): JsonResponse
    {
        DeskController::taken($item, $reader, $tasks, $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'After an absence: how many requests your deputy still has of yours, and who has them. Zero while you are away, and when there is nothing to take back.', scope: 'servicedesk:read', permission: 'servicedesk.agent', response: ['type' => 'object', 'required' => ['count', 'names'], 'properties' => ['count' => ['type' => 'integer'], 'names' => ['type' => 'array', 'items' => self::TEXT]]], tag: 'servicedesk')]
    public function handovers(Request $request, Handover $handover): JsonResponse
    {
        return response()->json($handover->offer($this->currentUser($request)) ?? ['count' => 0, 'names' => []]);
    }

    #[ApiOperation(summary: 'Take these requests back ("take": true), or leave them with the deputy. What the deputy was given for himself is not among them.', scope: 'servicedesk:write', permission: 'servicedesk.agent', response: ['type' => 'object', 'required' => ['taken'], 'properties' => ['taken' => ['type' => 'integer']]], request: ['type' => 'object', 'required' => ['take'], 'properties' => ['take' => ['type' => 'boolean']]], tag: 'servicedesk')]
    public function settle(Request $request, Handover $handover): JsonResponse
    {
        $request->validate(['take' => ['required', 'boolean']]);

        return response()->json(['taken' => $handover->settle($this->currentUser($request), $request->boolean('take'))]);
    }

    #[ApiOperation(summary: 'Enter a request for a customer. Without "channel" it came by a program (api), without a name when "contact_id" and "requester_name" are missing, and "answers" holds what the kind asks for, by the id of the question (GET kinds): text, for a choice the id of the option, for several a list; files as multipart/form-data in "answer_files". A missing one is a 422 on answers.<id>. After a call "channel" says how you heard of it. It counts from "called_at", local time of the person as 2027-02-15T09:10, never in the future; without it, from now. "contact_id" is a contact of the customer; after a call without one, "requester_name" says who called. "receipt" tells the contact by mail that it has arrived. The same "key" sent again by the same person is one request: the answer names the first one.', scope: 'servicedesk:write', permission: 'servicedesk.agent', response: ['type' => 'object', 'required' => ['id', 'number'], 'properties' => ['id' => self::TEXT, 'number' => self::TEXT]], status: 201, request: ['type' => 'object', 'required' => ['company_id', 'subject', 'body'], 'properties' => ['company_id' => self::TEXT, 'contact_id' => self::NONE, 'requester_name' => self::NONE, 'request_type_id' => self::NONE, 'subject' => self::TEXT, 'body' => self::TEXT, 'channel' => ['type' => 'string', 'enum' => [ServiceRequest::API, ...ServiceRequest::ENTERED]], 'answers' => ['type' => 'object', 'additionalProperties' => ['type' => ['string', 'number', 'array'], 'items' => self::TEXT]], 'called_at' => self::NONE, 'receipt' => ['type' => 'boolean'], 'key' => self::NONE]], tag: 'servicedesk')]
    public function store(Request $request, Requests $requests, CompanyDirectory $companies, TenantContext $tenant, RequestTypes $types): JsonResponse
    {
        $made = DeskController::entered($request, $requests, $companies, $tenant, $this->currentUser($request), $types);

        return response()->json(['id' => $made->id, 'number' => $made->label()], 201);
    }

    #[ApiOperation(summary: 'Book minutes of yours on the task of a request. A request that waits for a project needs "project_id" and "work_package_id" too: it gets them with the time, both or nothing, and the token needs servicedesk:write as well.', scope: 'timesheets:write', permission: 'timesheets.book', response: self::DONE, request: ['type' => 'object', 'required' => ['date', 'minutes'], 'properties' => ['date' => ['type' => 'string', 'format' => 'date'], 'minutes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1500], 'note' => self::NONE, 'job_role_id' => self::NONE, 'project_id' => self::NONE, 'work_package_id' => self::NONE]], tag: 'servicedesk')]
    public function time(Request $request, string $item, RequestReader $reader, Placing $placing, Tasks $tasks): JsonResponse
    {
        $user = $this->currentUser($request);
        // A request that waits gets its project and its task with the time.
        abort_if($reader->find($item, $user)->unplaced() && ! $user->tokenCan('servicedesk:write'), 403);
        DeskController::booked($request, $item, $reader, $placing, $tasks, $user);

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Say which contact of the customer asked, for a request that has none yet.', scope: 'servicedesk:write', permission: 'servicedesk.agent', response: self::DONE, request: ['type' => 'object', 'required' => ['contact_id'], 'properties' => ['contact_id' => self::TEXT]], tag: 'servicedesk')]
    public function contact(Request $request, string $item, RequestReader $reader, Requests $requests): JsonResponse
    {
        DeskController::known($request, $item, $reader, $requests, $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'One request with the messages between customer and company and its history.', scope: 'servicedesk:read', permission: 'servicedesk.view_queues', response: self::DETAILS, tag: 'servicedesk')]
    public function show(Request $request, string $item, RequestReader $reader): JsonResponse
    {
        $user = $this->currentUser($request);

        return response()->json($reader->details($reader->find($item, $user), $user));
    }

    #[ApiOperation(summary: 'Ask AI for a draft of the reply, in the language of the customer. Nothing is saved or sent: write what is right with POST messages. "say" is what the reply has to say. "sent" is what went to the provider, before names, addresses and numbers were hidden. Say with POST /ai/requests/{asked} whether the draft was used. Needs servicedesk:read too, ai.use of the person, and AI switched on for this use.', scope: 'ai:write', permission: RequestReader::REPLY, response: ['request' => 'string', 'text' => 'string', 'sent' => 'string', 'provider' => 'string'], request: ['say' => 'string'], tag: 'servicedesk')]
    public function draft(Request $request, string $item, RequestReader $reader, ReplyDraft $draft): JsonResponse
    {
        return response()->json(DeskController::drafted($request, $item, $reader, $draft, $this->currentUser($request)));
    }

    #[ApiOperation(summary: 'Ask AI how to sort the request: kind, queue and priority from the lists of the company. Nothing is set before somebody takes the proposal. Needs ai:write too, ai.use of the person, and AI switched on for this use.', scope: 'servicedesk:write', permission: RequestReader::AGENT, response: self::SORTING, tag: 'servicedesk')]
    public function sort(Request $request, string $item, RequestReader $reader, Sorter $sorter): JsonResponse
    {
        return response()->json(DeskController::sorted('ask', $request, $item, $reader, $sorter, $this->currentUser($request)));
    }

    #[ApiOperation(summary: 'Set kind, queue and priority after a proposal of AI, as proposed or otherwise, in the name of the user. The values are among "choices"; what is left out stays as it is. Who has the request keeps it. The priority needs work.edit.', scope: 'servicedesk:write', permission: RequestReader::AGENT, response: self::SORTING, request: ['type' => 'object', 'properties' => ['kind' => self::NONE, 'queue' => self::NONE, 'priority' => self::NONE]], tag: 'servicedesk')]
    public function decideSort(Request $request, string $item, RequestReader $reader, Sorter $sorter): JsonResponse
    {
        return response()->json(DeskController::sorted('decide', $request, $item, $reader, $sorter, $this->currentUser($request)));
    }

    #[ApiOperation(summary: 'Dismiss a proposal of AI that is still open. Nothing of the request changes.', scope: 'servicedesk:write', permission: RequestReader::AGENT, response: self::SORTING, tag: 'servicedesk')]
    public function dismissSort(Request $request, string $item, RequestReader $reader, Sorter $sorter): JsonResponse
    {
        return response()->json(DeskController::sorted('dismiss', $request, $item, $reader, $sorter, $this->currentUser($request)));
    }

    #[ApiOperation(summary: 'Take back what came of the last proposal, also what a rule set by itself. What somebody has set since stays.', scope: 'servicedesk:write', permission: RequestReader::AGENT, response: self::SORTING, tag: 'servicedesk')]
    public function undoSort(Request $request, string $item, RequestReader $reader, Sorter $sorter): JsonResponse
    {
        return response()->json(DeskController::sorted('undo', $request, $item, $reader, $sorter, $this->currentUser($request)));
    }

    #[ApiOperation(summary: 'Answer the customer: public, never for a note. A note inside is a comment on the task (POST tasks/{issue}/comments). It cannot be changed or taken back. "seen" is the id of the last message you read: when somebody wrote meanwhile the answer is refused. "wait" shows "Waiting for you" to the customer; on a solved request it does nothing. With files as multipart/form-data.', scope: 'servicedesk:write', permission: 'servicedesk.reply_public', response: ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => self::TEXT]], status: 201, request: ['type' => 'object', 'required' => ['body'], 'properties' => ['body' => self::TEXT, 'wait' => ['type' => 'boolean'], 'seen' => self::NONE, 'files' => ['type' => 'array', 'items' => ['type' => 'string', 'contentMediaType' => 'application/octet-stream']]]], tag: 'servicedesk')]
    public function reply(Request $request, string $item, RequestReader $reader, Requests $requests): JsonResponse
    {
        return response()->json(['id' => DeskController::answered($request, $item, $reader, $requests, $this->currentUser($request))->id], 201);
    }

    #[ApiOperation(summary: 'Remove the text and the files of a message that must not stand there. Both sides then read that it was removed. Works without a license.', scope: 'servicedesk:write', permission: 'servicedesk.portal.manage', response: self::DONE, tag: 'servicedesk')]
    public function removeText(Request $request, string $item, string $message, RequestReader $reader, Requests $requests): JsonResponse
    {
        DeskController::removed($item, $message, $reader, $requests, $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Make the task of a request that waits for a project. The project must be one of the customer in which you may make tasks. "remember" uses it for this customer from now on.', scope: 'servicedesk:write', permission: 'servicedesk.agent', response: ['type' => 'object', 'required' => ['issue_id'], 'properties' => ['issue_id' => self::TEXT]], request: ['type' => 'object', 'required' => ['project_id'], 'properties' => ['project_id' => self::TEXT, 'work_package_id' => self::NONE, 'remember' => ['type' => 'boolean']]], tag: 'servicedesk')]
    public function place(Request $request, string $item, RequestReader $reader, Placing $placing): JsonResponse
    {
        return response()->json(['issue_id' => DeskController::put($request, $item, $reader, $placing, $this->currentUser($request))->issue_id]);
    }

    #[ApiOperation(summary: 'A file of a message.', scope: 'servicedesk:read', permission: 'servicedesk.view_queues', response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], tag: 'servicedesk')]
    public function file(Request $request, string $item, string $file, RequestReader $reader, FileStore $files): StreamedResponse
    {
        return $files->download(DeskController::sent($item, $file, $reader, $this->currentUser($request)), false);
    }

    #[ApiOperation(summary: 'Copy a file of a message to the files of the task. Needs the right to change the task.', scope: 'servicedesk:write', permission: 'servicedesk.view_queues', response: self::DONE, tag: 'servicedesk')]
    public function attach(Request $request, string $item, string $file, RequestReader $reader, Tasks $tasks): JsonResponse
    {
        DeskController::added($item, $file, $reader, $tasks, $this->currentUser($request));

        return response()->json(['done' => true]);
    }
}
