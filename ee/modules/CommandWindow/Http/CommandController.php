<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\CommandWindow\Http;

use App\Ai\Gateway;
use App\Api\ApiOperation;
use App\Assistant\Field;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\CommandWindow\Domain\DocumentText;
use Modules\CommandWindow\Domain\Interpreter;
use Modules\CommandWindow\Domain\Purposes;

class CommandController extends Controller
{
    private const array TEXT = ['type' => ['string', 'null']];

    private const array OFFERED = ['type' => 'object', 'required' => ['provider', 'pictures', 'words', 'purposes'], 'properties' => ['provider' => self::TEXT, 'pictures' => ['type' => ['string', 'null'], 'description' => 'The provider photos and scans go to; null while they are not allowed.'], 'words' => ['type' => 'boolean', 'description' => 'What the person adds in words goes along.'], 'purposes' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['value', 'text'], 'properties' => ['value' => ['type' => 'string'], 'text' => ['type' => 'string']]]]]];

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

    public function purposes(Request $request, Purposes $purposes, Gateway $gateway): JsonResponse
    {
        return $this->offered($request, $purposes, $gateway);
    }

    public function open(Request $request, Purposes $purposes, Gateway $gateway): JsonResponse
    {
        return $this->opened($request, $purposes, $gateway);
    }

    public function picture(Request $request, Purposes $purposes): JsonResponse
    {
        return $this->pictured($request, $purposes);
    }

    public function document(Request $request, Interpreter $interpreter, Purposes $purposes): JsonResponse
    {
        return $this->read($request, $interpreter, $purposes);
    }

    public function run(Request $request, Interpreter $interpreter): JsonResponse
    {
        return $this->done($request, $interpreter);
    }

    #[ApiOperation(
        summary: 'Turn a typed command into filled forms, one step for each thing it asks for. Nothing is changed. Only the typed text goes to the AI provider of the company. "page" may hold the ids of what the person is looking at. A step whose "action" is null says in "message" why it can not be done. A field whose choice hangs on another one has "by" and its options in "options_by"; "chosen_by" has the one that is certain and "note_by" what to know. The value "@0" stands for what the first step makes: put the id there that carrying it out gives. To carry a step out call /command-window/run. Then say what became of it with POST /ai/requests/{request}. A token needs the scopes of an action for it to be proposed.',
        scope: 'command_window:write', permission: 'ai.use',
        response: ['type' => 'object', 'required' => ['request', 'outcome', 'message', 'link', 'more', 'steps'], 'properties' => [
            'request' => ['type' => 'string'], 'outcome' => ['type' => 'string', 'enum' => ['proposal', 'cannot', 'not_allowed', 'no_match']], 'message' => self::TEXT,
            'link' => ['type' => ['object', 'null'], 'properties' => ['url' => ['type' => 'string'], 'text' => ['type' => 'string']]], 'more' => ['type' => 'boolean', 'description' => 'The command asked for more than 20 things.'],
            'steps' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['action', 'title', 'name', 'makes', 'fields', 'message', 'note'], 'properties' => [
                'action' => self::TEXT, 'title' => self::TEXT, 'name' => self::TEXT, 'makes' => self::TEXT, 'message' => self::TEXT, 'note' => self::TEXT,
                'fields' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['name', 'kind', 'label', 'value', 'required', 'options', 'by', 'options_by', 'chosen_by', 'note_by', 'source', 'note'], 'properties' => [
                    'name' => ['type' => 'string'], 'kind' => ['type' => 'string', 'enum' => ['text', 'long', 'day', 'time', 'amount', 'duration', 'country', 'choice', 'yes', 'lines']], 'label' => ['type' => 'string'], 'value' => ['description' => 'Text, true or false, or for "lines" a list of description, quantity, unit and price; null where nothing was said.'],
                    'required' => ['type' => 'boolean'], 'options' => self::CHOICES, 'by' => self::TEXT, 'options_by' => ['type' => 'object', 'additionalProperties' => self::CHOICES], 'chosen_by' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']], 'note_by' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']], 'source' => self::TEXT, 'note' => self::TEXT,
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
        summary: 'What a document can be given for, and to which AI provider its text would go; "provider" is null while the company does not allow documents.',
        scope: 'command_window:write', permission: 'ai.use',
        response: self::OFFERED,
        tag: 'ai',
    )]
    public function apiPurposes(Request $request, Purposes $purposes, Gateway $gateway): JsonResponse
    {
        return $this->offered($request, $purposes, $gateway);
    }

    #[ApiOperation(
        summary: 'Read the text of a document (PDF, DOCX, XLSX, CSV, text, contact card or e-invoice, or a photo, up to 10 MB). It is taken on this server, goes to nobody and is not kept. "exact": the program knows this kind of file, and "url" is where it is taken in; no model is needed. "picture": it has no text yet, see /command-window/documents/picture. "table": "url" is where a list of customers is imported.',
        scope: 'command_window:write', permission: 'ai.use',
        response: ['type' => 'object', 'required' => ['kind', 'text', 'cut', 'url'], 'properties' => ['kind' => ['type' => 'string', 'enum' => ['exact', 'table', 'text', 'picture']], 'text' => ['type' => 'string'], 'cut' => ['type' => 'boolean', 'description' => 'The document is longer; only the beginning is here.'], 'url' => self::TEXT]],
        request: ['type' => 'object', 'required' => ['file'], 'properties' => ['file' => ['type' => 'string', 'format' => 'binary']]],
        requestType: 'multipart/form-data',
        tag: 'ai',
    )]
    public function apiOpen(Request $request, Purposes $purposes, Gateway $gateway): JsonResponse
    {
        return $this->opened($request, $purposes, $gateway);
    }

    #[ApiOperation(
        summary: 'Write down the text of a photo or scan (JPEG, PNG or WebP). The picture itself goes to the AI provider set for pictures, without the place and time it was taken. Its text can then be given to /command-window/documents/proposal.',
        scope: 'command_window:write', permission: 'ai.use',
        response: ['type' => 'object', 'required' => ['request', 'text', 'cut'], 'properties' => ['request' => ['type' => 'string'], 'text' => ['type' => 'string'], 'cut' => ['type' => 'boolean']]],
        request: ['type' => 'object', 'required' => ['file'], 'properties' => ['file' => ['type' => 'string', 'format' => 'binary']]],
        requestType: 'multipart/form-data',
        tag: 'ai',
    )]
    public function apiPicture(Request $request, Purposes $purposes): JsonResponse
    {
        return $this->pictured($request, $purposes);
    }

    #[ApiOperation(
        summary: 'Turn the text of a document into filled forms for one purpose. The text goes to the AI provider of the company. The answer is that of /command-window/proposal; each field has in "source" the line it is from, and what does not stand in the document stays empty. Nothing is changed.',
        scope: 'command_window:write', permission: 'ai.use',
        response: ['type' => 'object', 'required' => ['request', 'outcome', 'message', 'link', 'more', 'steps'], 'properties' => ['request' => ['type' => 'string'], 'outcome' => ['type' => 'string'], 'message' => self::TEXT, 'link' => ['type' => ['object', 'null']], 'more' => ['type' => 'boolean'], 'steps' => ['type' => 'array', 'items' => ['type' => 'object']]]],
        request: ['type' => 'object', 'required' => ['text', 'purpose'], 'properties' => ['text' => ['type' => 'string', 'maxLength' => DocumentText::LONGEST], 'purpose' => ['type' => 'string', 'enum' => ['customer', 'project', 'tasks', 'expense', 'quote', 'company']], 'command' => ['type' => ['string', 'null'], 'maxLength' => 2000, 'description' => 'What the person adds in words.']]],
        tag: 'ai',
    )]
    public function apiDocument(Request $request, Interpreter $interpreter, Purposes $purposes): JsonResponse
    {
        return $this->read($request, $interpreter, $purposes);
    }

    #[ApiOperation(
        summary: 'Carry out one step a person has confirmed: its "action", and as "values" its fields by their names. The same rights and checks hold as on the page of that action; 422 names the field that is refused. A draft stays a draft: nothing is issued, sent, approved or deleted. The token also needs the scopes of the action, such as work:read and work:write.',
        scope: 'command_window:write', permission: 'ai.use',
        response: ['type' => 'object', 'required' => ['id', 'text', 'url'], 'properties' => ['id' => ['type' => 'string'], 'text' => ['type' => 'string'], 'url' => self::TEXT]],
        request: ['type' => 'object', 'required' => ['action', 'values'], 'properties' => ['action' => ['type' => 'string'], 'values' => ['type' => 'object'], 'document' => ['type' => 'string', 'format' => 'binary', 'description' => 'Only as multipart/form-data, with "values" as JSON text: kept as the receipt of an expense.']]],
        status: 201,
        notFound: true,
        tag: 'ai',
    )]
    public function apiRun(Request $request, Interpreter $interpreter): JsonResponse
    {
        return $this->done($request, $interpreter);
    }

    private function offered(Request $request, Purposes $purposes, Gateway $gateway): JsonResponse
    {
        $user = $this->currentUser($request);
        $there = $purposes->available($user);

        return response()->json(['provider' => $there ? $gateway->provider(Purposes::USE_CASE) : null, 'pictures' => $there && $gateway->available($user, Purposes::PICTURE) ? $gateway->provider(Purposes::PICTURE) : null, 'words' => $there && $gateway->sends(Purposes::USE_CASE, 'commands'), 'purposes' => $there ? Field::words('command_window:purpose.', $purposes->offered($user)) : []]);
    }

    private function pictured(Request $request, Purposes $purposes): JsonResponse
    {
        return response()->json($purposes->picture(self::file($request), $this->currentUser($request)));
    }

    private static function file(Request $request): UploadedFile
    {
        $request->validate(['file' => ['required', 'file']]);
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);

        return $file;
    }

    private function opened(Request $request, Purposes $purposes, Gateway $gateway): JsonResponse
    {
        $user = $this->currentUser($request);
        abort_unless($purposes->available($user), 404);

        return response()->json($purposes->open(self::file($request), $user));
    }

    private function read(Request $request, Interpreter $interpreter, Purposes $purposes): JsonResponse
    {
        $user = $this->currentUser($request);
        $request->validate(['text' => ['required', 'string', 'max:'.DocumentText::LONGEST], 'purpose' => ['required', 'string', Rule::in($purposes->offered($user))], 'command' => ['nullable', 'string', 'max:2000'], ...self::page()]);

        return response()->json($interpreter->read($request->string('text')->toString(), $request->string('purpose')->toString(), $request->filled('command') ? $request->string('command')->toString() : null, $user, self::shown($request)));
    }

    /** @return array<string, mixed> */
    private static function page(): array
    {
        $id = ['nullable', 'string', 'ulid'];

        return ['page' => ['sometimes', 'array:project,issue,company'], 'page.project' => $id, 'page.issue' => $id, 'page.company' => $id];
    }

    /** @return array<string, string> */
    private static function shown(Request $request): array
    {
        $page = [];
        foreach ($request->array('page') as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $page[$name] = strtolower($value);
            }
        }

        return $page;
    }

    private function answer(Request $request, Interpreter $interpreter): JsonResponse
    {
        $request->validate(['command' => ['required', 'string', 'max:2000'], ...self::page()]);

        return response()->json($interpreter->propose($request->string('command')->toString(), $this->currentUser($request), self::shown($request)));
    }

    private function done(Request $request, Interpreter $interpreter): JsonResponse
    {
        // Together with a file the values are sent as one text.
        if (is_string($request->input('values'))) {
            $request->merge(['values' => json_decode($request->input('values'), true, 10)]);
        }
        $request->validate(['action' => ['required', 'string', 'max:40'], 'values' => ['required', 'array', 'max:60'], 'document' => ['sometimes', 'file']]);
        $document = $request->file('document');
        $values = [];
        foreach ($request->array('values') as $name => $value) {
            $values[(string) $name] = $value;
        }

        return response()->json($interpreter->run($request->string('action')->toString(), $this->currentUser($request), $values, $document instanceof UploadedFile ? $document : null), 201);
    }
}
