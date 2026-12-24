<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\CommandWindow\Http;

use App\Ai\Gateway;
use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\CommandWindow\Domain\Interpreter;

class CommandController extends Controller
{
    public function index(Request $request, Gateway $gateway): Response
    {
        abort_unless($gateway->available($this->currentUser($request), Interpreter::USE_CASE), 404);

        return Inertia::render('CommandWindow::CommandWindow');
    }

    public function web(Request $request, Interpreter $interpreter): JsonResponse
    {
        return $this->answer($request, $interpreter);
    }

    private const array TEXT = ['type' => ['string', 'null']];

    private const array CHOICE = ['type' => 'object', 'required' => ['value', 'text'], 'properties' => ['value' => ['type' => 'string'], 'text' => ['type' => 'string']]];

    #[ApiOperation(
        summary: 'Turn one typed command into a proposal. Nothing is changed. Only the typed text goes to the AI provider of the company. To carry a proposal out, call the action itself with the chosen option: create_task is POST /tasks/projects/{value} with title and issue_type_id (the type); assign_task is PATCH /tasks/{value} with assignee_id; invoice_time is POST /invoices/from-time with project_id, period_from and period_to; invoice_quote is POST /quotes/{value}/invoice. Then say what became of it with POST /ai/requests/{request}.',
        scope: 'command_window:write', permission: 'ai.use',
        response: ['type' => 'object', 'required' => ['request', 'outcome', 'message', 'action', 'title', 'from', 'to', 'options'], 'properties' => [
            'request' => ['type' => 'string'], 'outcome' => ['type' => 'string', 'enum' => ['proposal', 'cannot', 'not_allowed', 'no_match']], 'message' => self::TEXT,
            'action' => ['type' => ['string', 'null'], 'enum' => ['create_task', 'assign_task', 'invoice_time', 'invoice_quote', null]], 'title' => self::TEXT, 'from' => self::TEXT, 'to' => self::TEXT,
            'options' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['value', 'text', 'type', 'people'], 'properties' => ['value' => ['type' => 'string'], 'text' => ['type' => 'string'], 'type' => self::TEXT, 'people' => ['type' => 'array', 'items' => self::CHOICE]]]],
        ]],
        // A token also needs to read what the matches name: work:read, invoices:read and projects:read, or quotes:read.
        request: ['type' => 'object', 'required' => ['command'], 'properties' => ['command' => ['type' => 'string', 'maxLength' => 500]]],
        tag: 'ai',
    )]
    public function api(Request $request, Interpreter $interpreter): JsonResponse
    {
        return $this->answer($request, $interpreter);
    }

    private function answer(Request $request, Interpreter $interpreter): JsonResponse
    {
        $request->validate(['command' => ['required', 'string', 'max:500']]);

        return response()->json($interpreter->propose($request->string('command')->toString(), $this->currentUser($request)));
    }
}
