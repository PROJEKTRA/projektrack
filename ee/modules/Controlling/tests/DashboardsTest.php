<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Authorization\RoleManager;
use App\Figures\Figure;
use App\Figures\FigureList;
use App\Figures\FigureSource;
use App\Models\AuditEntry;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Privacy\PersonalRecords;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Modules\Controlling\Domain\OwnDashboard;
use Modules\Controlling\Domain\PersonalDashboards;
use Tests\Support\BusinessLicense;
use Tests\Support\WebsiteExample;

/*
 * S-2048: the own dashboard, put together from the list of figures. Each card is asked with the rights of who looks.
 */

beforeEach(function () {
    $this->site = (new WebsiteExample($this->tenant))->worked();
    $this->file = BusinessLicense::install();
    app(TenantModules::class)->enable('controlling');
});

afterEach(fn () => @unlink($this->file));

/**
 * @param  array<string, mixed>  $values
 * @return array<string, mixed>
 */
function boCard(string $figure, array $values = []): array
{
    return ['figure' => $figure, 'form' => 'number', 'size' => 'small', 'period' => 'last_12_months', ...$values];
}

/** @param list<array<string, mixed>> $cards */
function boSave(array $cards, ?string $id = null, ?User $user = null, bool $first = true): TestResponse
{
    WebsiteExample::fresh();
    $address = '/controlling/dashboards'.($id === null ? '' : "/{$id}");

    return test()->actingAs($user ?? test()->site->lejla)->json($id === null ? 'POST' : 'PUT', $address, ['name' => 'Monday', 'cards' => $cards, 'first' => $first]);
}

/** @return list<array<string, mixed>> the cards as the person sees them */
function boCards(string $id, ?User $user = null): array
{
    WebsiteExample::fresh();
    $response = test()->actingAs($user ?? test()->site->lejla)->get("/controlling/dashboards/{$id}")->assertOk();

    return $response->inertiaProps('cards');
}

it('shows two cards in their order on every device, in place of the start page', function () {
    boSave([boCard('margin', ['form' => 'table', 'by' => 'customer', 'size' => 'large']), boCard('approved_minutes')])->assertRedirect();
    $dashboard = OwnDashboard::query()->sole();

    WebsiteExample::fresh();
    $this->get('/dashboard')->assertRedirect("/controlling/dashboards/{$dashboard->id}");
    $cards = boCards($dashboard->id);
    expect(array_column($cards, 'figure'))->toBe(['margin', 'approved_minutes'])
        ->and($cards[0]['rows'])->toEqual([['name' => 'Demo d.o.o.', 'currency' => 'BAM', 'state' => 'known', 'value' => 554_000, 'missing' => 0, 'left_out' => 0]])
        ->and($cards[1]['rows'][0]['value'])->toBe(6_240);
    // The start page is one click away.
    WebsiteExample::fresh();
    $this->get('/dashboard?start=1')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('Dashboard')->where('boards.boards.0.name', 'Monday'));
});

it('leaves the start page as it is for who has none', function () {
    WebsiteExample::fresh();
    $this->actingAs($this->site->emir)->get('/dashboard')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('Dashboard')->where('boards.first', null)->where('boards.boards', []));
    app(TenantModules::class)->disable('controlling');
    WebsiteExample::fresh();
    $this->get('/dashboard')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('boards', null));
});

it('refuses a thirteenth card and one that does not fit', function () {
    boSave(array_fill(0, 13, boCard('approved_minutes')))->assertUnprocessable()->assertJsonPath('errors.cards.0', 'At most 12 cards. Take one out first.');
    // A share of all projects together does not exist.
    boSave([boCard('margin_percent')])->assertUnprocessable()->assertJsonValidationErrors('cards.0');
    boSave([boCard('margin_percent', ['of' => "project:{$this->site->project->id}"])])->assertRedirect();
    expect(boCards(OwnDashboard::query()->sole()->id)[0])->toMatchArray(['of' => 'Website', 'unit' => 'percent'])
        ->and(boCards(OwnDashboard::query()->sole()->id)[0]['rows'][0]['value'])->toBe(55);
});

it('takes a card away with the right, without a word, and brings it back with it, also after a change in between', function () {
    boSave([boCard('margin'), boCard('approved_minutes'), boCard('booked_minutes')]);
    $id = OwnDashboard::query()->sole()->id;
    $role = $this->site->lejla->roles()->firstOrFail();
    app(RoleManager::class)->revokePermissions($role, ['rates.view_cost']);

    $cards = boCards($id);
    expect(array_column($cards, 'figure'))->toBe(['approved_minutes', 'booked_minutes']);
    expect(json_encode($this->get("/controlling/dashboards/{$id}/arrange")->inertiaProps()['dashboard']))->toContain('booked_minutes')->not->toContain('margin');
    boSave([['id' => $cards[1]['id'], ...boCard('booked_minutes')], ['id' => $cards[0]['id'], ...boCard('approved_minutes')]], $id)->assertRedirect();

    app(RoleManager::class)->grant($role, ['rates.view_cost']);
    expect(array_column(boCards($id), 'figure'))->toBe(['margin', 'booked_minutes', 'approved_minutes']);
});

it('narrows a card to one customer or project, and only to one the person may open', function () {
    $other = $this->site->project('P-00002', 'Shop', [], $this->site->customer('Muster GmbH'));
    boSave([boCard('approved_minutes', ['of' => "project:{$other->id}"]), boCard('approved_minutes', ['of' => "customer:{$this->site->company->id}", 'form' => 'chart'])])->assertRedirect();
    [$shop, $demo] = boCards(OwnDashboard::query()->sole()->id);
    expect($shop['rows'][0]['value'] ?? 0)->toBe(0)->and($demo['of'])->toBe('Demo d.o.o.')->and(collect($demo['rows'])->firstWhere('month', '2027-03')['value'])->toBe(6_240);

    // Somebody who is in no project of this kind.
    $tarik = WebsiteExample::person('employee', 'Tarik');
    boSave([boCard('approved_minutes', ['of' => "project:{$other->id}"])], null, $tarik)->assertUnprocessable();
});

it('leaves the other cards when the module of one is switched off or its figure fails', function () {
    app(FigureList::class)->add('expenses', BoBroken::class, new Figure('bo_broken', 'amount', ['project', 'customer'], ['projects.view']));
    boSave([boCard('bo_broken'), boCard('approved_minutes')])->assertRedirect();
    $id = OwnDashboard::query()->sole()->id;
    expect(array_column(boCards($id), 'figure'))->toBe(['approved_minutes']);
    app(TenantModules::class)->disable('expenses');
    expect(array_column(boCards($id), 'figure'))->toBe(['approved_minutes']);
});

it('is as at the beginning after going back', function () {
    boSave([boCard('approved_minutes')]);
    WebsiteExample::fresh();
    $this->post('/controlling/dashboards/reset')->assertRedirect('/dashboard');
    WebsiteExample::fresh();
    $this->get('/dashboard')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('boards.boards', []));
});

it('can be read and not changed without a license, and is nobody else\'s and of no other company', function () {
    boSave([boCard('approved_minutes')]);
    $id = OwnDashboard::query()->sole()->id;
    foreach (['get', 'delete'] as $how) {
        WebsiteExample::fresh();
        $this->actingAs($this->site->selma)->{$how}("/controlling/dashboards/{$id}")->assertNotFound();
    }
    boSave([boCard('approved_minutes')], $id, $this->site->selma)->assertNotFound();
    $foreign = app(TenantContext::class)->run(Tenant::factory()->create(), function (): string {
        $user = User::factory()->create();

        return OwnDashboard::query()->create(['owner_id' => $user->id, 'name' => 'Theirs', 'cards' => []])->id;
    });
    WebsiteExample::fresh();
    $this->actingAs($this->site->lejla)->get("/controlling/dashboards/{$foreign}")->assertNotFound();

    BusinessLicense::gone();
    expect(boCards($id))->toHaveCount(1);
    boSave([], $id)->assertForbidden();
});

it('shows people only as the company allows it and writes each look down, over the API with the scopes of the token', function () {
    boSave([boCard('booked_minutes', ['form' => 'table', 'by' => 'person']), boCard('margin')]);
    $id = OwnDashboard::query()->sole()->id;
    expect(boCards($id)[0]['rows'])->toBe([]);
    app(Settings::class)->save('timesheets', ['people_figures' => 'people'], $this->site->lejla, only: true);
    app(RoleManager::class)->grant($this->site->lejla->roles()->firstOrFail(), ['timesheets.view_utilization']);
    expect(boCards($id)[0]['rows'][0])->toMatchArray(['name' => 'Emir', 'value' => 6_240])
        ->and(AuditEntry::query()->where('action', 'timesheets.utilization.looked')->where('subject_id', $this->site->emir->id)->count())->toBe(1);

    // A token without the scopes for time of people and for values has neither card.
    WebsiteExample::api($this->site->lejla, ['controlling:read']);
    $this->getJson("/api/v1/controlling/dashboards/{$id}")->assertOk()->assertJsonPath('cards', []);
    WebsiteExample::api($this->site->lejla, ['controlling:read', 'projects:read', 'rates:read', 'timesheets:read']);
    $this->getJson("/api/v1/controlling/dashboards/{$id}")->assertOk()->assertJsonCount(2, 'cards');
    $this->postJson('/api/v1/controlling/dashboards', ['name' => 'By token', 'cards' => []])->assertForbidden();
});

it('hides the utilization of a team of too few people, and has no card of it in the step "own"', function () {
    app(RoleManager::class)->grant($this->site->lejla->roles()->firstOrFail(), ['timesheets.view_utilization']);
    app(Settings::class)->save('timesheets', ['people_figures' => 'teams'], $this->site->lejla, only: true);
    boSave([boCard('team_utilization')])->assertRedirect();
    $id = OwnDashboard::query()->sole()->id;
    expect(boCards($id)[0]['rows'][0])->toMatchArray(['state' => 'few', 'value' => null]);
    app(Settings::class)->save('timesheets', ['people_figures' => 'own'], $this->site->lejla, only: true);
    expect(boCards($id))->toBe([]);
});

it('gives a token no figure of teams or of projects without the scope of where it is from', function () {
    app(RoleManager::class)->grant($this->site->lejla->roles()->firstOrFail(), ['timesheets.view_utilization']);
    app(Settings::class)->save('timesheets', ['people_figures' => 'teams'], $this->site->lejla, only: true);
    boSave([boCard('team_utilization'), boCard('approved_minutes', ['form' => 'table', 'by' => 'project'])])->assertRedirect();
    $id = OwnDashboard::query()->sole()->id;
    $figures = function (string ...$scopes) use ($id): array {
        WebsiteExample::api($this->site->lejla, ['controlling:read', ...$scopes]);

        return array_column($this->getJson("/api/v1/controlling/dashboards/{$id}")->assertOk()->json('cards'), 'figure');
    };

    expect($figures())->toBe([]);
    $this->getJson('/api/v1/controlling/reports')->assertOk()->assertJsonPath('data', []);
    $this->getJson('/api/v1/controlling/reports/utilization_by_month')->assertNotFound();
    $this->getJson('/api/v1/controlling/reports/hours_by_project')->assertNotFound();
    expect($figures('timesheets:read'))->toBe(['team_utilization']);
    $this->getJson('/api/v1/controlling/reports/utilization_by_month')->assertOk();
    expect($figures('projects:read'))->toBe(['approved_minutes']);
    $this->getJson('/api/v1/controlling/reports/hours_by_project')->assertOk();
});

it('goes with the name of its owner and is in the export of the person', function () {
    boSave([boCard('approved_minutes')]);
    $records = collect(app()->tagged(PersonalRecords::TAG))->first(fn ($r): bool => $r instanceof PersonalDashboards);
    expect($records->export($this->site->lejla))->toBe(['dashboards' => [['name' => 'Monday', 'cards' => ['approved_minutes']]], 'report_mails' => []]);
    $records->forget($this->site->lejla, 'Former employee 1');
    expect(OwnDashboard::query()->count())->toBe(0);
});

it('counts the hours of the teams once, however many cards show them', function () {
    app(RoleManager::class)->grant($this->site->lejla->roles()->firstOrFail(), ['timesheets.view_utilization']);
    app(Settings::class)->save('timesheets', ['people_figures' => 'teams'], $this->site->lejla, only: true);
    $counts = [];
    $asked = 0;
    DB::listen(function (QueryExecuted $q) use (&$asked): void {
        $asked += preg_match('/sum\(duration_minutes\)/', $q->sql);
    });
    foreach ([1, 12] as $n) {
        boSave(array_fill(0, $n, boCard('team_utilization')), $counts === [] ? null : OwnDashboard::query()->sole()->id)->assertRedirect();
        $asked = 0;
        expect(boCards(OwnDashboard::query()->sole()->id))->toHaveCount($n);
        $counts[] = $asked;
    }
    expect($counts[0])->toBeGreaterThan(0)->and($counts[1])->toBe($counts[0]);
});

it('ranks each currency by itself, so none hides the other', function () {
    app(FigureList::class)->add('projects', BoTwoCurrencies::class, new Figure('margin', 'amount', ['project', 'customer'], ['projects.view']));
    boSave([boCard('margin', ['form' => 'table', 'by' => 'customer'])])->assertRedirect();
    $card = boCards(OwnDashboard::query()->sole()->id)[0];
    expect(array_count_values(array_column($card['rows'], 'currency')))->toBe(['BAM' => 10, 'EUR' => 1])
        ->and($card['rows'][10])->toMatchArray(['name' => 'In euros', 'value' => 60_000])->and($card['more'])->toBe(1);
});

/** A source that refuses, as one of a module that is broken. */
class BoBroken implements FigureSource
{
    public function rows(array $keys, bool $people, array $periods, User $user): array
    {
        abort(403);
    }
}

/** Eleven customers with 1,000.00 BAM and one with 600.00 EUR. */
class BoTwoCurrencies implements FigureSource
{
    public function rows(array $keys, bool $people, array $periods, User $user): array
    {
        $row = fn (string $name, string $currency, int $value): array => ['figure' => 'margin', 'of' => ['customer' => ['id' => $name, 'name' => $name]], 'currency' => $currency, 'value' => $value, 'missing' => 0];

        return array_map(fn (): array => [...array_map(fn (int $i): array => $row("Customer {$i}", 'BAM', 100_000), range(1, 11)), $row('In euros', 'EUR', 60_000)], $periods);
    }
}
