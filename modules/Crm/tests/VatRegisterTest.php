<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Support\PublicAddress;
use App\Tenancy\TenantContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\VatIdValidation;
use Modules\Invoices\Domain\Invoices;

/*
 * S-1799: the VAT number of a client at a public register. The register is never called here:
 * every answer is one of this file, and a call without one fails the test.
 */

beforeEach(function () {
    $this->travelTo('2026-11-05 09:00:00');
    $this->tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM', 'timezone' => 'Europe/Sarajevo']);
    app(TenantContext::class)->set($this->tenant);
    app(TenantModules::class)->enable('invoices');
    $this->controller = vatUser('controller');
    $this->withSession(['auth.password_confirmed_at' => time()]);
    $this->lookedUp = new ArrayObject;
    $this->app->instance(PublicAddress::class, new class($this->lookedUp) extends PublicAddress
    {
        public function __construct(private readonly ArrayObject $seen) {}

        protected function addresses(string $host): array
        {
            $this->seen->append($host);

            return ['93.184.215.14'];
        }
    });
    Http::preventStrayRequests();
    $this->actingAs($this->controller);
});

function vatUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user->fresh();
}

function vatOn(bool $on = true): void
{
    app(Settings::class)->save('crm', ['prospect_retention_months' => 12, 'payment_days' => 14, 'vat_check' => $on], test()->controller);
    app()->forgetScopedInstances();
}

/** A German company with its own number, so the German register is asked. */
function vatGermanSeller(): void
{
    app(TenantContext::class)->current()->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'legal_texts_confirmed' => true], test()->controller);
    app()->forgetScopedInstances();
}

/** @return array<string, mixed> */
function vatInput(string $country = 'AT', ?string $vatId = 'ATU12345678', string $status = 'eu_business'): array
{
    return [
        'company' => ['name' => 'Synthetic Client', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => $status, 'country_code' => $country, 'vat_id' => $vatId, 'tax_number' => null],
        'address' => ['line1' => 'Weg 2', 'line2' => null, 'city' => 'Ort', 'region' => null, 'postal_code' => '1000', 'country_code' => $country],
    ];
}

/** @return array<string, mixed> as the page sends it */
function vatForm(): array
{
    $input = vatInput();

    return [...$input['company'], 'tax' => $input['tax'], 'address' => $input['address'], 'contacts' => [], 'sites' => []];
}

function vatClient(mixed ...$with): Company
{
    return app(Companies::class)->create(vatInput(...$with), test()->controller);
}

/** @param array<string, mixed> $changes */
function viesAnswer(bool $valid, array $changes = []): array
{
    return ['countryCode' => 'AT', 'vatNumber' => 'U12345678', 'requestDate' => '2026-11-05T09:00:00.000Z', 'valid' => $valid, 'requestIdentifier' => 'WAPIAAAA', 'name' => 'Synthetic Client GmbH', 'address' => "Weg 2\n1000 Ort", ...$changes];
}

it('is off for a new company: no button, and not even a name is looked up', function () {
    $client = vatClient();
    $this->get("/crm/companies/{$client->id}")->assertInertia(fn (AssertableInertia $p) => $p->component('Crm::Company', false)->where('vatCheck', null));
    $this->post("/crm/companies/{$client->id}/vat-check")->assertNotFound();

    expect($this->lookedUp->count())->toBe(0)->and(VatIdValidation::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('keeps the answer with time, person and reference, and sends the numbers only', function (bool $valid, string $state) {
    vatOn();
    $client = vatClient();
    Http::fake(['ec.europa.eu/*' => Http::response(viesAnswer($valid))]);
    $this->post("/crm/companies/{$client->id}/vat-check")->assertRedirect("/crm/companies/{$client->id}");

    Http::assertSentCount(1);
    // A number from Bosnia and Herzegovina is unknown to the register, so nobody is named as asking.
    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number' && $r->data() === ['countryCode' => 'AT', 'vatNumber' => 'U12345678']);
    $proof = VatIdValidation::query()->sole();
    expect([$proof->vat_id, $proof->own_vat_id, $proof->register, $proof->qualified, $proof->valid, $proof->reference, $proof->checked_by])->toBe(['ATU12345678', null, 'vies', false, $valid, 'WAPIAAAA', $this->controller->id])
        ->and($proof->checked_at->toIso8601String())->toBe('2026-11-05T09:00:00+00:00')->and($proof->answer_hash)->toBe(hash('sha256', $proof->answer))
        ->and(json_decode($proof->answer, true))->toBe(viesAnswer($valid))
        ->and($proof->told)->toEqual(['name' => 'Synthetic Client GmbH', 'address' => "Weg 2\n1000 Ort"])
        ->and(fn () => $proof->update(['valid' => ! $valid]))->toThrow(LogicException::class);
    // The log of the company has no number in it.
    expect(AuditEntry::query()->where('action', 'crm.vat_id.checked')->sole()->contextData())->toEqual(['number' => $client->number, 'register' => 'vies', 'outcome' => $state, 'proof' => $proof->id, 'hash' => $proof->answer_hash]);
    $this->get("/crm/companies/{$client->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('vatCheck.state', $state)->where('vatCheck.enabled', true)->where('vatCheck.checks.0.checked_by', $this->controller->name));
})->with([[true, 'valid'], [false, 'invalid']]);

it('asks the German register for a German company, with name and address, and shows what matches', function () {
    vatGermanSeller();
    vatOn();
    $client = vatClient();
    Http::fake(['api.evatr.vies.bzst.de/*' => Http::response(['anfrageZeitpunkt' => '2026-11-05T09:00:00Z', 'id' => 'ref-1', 'status' => 'evatr-0000', 'ergFirmenname' => 'A', 'ergStrasse' => 'B', 'ergPlz' => 'C', 'ergOrt' => 'D'])]);
    $this->get("/crm/companies/{$client->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('vatCheck.register', 'bzst')->where('vatCheck.qualified', true));
    $this->post("/crm/companies/{$client->id}/vat-check")->assertRedirect();

    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://api.evatr.vies.bzst.de/app/v1/abfrage'
        && $r->data() === ['anfragendeUstid' => 'DE999999999', 'angefragteUstid' => 'ATU12345678', 'firmenname' => 'Synthetic Client', 'strasse' => 'Weg 2', 'plz' => '1000', 'ort' => 'Ort']);
    $proof = VatIdValidation::query()->sole();
    expect([$proof->register, $proof->qualified, $proof->valid, $proof->own_vat_id, $proof->reference])->toBe(['bzst', true, true, 'DE999999999', 'ref-1'])
        ->and($proof->told)->toEqual(['matches' => ['name' => 'match', 'street' => 'differs', 'postal_code' => 'not_asked', 'city' => 'not_told']]);
});

it('reads the German answers: not valid, not known, or the own number is wrong', function (int $http, string $status, string $outcome, int $kept) {
    vatGermanSeller();
    vatOn();
    Http::fake(['api.evatr.vies.bzst.de/*' => Http::response(['anfrageZeitpunkt' => 'x', 'status' => $status], $http)]);
    $this->post('/crm/companies/'.vatClient()->id.'/vat-check')->assertRedirect();

    expect(session('inertia.flash_data')['toast']['message'])->toBe(__("crm:vat_check.outcome.{$outcome}"))->and(VatIdValidation::query()->count())->toBe($kept);
})->with([
    'not assigned' => [404, 'evatr-2001', 'invalid', 1], 'only later' => [200, 'evatr-2002', 'invalid', 1], 'only before' => [200, 'evatr-2006', 'invalid', 1], 'special case' => [200, 'evatr-2008', 'special', 1],
    'busy' => [503, 'evatr-0011', 'unavailable', 0], 'too many' => [403, 'evatr-0008', 'unavailable', 0], 'unknown' => [200, 'evatr-9999', 'unavailable', 0],
    'own number' => [404, 'evatr-2005', 'own_number', 0],
]);

it('never says "not valid" when the register does not answer', function (Closure|array|string $answer, int $http) {
    vatOn();
    $client = vatClient();
    Http::fake(['ec.europa.eu/*' => $answer instanceof Closure ? $answer : Http::response($answer, $http)]);
    $this->post("/crm/companies/{$client->id}/vat-check")->assertRedirect();

    Http::assertSentCount($answer instanceof Closure ? 0 : 1);
    expect(session('inertia.flash_data')['toast'])->toMatchArray(['type' => 'warning', 'message' => __('crm:vat_check.outcome.unavailable')])
        ->and(VatIdValidation::query()->count())->toBe(0)
        ->and(AuditEntry::query()->where('action', 'crm.vat_id.checked')->sole()->contextData()['outcome'])->toBe('unavailable');
    // Saving and invoicing go on as before.
    $this->put("/crm/companies/{$client->id}", vatForm())->assertSessionHasNoErrors()->assertRedirect();
})->with([
    'no connection' => [fn () => fn () => throw new ConnectionException('ATU12345678'), 0],
    'a country is away' => [['actionSucceed' => false, 'errorWrappers' => [['error' => 'MS_UNAVAILABLE']]], 200],
    'an error page' => ['<html>busy</html>', 500],
    'an answer about another number' => [viesAnswer(false, ['vatNumber' => 'U99999999']), 200],
    'too long' => [str_repeat(' ', 20_000).json_encode(viesAnswer(false)), 200],
]);

it('counts as not checked once number, name or address change, and keeps the old proof', function (array $changes) {
    vatOn();
    $client = vatClient();
    Http::fake(['ec.europa.eu/*' => Http::response(viesAnswer(true))]);
    $this->post("/crm/companies/{$client->id}/vat-check");
    $state = fn (string $state) => $this->get("/crm/companies/{$client->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('vatCheck.state', $state)->has('vatCheck.checks', 1));
    $this->put("/crm/companies/{$client->id}", vatForm())->assertSessionHasNoErrors();
    $state('valid');

    $this->put("/crm/companies/{$client->id}", array_replace_recursive(vatForm(), $changes))->assertSessionHasNoErrors();
    $state('unchecked');
    Http::assertSentCount(1);

    // With the check switched off again the proof still shows.
    vatOn(false);
    $this->get("/crm/companies/{$client->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('vatCheck.enabled', false)->has('vatCheck.checks', 1));
})->with([[['tax' => ['vat_id' => 'ATU87654321']]], [['name' => 'Another Name']], [['address' => ['city' => 'Elsewhere']]]]);

it('warns before an invoice and never stops it or changes its tax', function () {
    vatGermanSeller();
    vatOn();
    $client = vatClient();
    $preview = fn (): array => app(Invoices::class)->preview(app(Invoices::class)->draft($client->id, '2026-10-01', '2026-10-31', [['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => '100', 'rate_class' => 'standard']], $this->controller));
    $first = $preview();
    expect($first['warnings'])->toBe(['vat_id_unchecked']);

    Http::fake(['api.evatr.vies.bzst.de/*' => Http::sequence()->push(['status' => 'evatr-0000'])->push(['status' => 'evatr-2001'], 404)]);
    $this->post("/crm/companies/{$client->id}/vat-check");
    expect($preview()['warnings'])->toBe([]);
    $this->travelTo('2026-12-06 09:00:00');
    expect($preview()['warnings'])->toBe(['vat_id_unchecked']);

    auth()->logout();
    $this->flushSession()->actingAs($this->controller)->post("/crm/companies/{$client->id}/vat-check")->assertRedirect("/crm/companies/{$client->id}");
    $last = $preview();
    expect($last['warnings'])->toBe(['vat_id_invalid'])->and($last['problems'])->toBe($first['problems'])->and($last['totals'])->toEqual($first['totals']);
    Http::assertSentCount(2);

    // Off: an answer that is there still warns, a missing one does not.
    vatOn(false);
    expect($preview()['warnings'])->toBe(['vat_id_invalid']);
});

it('never calls while a client is saved or imported, and has nothing to ask without a number of the EU', function () {
    vatOn();
    $this->post('/crm/companies', vatForm())->assertSessionHasNoErrors();
    foreach ([vatClient('BA', null, 'domestic'), vatClient('AT', null, 'private'), vatClient('CH', 'CHE123456789', 'non_eu_business')] as $client) {
        $this->postJson("/crm/companies/{$client->id}/vat-check")->assertUnprocessable();
        $this->get("/crm/companies/{$client->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('vatCheck', null));
    }
    expect($this->lookedUp->count())->toBe(0);
});

it('is for who keeps the tax data; an app reads the proof and cannot start a check', function () {
    vatOn();
    $client = vatClient();
    Http::fake(['ec.europa.eu/*' => Http::response(viesAnswer(true))]);
    $this->post("/crm/companies/{$client->id}/vat-check");
    $this->actingAs(vatUser('project_lead'))->post("/crm/companies/{$client->id}/vat-check")->assertForbidden();
    auth()->logout();

    $role = Role::query()->where('key', 'controller')->firstOrFail();
    app(RoleManager::class)->grant($role, ['core.api_tokens.manage'], vatUser('admin'));
    $secret = app(ApiTokens::class)->create($this->controller->fresh(), 'books', ['crm:read', 'crm:write'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($secret)->getJson("/api/v1/crm/companies/{$client->id}/vat-checks")->assertOk()->assertJsonPath('state', 'valid')->assertJsonPath('data.0.reference', 'WAPIAAAA')->assertJsonCount(1, 'data');
    $this->postJson("/api/v1/crm/companies/{$client->id}/vat-checks")->assertNotFound();
    $this->postJson("/api/v1/crm/companies/{$client->id}/vat-check")->assertNotFound();
    Http::assertSentCount(1);
});

/** The warnings about the number on a draft for a service of these days. */
function vatWarnings(Company $client, string $from, string $to): array
{
    $draft = app(Invoices::class)->draft($client->id, $from, $to, [['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => '100', 'rate_class' => 'standard']], test()->controller);

    return array_values(array_filter(app(Invoices::class)->preview($draft)['warnings'], fn (string $w): bool => str_starts_with($w, 'vat_id_')));
}

function vatAnswered(Company $client, array $answer, int $http = 200): void
{
    Http::fake(['api.evatr.vies.bzst.de/*' => Http::response($answer, $http)]);
    test()->post("/crm/companies/{$client->id}/vat-check")->assertRedirect();
}

it('shows a number with another name as such, warns before the invoice and changes no tax', function () {
    vatGermanSeller();
    vatOn();
    $client = vatClient();
    vatAnswered($client, ['status' => 'evatr-0000', 'ergFirmenname' => 'B']);

    expect(session('inertia.flash_data')['toast'])->toMatchArray(['type' => 'warning', 'message' => __('crm:vat_check.outcome.differs')]);
    $this->get("/crm/companies/{$client->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('vatCheck.state', 'differs'));
    expect(vatWarnings($client, '2026-10-01', '2026-10-31'))->toBe(['vat_id_differs']);
});

it('counts the days the register names: valid at the service, not valid today', function () {
    vatGermanSeller();
    vatOn();
    $client = vatClient();
    vatAnswered($client, ['status' => 'evatr-2006', 'gueltigAb' => '2020-01-01', 'gueltigBis' => '2026-10-31']);

    expect(session('inertia.flash_data')['toast'])->toMatchArray(['type' => 'error', 'message' => __('crm:vat_check.outcome.limited')])
        ->and(VatIdValidation::query()->sole()->told)->toEqual(['valid_from' => '2020-01-01', 'valid_to' => '2026-10-31'])
        ->and(vatWarnings($client, '2026-10-01', '2026-10-31'))->toBe([])
        ->and(vatWarnings($client, '2026-11-01', '2026-11-04'))->toBe(['vat_id_invalid']);
});

it('looks at the number the invoice names, not at the one of today', function () {
    vatGermanSeller();
    vatOn();
    $client = vatClient();
    vatAnswered($client, ['status' => 'evatr-0000']);
    // Another number from December on: the services of October keep the old one.
    $this->travelTo('2026-12-02 09:00:00');
    auth()->logout();
    $this->flushSession()->actingAs($this->controller);
    app(Companies::class)->update($client, array_replace_recursive(vatInput(), ['tax' => ['vat_id' => 'ATU87654321', 'valid_from' => '2026-12-01']]), $this->controller);
    $client = $client->fresh();

    expect(vatWarnings($client, '2026-10-01', '2026-10-31'))->toBe([])->and(vatWarnings($client, '2026-12-01', '2026-12-02'))->toBe(['vat_id_unchecked']);
});

it('asks about no number where the customer owes no tax', function () {
    vatGermanSeller();
    vatOn();
    expect(vatWarnings(vatClient('AT', 'ATU12345678', 'public_sector'), '2026-10-01', '2026-10-31'))->toBe(['vat_id_unchecked'])
        ->and(vatWarnings(vatClient('DE', 'DE123456789', 'domestic'), '2026-10-01', '2026-10-31'))->toBe([]);
});

it('counts an answer without the own number, or to another postal code, as no answer', function () {
    vatOn();
    $client = vatClient();
    Http::fake(['ec.europa.eu/*' => Http::response(viesAnswer(true))]);
    $this->post("/crm/companies/{$client->id}/vat-check");
    $state = fn (string $state) => $this->get("/crm/companies/{$client->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('vatCheck.state', $state));
    $state('valid');
    $this->put("/crm/companies/{$client->id}", array_replace_recursive(vatForm(), ['address' => ['postal_code' => '01000']]))->assertSessionHasNoErrors();
    $state('unchecked');
    $this->put("/crm/companies/{$client->id}", vatForm())->assertSessionHasNoErrors();
    $state('valid');

    // The German office asks more than the other register did.
    vatGermanSeller();
    $state('unchecked');
});

it('asks no more than a day allows for one company, and says that the register gave no answer (security review)', function () {
    vatOn();
    $client = vatClient();
    Http::fake(['ec.europa.eu/*' => Http::response(viesAnswer(true))]);
    RateLimiter::increment("vat-check:{$client->tenant_id}", 86400, 199);
    $this->post("/crm/companies/{$client->id}/vat-check")->assertRedirect();
    $this->post("/crm/companies/{$client->id}/vat-check")->assertRedirect();
    Http::assertSentCount(1);
    expect(session('inertia.flash_data')['toast']['message'])->toBe(__('crm:vat_check.outcome.unavailable'));
});
