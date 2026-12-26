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
    private const array TEXT = ['type' => ['string', 'null']];

    private const array CHOICES = ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['value', 'text'], 'properties' => ['value' => ['type' => 'string'], 'text' => ['type' => 'string']]]];

    /** The address stays; the page opens the same dialog as every other page (S-1861). */
    public function index(Request $request, Gateway $gateway): Response
    {
        abort_unless($gateway->available($this->currentUser($request), Interpreter::USE_CASE), 404);

        return Inertia::render('CommandWindow::CommandWindow');
    }

    public function web(Request $request, Interpreter $interpreter): JsonResponse
    {
        return $this->answer($request, $interpreter);
    }

    public function run(Request $request, Interpreter $interpreter): JsonResponse
    {
        return $this->done($request, $interpreter);
    }

    #[ApiOperation(
        summary: 'Turn a typed command into filled forms, one step for each thing it asks for. Nothing is changed. Only the typed text goes to the AI provider of the company. "page" may hold the ids of what the person is looking at. A step whose "action" is null says in "message" why it can not be done. A field whose choice hangs on another one has "by" and its options in "options_by". The value "@0" stands for what the first step makes: put the id there that carrying it out gives. To carry a step out call /command-window/run. Then say what became of it with POST /ai/requests/{request}. A token needs the scopes of an action for it to be proposed.',
        scope: 'command_window:write', permission: 'ai.use',
        response: ['type' => 'object', 'required' => ['request', 'outcome', 'message', 'link', 'more', 'steps'], 'properties' => [
            'request' => ['type' => 'string'], 'outcome' => ['type' => 'string', 'enum' => ['proposal', 'cannot', 'not_allowed', 'no_match']], 'message' => self::TEXT,
            'link' => ['type' => ['object', 'null'], 'properties' => ['url' => ['type' => 'string'], 'text' => ['type' => 'string']]], 'more' => ['type' => 'boolean', 'description' => 'The command asked for more than 20 things.'],
            'steps' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['action', 'title', 'name', 'makes', 'fields', 'message', 'note'], 'properties' => [
                'action' => self::TEXT, 'title' => self::TEXT, 'name' => self::TEXT, 'makes' => self::TEXT, 'message' => self::TEXT, 'note' => self::TEXT,
                'fields' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['name', 'kind', 'label', 'value', 'required', 'options', 'by', 'options_by', 'source'], 'properties' => [
                    'name' => ['type' => 'string'], 'kind' => ['type' => 'string', 'enum' => ['text', 'long', 'day', 'time', 'amount', 'duration', 'country', 'choice', 'yes', 'lines']], 'label' => ['type' => 'string'], 'value' => ['description' => 'Text, true or false, or for "lines" a list of description, quantity, unit and price; null where nothing was said.'],
                    'required' => ['type' => 'boolean'], 'options' => self::CHOICES, 'by' => self::TEXT, 'options_by' => ['type' => 'object', 'additionalProperties' => self::CHOICES], 'source' => self::TEXT,
                ]]],
            ]]],
        ]],
        request: ['type' => 'object', 'required' => ['command'], 'properties' => ['command' => ['type' => 'string', 'maxLength' => 2000], 'page' => ['type' => 'object', 'properties' => ['project' => ['type' => 'string'], 'issue' => ['type' => 'string'], 'company' => ['type' => 'string']]]]],
        tag: 'ai',
    )]
    public function api(Request $request, Interpreter $interpreter): JsonResponse
    {
        return $this->answer($request, $interpreter);
    }

    #[ApiOperation(
        summary: 'Carry out one step a person has confirmed: its "action", and as "values" its fields by their names. The same rights and checks hold as on the page of that action; 422 names the field that is refused. A draft stays a draft: nothing is issued, sent, approved or deleted. The token also needs the scopes of the action, such as work:read and work:write.',
        scope: 'command_window:write', permission: 'ai.use',
        response: ['type' => 'object', 'required' => ['id', 'text', 'url'], 'properties' => ['id' => ['type' => 'string'], 'text' => ['type' => 'string'], 'url' => self::TEXT]],
        request: ['type' => 'object', 'required' => ['action', 'values'], 'properties' => ['action' => ['type' => 'string'], 'values' => ['type' => 'object']]],
        status: 201,
        notFound: true,
        tag: 'ai',
    )]
    public function apiRun(Request $request, Interpreter $interpreter): JsonResponse
    {
        return $this->done($request, $interpreter);
    }

    private function answer(Request $request, Interpreter $interpreter): JsonResponse
    {
        $id = ['nullable', 'string', 'ulid'];
        $request->validate(['command' => ['required', 'string', 'max:2000'], 'page' => ['sometimes', 'array:project,issue,company'], 'page.project' => $id, 'page.issue' => $id, 'page.company' => $id]);
        $page = [];
        foreach ($request->array('page') as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $page[$name] = strtolower($value);
            }
        }

        return response()->json($interpreter->propose($request->string('command')->toString(), $this->currentUser($request), $page));
    }

    private function done(Request $request, Interpreter $interpreter): JsonResponse
    {
        $request->validate(['action' => ['required', 'string', 'max:40'], 'values' => ['required', 'array', 'max:60']]);
        $values = [];
        foreach ($request->array('values') as $name => $value) {
            $values[(string) $name] = $value;
        }

        return response()->json($interpreter->run($request->string('action')->toString(), $this->currentUser($request), $values), 201);
    }
}
