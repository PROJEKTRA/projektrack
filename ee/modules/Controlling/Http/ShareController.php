<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Http;

use App\Api\ApiOperation;
use App\Dashboard\Dashboard;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Users\Departments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Controlling\Domain\Dashboards;
use Modules\Controlling\Domain\OwnDashboard;
use Modules\Controlling\Domain\SharedDashboards;

/** Dashboards for others (S-1922): sharing, looking at those of others, and what stays behind when an owner leaves. */
class ShareController extends Controller
{
    private const array TEXTS = ['type' => 'array', 'items' => ['type' => 'string']];

    private const array WITH = ['type' => 'object', 'required' => ['everybody', 'departments', 'people'], 'properties' => ['everybody' => ['type' => 'boolean', 'description' => 'Everybody with an account of the company, without the portal.'], 'departments' => self::TEXTS, 'people' => self::TEXTS]];

    private const array SHARES = ['type' => 'object', 'required' => ['with', 'without'], 'properties' => ['with' => self::WITH, 'without' => ['type' => 'object', 'required' => ['people', 'counted', 'cards'], 'properties' => [
        'people' => ['type' => 'integer', 'description' => 'Who gets it.'], 'counted' => ['type' => 'integer'], 'cards' => ['type' => 'array', 'description' => 'Cards some of those counted will not see; never who.', 'items' => ['type' => 'object', 'required' => ['name', 'without'], 'properties' => ['name' => ['type' => 'string'], 'without' => ['type' => 'integer']]]],
    ]]]];

    private const array OFFER = ['type' => 'object', 'required' => ['id', 'name', 'owner', 'beside', 'first'], 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string'], 'owner' => ['type' => 'string'], 'beside' => ['type' => 'boolean'], 'first' => ['type' => 'boolean', 'description' => 'Opens in place of the start page.']]];

    private const array LEFT = ['type' => 'object', 'required' => ['id', 'name', 'owner'], 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string'], 'owner' => ['type' => 'string']]];

    private const array ID = ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string']]];

    public function __construct(private readonly SharedDashboards $shared, private readonly Dashboards $own) {}

    public function index(Request $request, Dashboard $start): Response
    {
        $user = $this->currentUser($request);

        return Inertia::render('Controlling::Offered', ['offers' => $this->offers($user), 'left' => $user->can('core.settings.manage') ? $this->named($this->shared->left()) : [], 'boards' => $start->boardsFor($user)]);
    }

    public function edit(Request $request, string $dashboard): Response
    {
        $user = $this->currentUser($request);
        $own = $this->own->find($dashboard, $user);

        return Inertia::render('Controlling::Share', [
            'dashboard' => ['id' => $own->id, 'name' => $own->name], ...$this->shares($own, $user),
            'departments' => array_map(fn (array $d): array => ['id' => $d['id'], 'name' => $d['name']], app(Departments::class)->all()),
            'people' => array_values(SharedDashboards::people()->whereKeyNot($user->id)->orderBy('name')->orderBy('id')->get(['id', 'name'])->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name])->all()),
        ]);
    }

    public function update(Request $request, string $dashboard): RedirectResponse
    {
        $this->keep($request, $dashboard);

        return back();
    }

    public function beside(Request $request, string $dashboard): RedirectResponse
    {
        $this->put($request, $dashboard);

        return back();
    }

    public function copy(Request $request, string $dashboard): RedirectResponse
    {
        return to_route('controlling.dashboards.edit', $this->shared->copy($dashboard, $this->currentUser($request))->id);
    }

    public function takeOver(Request $request, string $dashboard): RedirectResponse
    {
        return to_route('controlling.dashboards.show', $this->shared->takeOver($dashboard, $this->currentUser($request))->id);
    }

    public function removeLeft(Request $request, string $dashboard): RedirectResponse
    {
        $this->shared->removeLeft($dashboard, $this->currentUser($request));

        return back();
    }

    #[ApiOperation(summary: 'Dashboards others share with the token user, of which the user may see at least one card.', scope: 'controlling:read', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::OFFER]]], tag: 'controlling')]
    public function apiIndex(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->offers($this->currentUser($request))]);
    }

    #[ApiOperation(summary: 'Who an own dashboard is shared with, and how many of them will not see which card.', scope: 'controlling:read', permission: 'controlling.share', response: self::SHARES, tag: 'controlling', notFound: true)]
    public function show(Request $request, string $dashboard): JsonResponse
    {
        $user = $this->currentUser($request);

        return response()->json($this->shares($this->own->find($dashboard, $user), $user));
    }

    #[ApiOperation(summary: 'Share an own dashboard: only its cards and filters, never a number. What is sent takes the place of what was; nothing in it ends sharing at once. Sharing needs controlling.share and a license; ending it needs neither.', scope: 'controlling:write', request: self::WITH, status: 204, tag: 'controlling', notFound: true, invalid: true)]
    public function apiUpdate(Request $request, string $dashboard): JsonResponse
    {
        $this->keep($request, $dashboard);

        return response()->json(null, 204);
    }

    #[ApiOperation(summary: 'Put a shared dashboard beside the start page of the token user, make it the first page, or take it away from there.', scope: 'controlling:write', request: ['type' => 'object', 'required' => ['beside', 'first'], 'properties' => ['beside' => ['type' => 'boolean'], 'first' => ['type' => 'boolean']]], status: 204, tag: 'controlling', notFound: true, invalid: true)]
    public function apiBeside(Request $request, string $dashboard): JsonResponse
    {
        $this->put($request, $dashboard);

        return response()->json(null, 204);
    }

    #[ApiOperation(summary: 'Copy a shared dashboard into an own one, with the cards the token user may see. The copy stays when the other changes.', scope: 'controlling:write', response: self::ID, status: 201, tag: 'controlling', notFound: true, invalid: true)]
    public function apiCopy(Request $request, string $dashboard): JsonResponse
    {
        return response()->json(['id' => $this->shared->copy($dashboard, $this->currentUser($request))->id], 201);
    }

    #[ApiOperation(summary: 'Shared dashboards whose owner has left the company.', scope: 'core:admin', permission: 'core.settings.manage', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::LEFT]]], tag: 'controlling')]
    public function apiLeft(): JsonResponse
    {
        return response()->json(['data' => $this->named($this->shared->left())]);
    }

    #[ApiOperation(summary: 'Take over a shared dashboard whose owner has left; it stays shared.', scope: 'core:admin', permission: 'core.settings.manage', response: self::ID, tag: 'controlling', notFound: true)]
    public function apiTakeOver(Request $request, string $dashboard): JsonResponse
    {
        return response()->json(['id' => $this->shared->takeOver($dashboard, $this->currentUser($request))->id]);
    }

    #[ApiOperation(summary: 'Remove a shared dashboard whose owner has left.', scope: 'core:admin', permission: 'core.settings.manage', status: 204, tag: 'controlling', notFound: true)]
    public function apiRemoveLeft(Request $request, string $dashboard): JsonResponse
    {
        $this->shared->removeLeft($dashboard, $this->currentUser($request));

        return response()->json(null, 204);
    }

    private function keep(Request $request, string $dashboard): void
    {
        /** @var array{everybody: bool, departments: list<string>, people: list<string>} $with */
        $with = $request->validate([
            'everybody' => ['required', 'boolean'], 'departments' => ['present', 'list', 'max:500'], 'departments.*' => ['string', 'max:26'], 'people' => ['present', 'list', 'max:500'], 'people.*' => ['string', 'max:26'],
        ]);
        $this->shared->share($dashboard, $this->currentUser($request), ['everybody' => $request->boolean('everybody'), 'departments' => array_map(strtolower(...), $with['departments']), 'people' => array_map(strtolower(...), $with['people'])]);
    }

    private function put(Request $request, string $dashboard): void
    {
        $request->validate(['beside' => ['required', 'boolean'], 'first' => ['required', 'boolean']]);
        $this->shared->beside($dashboard, $this->currentUser($request), $request->boolean('beside'), $request->boolean('first'));
    }

    /** @return array{with: array{everybody: bool, departments: list<string>, people: list<string>}, without: array{people: int, counted: int, cards: list<array{name: string, without: int}>}} */
    private function shares(OwnDashboard $dashboard, User $owner): array
    {
        return ['with' => $this->shared->with($dashboard), 'without' => $this->shared->without($dashboard, $owner)];
    }

    /** @return list<array{id: string, name: string, owner: string, beside: bool, first: bool}> */
    private function offers(User $user): array
    {
        $uses = $this->own->uses($user);

        return array_map(fn (array $one): array => [...$one, 'beside' => isset($uses[$one['id']]), 'first' => $uses[$one['id']] ?? false], $this->named($this->shared->for($user)));
    }

    /**
     * @param  list<OwnDashboard>  $dashboards
     * @return list<array{id: string, name: string, owner: string}>
     */
    private function named(array $dashboards): array
    {
        $owners = User::query()->whereIn('id', array_map(fn (OwnDashboard $d): string => $d->owner_id, $dashboards))->pluck('name', 'id');

        return array_map(fn (OwnDashboard $d): array => ['id' => $d->id, 'name' => $d->name, 'owner' => is_string($name = $owners[$d->owner_id] ?? null) ? $name : ''], $dashboards);
    }
}
