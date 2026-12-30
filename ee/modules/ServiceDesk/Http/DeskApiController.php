<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Http;

use App\Api\ApiOperation;
use App\Files\FileStore;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\ServiceDesk\Domain\Placing;
use Modules\ServiceDesk\Domain\RequestReader;
use Modules\ServiceDesk\Domain\Requests;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\Work\Contracts\Tasks;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DeskApiController extends Controller
{
    private const array TEXT = ['type' => 'string'];

    private const array NONE = ['type' => ['string', 'null']];

    private const array AT = ['type' => 'string', 'format' => 'date-time'];

    private const array ROW = ['id' => self::TEXT, 'number' => ['type' => 'string', 'description' => 'What the customer calls it, for example R-1042.'], 'subject' => self::TEXT, 'company' => self::TEXT, 'requester' => self::TEXT, 'public_status' => ['type' => 'string', 'enum' => ServiceRequest::STATUSES], 'arrived_at' => self::AT, 'channel' => ['type' => 'string', 'description' => 'portal or mail'], 'type' => self::NONE, 'task' => ['type' => ['object', 'null'], 'description' => 'null while the request waits for a project.', 'properties' => ['id' => self::TEXT, 'key' => self::TEXT, 'status' => self::TEXT, 'assignee' => self::NONE]]];

    private const array DETAILS = ['type' => 'object', 'required' => ['id', 'number', 'subject', 'public_status', 'messages', 'history'], 'properties' => [
        ...self::ROW, 'company_id' => self::TEXT, 'only_requester' => ['type' => 'boolean'], 'solved_at' => ['type' => ['string', 'null'], 'format' => 'date-time'], 'mails_stopped' => ['type' => 'boolean', 'description' => 'The contact stopped the mails about this request.'], 'staff_names' => ['type' => 'string', 'enum' => ['team', 'first', 'full']], 'delivery' => ['type' => ['object', 'null'], 'description' => 'Only when the last mail to the customer did not arrive: queued (it is tried again), failed, or bounced (the address gets nothing until somebody confirms it).', 'properties' => ['state' => ['type' => 'string', 'enum' => ['queued', 'failed', 'bounced']], 'email' => self::TEXT]],
        'answers' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['label' => self::TEXT, 'value' => self::TEXT]]],
        'messages' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'side' => ['type' => 'string', 'enum' => ['customer', 'staff']], 'author' => self::TEXT, 'body' => self::NONE, 'by_mail' => ['type' => 'boolean', 'description' => 'It came by mail: nobody signed in, so the sender is what the mail says.'], 'quoted' => ['type' => ['string', 'null'], 'description' => 'Earlier mails below the text, and what is longer than a message.'], 'held_back' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['name' => self::TEXT, 'why' => self::TEXT]], 'description' => 'Files of the mail that did not come through.'], 'removed_at' => self::NONE, 'removed_by' => self::NONE, 'at' => self::AT, 'files' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'name' => self::TEXT, 'bytes' => ['type' => 'integer'], 'scanned' => ['type' => 'boolean']]]]]]],
        'history' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'kind' => self::TEXT, 'at' => self::AT, 'by' => self::NONE, 'data' => ['type' => ['object', 'array']]]]],
        'may' => ['type' => 'object', 'additionalProperties' => ['type' => 'boolean']],
    ]];

    private const array DONE = ['type' => 'object', 'required' => ['done'], 'properties' => ['done' => ['type' => 'boolean']]];

    #[ApiOperation(summary: 'Requests of customers in the projects you see, 50 per page ("page"). "show": open (the usual), solved, or unplaced for those without a project, which needs servicedesk.agent.', scope: 'servicedesk:read', permission: 'servicedesk.view_queues', response: ['type' => 'object', 'required' => ['data', 'page', 'pages', 'total'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => self::ROW]], 'page' => ['type' => 'integer'], 'pages' => ['type' => 'integer'], 'total' => ['type' => 'integer']]], tag: 'servicedesk')]
    public function index(Request $request, RequestReader $reader): JsonResponse
    {
        $user = $this->currentUser($request);
        $show = $request->query('show');
        abort_if($show === 'unplaced' && ! $user->can(RequestReader::AGENT), 403);
        $query = $show === 'unplaced' ? $reader->unplaced() : $reader->placed($user)->where('public_status', $show === 'solved' ? '=' : '!=', 'solved');
        $page = $query->orderByDesc('arrived_at')->orderByDesc('id')->paginate(DeskController::PER_PAGE);

        return response()->json(['data' => $reader->rows($page->getCollection()), 'page' => $page->currentPage(), 'pages' => $page->lastPage(), 'total' => $page->total()]);
    }

    #[ApiOperation(summary: 'One request with the messages between customer and company and its history.', scope: 'servicedesk:read', permission: 'servicedesk.view_queues', response: self::DETAILS, tag: 'servicedesk')]
    public function show(Request $request, string $item, RequestReader $reader): JsonResponse
    {
        $user = $this->currentUser($request);

        return response()->json($reader->details($reader->find($item, $user), $user));
    }

    #[ApiOperation(summary: 'Answer the customer. It cannot be changed or taken back. "seen" is the id of the last message you read: when somebody wrote meanwhile the answer is refused. "wait" shows "Waiting for you" to the customer. With files as multipart/form-data.', scope: 'servicedesk:write', permission: 'servicedesk.reply_public', response: ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => self::TEXT]], status: 201, request: ['type' => 'object', 'required' => ['body'], 'properties' => ['body' => self::TEXT, 'wait' => ['type' => 'boolean'], 'seen' => self::NONE, 'files' => ['type' => 'array', 'items' => ['type' => 'string', 'contentMediaType' => 'application/octet-stream']]]], tag: 'servicedesk')]
    public function reply(Request $request, string $item, RequestReader $reader, Requests $requests): JsonResponse
    {
        return response()->json(['id' => DeskController::answered($request, $item, $reader, $requests, $this->currentUser($request))->id], 201);
    }

    #[ApiOperation(summary: 'Remove the text and the files of a message that must not stand there. Both sides then read that it was removed.', scope: 'servicedesk:write', permission: 'servicedesk.portal.manage', response: self::DONE, tag: 'servicedesk')]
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
