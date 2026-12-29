<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Http;

use App\Api\ApiOperation;
use App\Authorization\Permissions;
use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use Modules\AutomationPro\Domain\Accounts;

/** Service accounts that rules of the company run as (S-2006). */
class AccountController extends Controller
{
    private const array ACCOUNT = ['id' => 'string', 'name' => 'string', 'roles' => [['id' => 'string', 'name' => 'string']], 'may_change' => 'boolean'];

    public function index(Request $request, Accounts $accounts): Response
    {
        $user = $this->currentUser($request);

        return Inertia::render('AutomationPro::Accounts', ['accounts' => self::rows($accounts, $user), 'roles' => self::roles($accounts, $user), 'most' => Accounts::MAX]);
    }

    public function store(Request $request, Accounts $accounts): RedirectResponse
    {
        $accounts->create(...self::input($request), actor: $this->currentUser($request));

        return to_route('automation_pro.accounts.index');
    }

    public function update(Request $request, string $account, Accounts $accounts): RedirectResponse
    {
        $accounts->change(strtolower($account), ...self::input($request), actor: $this->currentUser($request));

        return to_route('automation_pro.accounts.index');
    }

    public function destroy(Request $request, string $account, Accounts $accounts): RedirectResponse
    {
        $accounts->remove(strtolower($account), $this->currentUser($request));

        return to_route('automation_pro.accounts.index');
    }

    #[ApiOperation(summary: 'Service accounts that rules of the company can run as, and the roles the user may give them', scope: 'automation_pro:read', permission: 'automation_pro.service_actor.manage', response: ['data' => [self::ACCOUNT], 'roles' => [['id' => 'string', 'name' => 'string']]], tag: 'Automation')]
    public function list(Request $request, Accounts $accounts): JsonResponse
    {
        $user = $this->currentUser($request);

        return response()->json(['data' => self::rows($accounts, $user), 'roles' => self::roles($accounts, $user)]);
    }

    #[ApiOperation(summary: 'Make a service account, at most five. It cannot sign in. The user needs every right of the roles, and the administrator role cannot be given', scope: 'automation_pro:write', permission: 'automation_pro.service_actor.manage', response: ['id' => 'string'], request: ['name' => 'string', 'roles' => ['string']], status: 201, tag: 'Automation')]
    public function add(Request $request, Accounts $accounts): JsonResponse
    {
        return response()->json(['id' => $accounts->create(...self::input($request), actor: $this->currentUser($request))->id], 201);
    }

    #[ApiOperation(summary: 'Change the name and roles of a service account. The user needs every right it has', scope: 'automation_pro:write', permission: 'automation_pro.service_actor.manage', response: ['id' => 'string'], request: ['name' => 'string', 'roles' => ['string']], tag: 'Automation')]
    public function change(Request $request, string $account, Accounts $accounts): JsonResponse
    {
        $accounts->change(strtolower($account), ...self::input($request), actor: $this->currentUser($request));

        return response()->json(['id' => strtolower($account)]);
    }

    #[ApiOperation(summary: 'Remove a service account. Rules that run as it stand still until they are given to a person', scope: 'automation_pro:write', permission: 'automation_pro.service_actor.manage', response: ['deleted' => 'boolean'], tag: 'Automation')]
    public function remove(Request $request, string $account, Accounts $accounts): JsonResponse
    {
        $accounts->remove(strtolower($account), $this->currentUser($request));

        return response()->json(['deleted' => true]);
    }

    /** @return array{name: string, roles: list<string>} */
    private static function input(Request $request): array
    {
        /** @var array{name: string, roles: list<string>} $data */
        $data = $request->validate(['name' => ['required', 'string', 'max:120', 'not_regex:/[\r\n]/'], 'roles' => ['required', 'list', 'max:10'], 'roles.*' => ['ulid', 'distinct']]);

        return ['name' => trim($data['name']), 'roles' => array_map(strtolower(...), $data['roles'])];
    }

    /** @return list<array{id: string, name: string, roles: list<array{id: string, name: string}>, may_change: bool}> */
    private static function rows(Accounts $accounts, User $user): array
    {
        return array_values($accounts->all()->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name, 'roles' => self::named(Role::query()->whereIn('id', app(Permissions::class)->roleIdsOf($u))->orderBy('id')->get()->toBase()), 'may_change' => $accounts->may($user, $u)])->all());
    }

    /** @return list<array{id: string, name: string}> */
    private static function roles(Accounts $accounts, User $user): array
    {
        return self::named($accounts->roles($user));
    }

    /**
     * @param  Collection<int, Role>  $roles
     * @return list<array{id: string, name: string}>
     */
    private static function named(Collection $roles): array
    {
        return array_values($roles->map(fn (Role $r): array => ['id' => $r->id, 'name' => $r->label()])->all());
    }
}
