<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Http;

use App\Api\ApiOperation;
use App\Dashboard\Dashboard;
use App\Http\Controllers\Controller;
use App\Licensing\EditionGate;
use App\Models\User;
use App\Modules\Edition;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Controlling\Domain\Cards;
use Modules\Controlling\Domain\Dashboards;
use Modules\Controlling\Domain\MovingPeriod;
use Modules\Controlling\Domain\OwnDashboard;
use Modules\Controlling\Domain\SharedDashboards;

/**
 * Dashboards people put together (S-2048). They need no right of their own: each card asks for the rights of its
 * figure, for whoever looks.
 */
class DashboardController extends Controller
{
    private const array CARD = ['type' => 'object', 'required' => ['figure', 'form', 'size', 'period'], 'properties' => [
        'id' => ['type' => ['string', 'null'], 'description' => 'Of a card that is there already.'], 'figure' => ['type' => 'string', 'description' => 'A key of GET figures, or team_utilization.'],
        'form' => ['type' => 'string', 'enum' => Cards::FORMS], 'size' => ['type' => 'string', 'enum' => Cards::SIZES],
        'by' => ['type' => ['string', 'null'], 'description' => 'The rows of a table: project, customer, person, month or department.'], 'of' => ['type' => ['string', 'null'], 'description' => 'Only this one: "project:<id>", "customer:<id>" or "department:<id>".'],
        'period' => ['type' => 'string', 'enum' => MovingPeriod::NAMES],
    ]];

    private const array SHOWN = ['type' => 'object', 'required' => ['id', 'figure', 'name', 'formula', 'unit', 'form', 'size', 'by', 'of', 'from', 'to', 'rows', 'more', 'too_large'], 'properties' => [
        'id' => ['type' => 'string'], 'figure' => ['type' => 'string'], 'name' => ['type' => 'string'], 'formula' => ['type' => 'string'], 'unit' => ['type' => 'string', 'enum' => ['minutes', 'amount', 'percent', 'number'], 'description' => 'Amounts are minor units.'],
        'form' => ['type' => 'string', 'enum' => Cards::FORMS], 'size' => ['type' => 'string', 'enum' => Cards::SIZES], 'by' => ['type' => ['string', 'null']], 'of' => ['type' => ['string', 'null'], 'description' => 'The name of the one it is narrowed to.'],
        'from' => ['type' => ['string', 'null'], 'format' => 'date', 'description' => 'Null for how things stand today.'], 'to' => ['type' => ['string', 'null'], 'format' => 'date'],
        'rows' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['state', 'value', 'missing', 'left_out'], 'properties' => [
            'name' => ['type' => 'string'], 'month' => ['type' => 'string', 'description' => 'YYYY-MM'], 'currency' => ['type' => 'string'], 'state' => ['type' => 'string', 'enum' => ['known', 'not_known', 'few'], 'description' => 'few: too few people stand behind it.'],
            'value' => ['type' => ['integer', 'null']], 'missing' => ['type' => 'integer'], 'left_out' => ['type' => 'integer', 'description' => 'Projects of the sum whose figure the user may not see.'],
        ]]],
        'more' => ['type' => 'integer', 'description' => 'Rows of a table that are not shown.'], 'too_large' => ['type' => 'boolean', 'description' => 'Too much to count at once.'],
    ]];

    private const array NAMED = ['type' => 'object', 'required' => ['id', 'name', 'first'], 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string'], 'first' => ['type' => 'boolean', 'description' => 'Opens in place of the start page.']]];

    private const array ONE = ['type' => 'object', 'required' => ['id', 'name', 'cards'], 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string'], 'cards' => ['type' => 'array', 'items' => self::SHOWN]]];

    private const array ID = ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string']]];

    private const array INPUT = ['type' => 'object', 'required' => ['name', 'cards'], 'properties' => ['name' => ['type' => 'string'], 'cards' => ['type' => 'array', 'items' => self::CARD], 'first' => ['type' => 'boolean', 'description' => 'Opens in place of the start page from now on.']]];

    public function __construct(private readonly Dashboards $dashboards, private readonly SharedDashboards $shared, private readonly Cards $cards) {}

    public function show(Request $request, string $dashboard, Dashboard $start): Response
    {
        $user = $this->currentUser($request);
        [$found, $own] = $this->look($dashboard, $user);
        $use = $this->dashboards->uses($user);
        $mayShare = $own && $user->can('controlling.share');

        return Inertia::render('Controlling::Dashboard', [
            'dashboard' => ['id' => $found->id, 'name' => $found->name],
            // Of somebody else: whose it is and where the person has it.
            'shared' => $own ? null : ['owner' => User::query()->find($found->owner_id)->name ?? '', 'beside' => isset($use[$found->id]), 'first' => $use[$found->id] ?? false],
            'cards' => $this->cards->show($found->cards, $user, $own), 'boards' => $start->boardsFor($user), 'mayChange' => $this->mayChange(), 'mayShare' => $mayShare,
            // Without the page to share there is still a way to end it.
            'mayEnd' => $own && ! ($mayShare && $this->mayChange()) && $this->shared->with($found) !== ['everybody' => false, 'departments' => [], 'people' => []],
        ]);
    }

    public function create(Request $request): Response
    {
        return $this->arrange($this->currentUser($request), null);
    }

    public function edit(Request $request, string $dashboard): Response
    {
        $user = $this->currentUser($request);

        return $this->arrange($user, $this->dashboards->find($dashboard, $user));
    }

    private function arrange(User $user, ?OwnDashboard $own): Response
    {
        $beside = $this->dashboards->beside($user);

        return Inertia::render('Controlling::Arrange', [
            'dashboard' => $own === null ? null : ['id' => $own->id, 'name' => $own->name, 'cards' => array_column($this->cards->open($own->cards, $user), 'card'), 'first' => array_any($beside, fn (array $b): bool => $b['first'] && $b['dashboard']->id === $own->id)],
            'choices' => array_values($this->cards->choices($user)), 'targets' => $this->cards->targets($user), 'periods' => MovingPeriod::NAMES, 'limit' => Dashboards::CARDS,
            'mayChange' => $this->mayChange(), 'hasOwn' => $beside !== [],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        return to_route('controlling.dashboards.show', $this->keep($request, null)->id);
    }

    public function update(Request $request, string $dashboard): RedirectResponse
    {
        return to_route('controlling.dashboards.show', $this->keep($request, $dashboard)->id);
    }

    public function destroy(Request $request, string $dashboard): RedirectResponse
    {
        $this->dashboards->delete($dashboard, $this->currentUser($request));

        return to_route('dashboard');
    }

    public function reset(Request $request): RedirectResponse
    {
        $this->dashboards->reset($this->currentUser($request));

        return to_route('dashboard');
    }

    #[ApiOperation(summary: 'The dashboards of the token user beside the start page.', scope: 'controlling:read', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::NAMED]]], tag: 'controlling')]
    public function apiIndex(Request $request): JsonResponse
    {
        return response()->json(['data' => array_map(fn (array $b): array => ['id' => $b['dashboard']->id, 'name' => $b['dashboard']->name, 'first' => $b['first']], $this->dashboards->beside($this->currentUser($request)))]);
    }

    #[ApiOperation(summary: 'An own dashboard, or one that is shared with the token user, with the values of its cards as the token user may see them now. A figure that needs a right or a scope the token lacks is not there: figures of projects and customers need projects:read, the utilization of teams timesheets:read. By person it has the user and those whose figures the company shows to the user (each look is written down).', scope: 'controlling:read', response: self::ONE, tag: 'controlling', notFound: true)]
    public function apiShow(Request $request, string $dashboard): JsonResponse
    {
        $user = $this->currentUser($request);
        [$found, $own] = $this->look($dashboard, $user);

        return response()->json(['id' => $found->id, 'name' => $found->name, 'cards' => $this->cards->show($found->cards, $user, $own)]);
    }

    #[ApiOperation(summary: 'Put a dashboard together from up to 12 cards, in their order.', scope: 'controlling:write', request: self::INPUT, response: self::ID, status: 201, tag: 'controlling', invalid: true)]
    public function apiStore(Request $request): JsonResponse
    {
        return response()->json(['id' => $this->keep($request, null)->id], 201);
    }

    #[ApiOperation(summary: 'Change an own dashboard: the cards sent take the place of those the token user can see. Keep the id of a card that stays.', scope: 'controlling:write', request: self::INPUT, response: self::ID, tag: 'controlling', notFound: true, invalid: true)]
    public function apiUpdate(Request $request, string $dashboard): JsonResponse
    {
        return response()->json(['id' => $this->keep($request, $dashboard)->id]);
    }

    #[ApiOperation(summary: 'Remove an own dashboard.', scope: 'controlling:write', status: 204, tag: 'controlling', notFound: true)]
    public function apiDestroy(Request $request, string $dashboard): JsonResponse
    {
        $this->dashboards->delete($dashboard, $this->currentUser($request));

        return response()->json(null, 204);
    }

    #[ApiOperation(summary: 'As at the beginning: removes every own dashboard, so the start page opens again.', scope: 'controlling:write', status: 204, tag: 'controlling')]
    public function apiReset(Request $request): JsonResponse
    {
        $this->dashboards->reset($this->currentUser($request));

        return response()->json(null, 204);
    }

    private function keep(Request $request, ?string $id): OwnDashboard
    {
        /** @var array{name: string, cards: list<array{id?: string|null, figure: string, form: string, size: string, by?: string|null, of?: string|null, period: string}>, first?: bool|null} $data */
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'], 'first' => ['nullable', 'boolean'],
            'cards' => ['present', 'list', 'max:'.Dashboards::CARDS], 'cards.*' => ['array'],
            'cards.*.id' => ['nullable', 'string', 'max:26'], 'cards.*.figure' => ['required', 'string', 'max:60'],
            'cards.*.form' => ['required', Rule::in(Cards::FORMS)], 'cards.*.size' => ['required', Rule::in(Cards::SIZES)],
            'cards.*.by' => ['nullable', Rule::in(['project', 'customer', 'person', 'month', 'department'])],
            'cards.*.of' => ['nullable', 'string', 'regex:/^(project|customer|department):[0-9a-z]{26}\z/'], 'cards.*.period' => ['required', Rule::in(MovingPeriod::NAMES)],
        ], ['cards.max' => __('controlling:cards.too_many_cards', ['limit' => Dashboards::CARDS])]);

        return $this->dashboards->save($this->currentUser($request), $id, trim($data['name']), $data['cards'], $request->has('first') ? $request->boolean('first') : null);
    }

    /** @return array{0: OwnDashboard, 1: bool} an own one, or one that is shared with the person */
    private function look(string $id, User $user): array
    {
        $own = $this->dashboards->own($user)->find(strtolower($id));

        return $own === null ? [$this->shared->find($id, $user), false] : [$own, true];
    }

    private function mayChange(): bool
    {
        return app(EditionGate::class)->allows(Edition::Business);
    }
}
