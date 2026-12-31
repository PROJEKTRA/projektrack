<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiOperation;
use App\Authorization\Permissions;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\TableFile;
use App\Users\Department;
use App\Users\People;
use App\Users\PeopleList;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

/**
 * The people of the company, as Admin > Users (S-1793, BL-071). A password, a second factor and deleting
 * somebody stay on the page: who holds a token must not be able to take over an account.
 */
class UserController extends Controller
{
    private const array WORDS = ['type' => 'array', 'maxItems' => 30, 'items' => ['type' => 'string', 'maxLength' => 60]];

    private const array USER = [
        'type' => 'object',
        'required' => ['id', 'name', 'email', 'type', 'active', 'invitation_open', 'two_factor', 'roles', 'skills', 'languages', 'department_id', 'first_day', 'last_day'],
        'properties' => [
            'id' => ['type' => 'string'],
            'name' => ['type' => 'string'],
            'email' => ['type' => 'string', 'format' => 'email'],
            'type' => ['type' => 'string', 'description' => 'What the license counts the person as.'],
            'active' => ['type' => 'boolean'],
            'invitation_open' => ['type' => 'boolean', 'description' => 'Invited and never signed in.'],
            'two_factor' => ['type' => 'boolean', 'description' => 'A second factor is set up.'],
            'roles' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Role ids, as /api/v1/roles gives them.'],
            'skills' => self::WORDS,
            'languages' => self::WORDS,
            'department_id' => ['type' => ['string', 'null'], 'description' => 'As /api/v1/departments gives them.'],
            'first_day' => ['type' => ['string', 'null'], 'format' => 'date', 'description' => 'First day in the company; no hours to work before it. Null when it is not known.'],
            'last_day' => ['type' => ['string', 'null'], 'format' => 'date', 'description' => 'Last day in the company; no hours to work after it. It ends no account.'],
        ],
    ];

    private const array ROLES = ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 10];

    public function __construct(private readonly People $people, private readonly Permissions $permissions) {}

    #[ApiOperation(summary: 'The people of the company in the order of their names, 100 on a page ("page"), those who left included. "q" finds them by a part of the name, the address, a skill or a language, "department_id" those of a department.', scope: 'core:people', permission: 'core.users.manage', response: ['type' => 'object', 'required' => ['data', 'page', 'pages', 'total'], 'properties' => ['data' => ['type' => 'array', 'items' => self::USER], 'page' => ['type' => 'integer'], 'pages' => ['type' => 'integer'], 'total' => ['type' => 'integer']]])]
    public function index(Request $request): JsonResponse
    {
        $page = $this->people->page($request->string('q')->trim()->limit(100, '')->toString(), $request->filled('department_id') ? Department::query()->findOrFail($request->string('department_id')->lower()->toString())->id : null);
        $people = array_values($page->items());

        return response()->json(['data' => $this->shown(...$people), 'page' => $page->currentPage(), 'pages' => $page->lastPage(), 'total' => $page->total()]);
    }

    #[ApiOperation(summary: 'One person.', scope: 'core:people', permission: 'core.users.manage', response: self::USER)]
    public function show(string $user): JsonResponse
    {
        return $this->one($this->people->known()->findOrFail($user));
    }

    #[ApiOperation(summary: 'Invite a person by mail with roles, and with "projects" where that module is on. The link is valid for 7 days. Refused (403) when a role holds a right the token user does not have, and (422) when the plan has no free place; then nobody is created. "sent" says whether the mail went out.', scope: 'core:people', permission: 'core.users.manage', status: 201, response: ['type' => 'object', 'required' => ['id', 'sent'], 'properties' => ['id' => ['type' => 'string'], 'sent' => ['type' => 'boolean']]], request: ['type' => 'object', 'required' => ['name', 'email', 'roles'], 'properties' => ['name' => ['type' => 'string', 'maxLength' => 200], 'email' => ['type' => 'string', 'format' => 'email', 'maxLength' => 254], 'roles' => self::ROLES, 'projects' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'object', 'required' => ['id', 'role'], 'properties' => ['id' => ['type' => 'string'], 'role' => ['type' => 'string', 'description' => 'A role in projects, as /api/v1/roles gives them.']]]]]])]
    public function store(Request $request): JsonResponse
    {
        [$person, $sent] = $this->people->invite($this->currentUser($request), $request->all());

        return response()->json(['id' => $person->id, 'sent' => $sent], 201);
    }

    #[ApiOperation(summary: 'Invite many people from one file (multipart/form-data field "file": CSV in UTF-8 or the first sheet of an XLSX file, at most 2 MB and 200 rows, the first row with the headings name, email and role; several roles are separated by a comma and named by key or name). With "preview" nothing is saved and nothing is sent. People who are there already are left out, wrong rows are named. When the plan has too few free places nobody is invited (422); "missing" says how many are missing. The mails follow in the background.', scope: 'core:people', permission: 'core.users.manage', response: ['type' => 'object', 'required' => ['rows', 'new', 'known', 'failed', 'missing', 'items'], 'properties' => ['rows' => ['type' => 'integer'], 'new' => ['type' => 'integer'], 'known' => ['type' => 'integer'], 'failed' => ['type' => 'integer'], 'missing' => ['type' => 'integer'], 'items' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['row', 'status', 'name', 'email', 'roles', 'messages'], 'properties' => ['row' => ['type' => 'integer'], 'status' => ['type' => 'string', 'enum' => ['new', 'known', 'error']], 'name' => ['type' => 'string'], 'email' => ['type' => 'string'], 'roles' => ['type' => 'string'], 'messages' => ['type' => 'array', 'items' => ['type' => 'string']]]]]]], request: ['type' => 'object', 'required' => ['file'], 'properties' => ['file' => ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], 'preview' => ['type' => 'boolean']]], requestType: 'multipart/form-data')]
    public function list(Request $request, PeopleList $list): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:'.TableFile::MAX_KILOBYTES], 'preview' => ['sometimes', 'boolean']]);
        $file = $request->file('file');
        $arguments = [$file instanceof UploadedFile ? (string) $file->get() : '', $this->currentUser($request)];

        return response()->json($request->boolean('preview') ? $list->check(...$arguments) : $list->invite(...$arguments));
    }

    #[ApiOperation(summary: 'Send an invitation again that was not used yet, at most once a minute.', scope: 'core:people', permission: 'core.users.manage', response: ['type' => 'object', 'required' => ['sent'], 'properties' => ['sent' => ['type' => 'boolean']]])]
    public function invite(Request $request, string $user): JsonResponse
    {
        return response()->json(['sent' => $this->people->inviteAgain($this->currentUser($request), $user) === Password::RESET_LINK_SENT]);
    }

    #[ApiOperation(summary: 'Change name, roles, skills, languages or the first and last day in the company; what is left out stays. Skills, languages and the two days can also be changed for the own account. The address only while the invitation is unused: afterwards it is the way to a new password, so only a person changes it (422). "roles" replaces all roles. Not the own account, nobody with more rights than the token user (403), and never the last administrator (422).', scope: 'core:people', permission: 'core.users.manage', response: self::USER, request: ['type' => 'object', 'properties' => ['name' => ['type' => 'string', 'maxLength' => 200], 'email' => ['type' => 'string', 'format' => 'email', 'maxLength' => 254], 'roles' => self::ROLES, 'skills' => self::WORDS, 'languages' => self::WORDS, 'first_day' => ['type' => ['string', 'null'], 'format' => 'date'], 'last_day' => ['type' => ['string', 'null'], 'format' => 'date']]])]
    public function update(Request $request, string $user): JsonResponse
    {
        $input = $request->except(['skills', 'languages', 'first_day', 'last_day']);
        $words = $request->only(['skills', 'languages']);
        $days = $request->only(['first_day', 'last_day']);
        $describe = function () use ($request, $user, $words, $days): User {
            $person = $this->people->describe($this->currentUser($request), $user, $words);

            return $days === [] ? $person : $this->people->employ($this->currentUser($request), $user, $days);
        };
        if ($input === [] && [...$words, ...$days] !== []) {
            return $this->one(DB::transaction($describe)->refresh());
        }
        // Whoever holds the address can set a password: a token must not become a way into an account.
        if (isset($input['email']) && $this->people->unusedInvitations([strtolower($user)]) === []) {
            throw ValidationException::withMessages(['email' => __('core:users.email_page')]);
        }
        $input['roles'] ??= $this->permissions->roleIdsOf($this->people->known()->findOrFail($user));

        $person = DB::transaction(function () use ($request, $user, $input, $describe): User {
            $describe();

            return $this->people->change($this->currentUser($request), $user, $input);
        });

        return $this->one($person->refresh());
    }

    #[ApiOperation(summary: 'Deactivate somebody who left: sessions, tokens and shared links end at once, the data stays. Never the last administrator (422).', scope: 'core:people', permission: 'core.users.manage', response: self::USER)]
    public function deactivate(Request $request, string $user): JsonResponse
    {
        $this->people->deactivate($this->currentUser($request), $user);

        return $this->show($user);
    }

    #[ApiOperation(summary: 'Let somebody who left sign in again. Refused (422) when the plan has no free place.', scope: 'core:people', permission: 'core.users.manage', response: self::USER)]
    public function reactivate(Request $request, string $user): JsonResponse
    {
        $this->people->reactivate($this->currentUser($request), $user);

        return $this->show($user);
    }

    #[ApiOperation(summary: 'Delete somebody who has done nothing yet, for example an invitation to a wrong address. Whoever booked time or stands in a document stays (422): deactivate them instead. Never the last administrator (422).', scope: 'core:people', permission: 'core.users.manage', status: 204)]
    public function destroy(Request $request, string $user): Response
    {
        $this->people->delete($this->currentUser($request), $user);

        return response()->noContent();
    }

    private function one(User $person): JsonResponse
    {
        $this->permissions->flush();

        return response()->json($this->shown($person)[0]);
    }

    /** @return list<array<string, mixed>> never a password, a link of an invitation or anything of a second factor */
    private function shown(User ...$people): array
    {
        $unused = array_flip($this->people->unusedInvitations(array_values(array_map(fn (User $u): string => $u->id, $people))));

        return array_values(array_map(fn (User $u): array => [
            'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'type' => $u->user_type->value, 'active' => $u->deactivated_at === null,
            'invitation_open' => isset($unused[$u->id]), 'two_factor' => $u->two_factor_confirmed_at !== null, 'roles' => $this->permissions->roleIdsOf($u),
            'skills' => $u->skills, 'languages' => $u->languages, 'department_id' => $u->department_id,
            'first_day' => $u->first_day?->toDateString(), 'last_day' => $u->last_day?->toDateString(),
        ], $people));
    }
}
