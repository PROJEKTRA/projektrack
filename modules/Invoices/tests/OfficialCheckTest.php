<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Laravel\Sanctum\Sanctum;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\Invoices;
use Modules\Invoices\Domain\OfficialCheck;
use Modules\Invoices\Domain\OfficialCheckFindings;

/*
 * S-1838: the official rules for an e-invoice, asked from a service of the
 * operator before the invoice is issued.
 */

beforeEach(function () {
    $this->travelTo('2026-11-05 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('invoices');
    $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->admin, Role::query()->where('key', 'admin')->firstOrFail());
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], $this->admin);
    app()->forgetScopedInstances();
    config(['projektrack.einvoice_check_url' => 'http://validator.test:8081/']);
    Http::preventStrayRequests();
    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
});

/** @param array<string, string|null> $tax */
function officialCompany(string $format = 'xrechnung_cii', array $tax = ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null]): Company
{
    return app(Companies::class)->create([
        'company' => ['name' => 'Customer DE', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => $format, 'leitweg_id' => '04011000-1234512345-06'],
        'tax' => $tax,
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '10000', 'country_code' => $tax['country_code']],
        'contacts' => [['last_name' => 'Amt', 'email' => 'invoice@example.test', 'invoice_recipient' => true]],
    ], test()->admin);
}

function officialDraft(string $format = 'xrechnung_cii'): Invoice
{
    return app(Invoices::class)->draft(officialCompany($format)->id, '2026-10-01', '2026-10-31', [['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => '100', 'rate_class' => 'standard']], test()->admin);
}

/** @param list<array{0: string, 1: string, 2: string}> $messages level, code, text */
function officialReport(array $messages = [], bool $valid = true): string
{
    $said = implode('', array_map(fn (array $m): string => "<rep:message id=\"m\" level=\"{$m[0]}\" code=\"{$m[1]}\">{$m[2]}</rep:message>", $messages));

    return '<?xml version="1.0" encoding="UTF-8"?><rep:report xmlns:rep="http://www.xoev.de/de/validator/varl/1" valid="'.($valid ? 'true' : 'false')."\"><rep:validationStepResult>{$said}</rep:validationStepResult></rep:report>";
}

function officialSeen(Invoice $draft): string
{
    return (string) app(Invoices::class)->preview($draft->refresh())['seen'];
}

it('asks the official rules before it issues, and issues what they accept', function () {
    Http::fake(['validator.test:8081/' => Http::response(officialReport([['warning', 'BR-DE-21', 'Use the newest version'], ['information', 'X', 'Nothing']]))]);
    $draft = officialDraft();
    $this->post("/invoices/{$draft->id}/finalize", ['seen' => officialSeen($draft)])->assertSessionHasNoErrors()->assertRedirect();
    app(TenantContext::class)->set($this->tenant);
    $issued = $draft->refresh();
    expect($issued->status)->not->toBe('draft')->and($issued->official_check)->toBe('passed')
        ->and(AuditEntry::query()->where('action', 'invoices.finalized')->sole()->contextData()['official_check'])->toBe('passed');
    // Once, to the address of the operator, with the whole invoice as XML.
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $r): bool => $r->url() === 'http://validator.test:8081/' && $r->method() === 'POST' && $r->hasHeader('Content-Type', 'application/xml') && str_contains($r->body(), 'CrossIndustryInvoice') && str_contains($r->body(), 'Synthetic Seller GmbH'));
    $this->get("/invoices/{$draft->id}")->assertInertia(fn ($p) => $p->where('invoice.official_check', 'passed')->etc());
});

it('does not issue what the official rules refuse, and says each error', function () {
    Http::fake(['*' => Http::response(officialReport([['error', 'BR-DE-15', 'The   element "Buyer reference" must be there.'], ['error', 'BR-CO-10', 'The sum is wrong.'], ['warning', 'BR-DE-21', 'A hint']], false), 406)]);
    $draft = officialDraft();
    $this->post("/invoices/{$draft->id}/finalize", ['seen' => officialSeen($draft)])->assertSessionHasErrors(['invoice' => __('invoices:official.error', ['code' => 'BR-DE-15', 'text' => 'The element "Buyer reference" must be there.'])]);
    app(TenantContext::class)->set($this->tenant);
    expect(session('errors')->get('invoice'))->toHaveCount(2)->and($draft->refresh()->status)->toBe('draft')->and($draft->number)->toBeNull();
});

it('refuses also when the service names no reason', function () {
    Http::fake(['*' => Http::response(officialReport([], false), 406)]);
    $draft = officialDraft();
    $this->post("/invoices/{$draft->id}/finalize", ['seen' => officialSeen($draft)])->assertSessionHasErrors(['invoice' => __('invoices:official.refused')]);
});

it('issues without the official check when the service does not answer, and says so inside the company', function (Closure $answer) {
    Http::fake(['*' => $answer]);
    $draft = officialDraft();
    $this->post("/invoices/{$draft->id}/finalize", ['seen' => officialSeen($draft)])->assertSessionHasNoErrors()->assertRedirect();
    app(TenantContext::class)->set($this->tenant);
    expect($draft->refresh()->official_check)->toBe('missing')->and($draft->number)->not->toBeNull();
    // Not in the document: what the customer gets says nothing of it.
    expect(json_encode($draft->content()))->not->toContain('official_check');
    $this->get("/invoices/{$draft->id}")->assertInertia(fn ($p) => $p->where('invoice.official_check', 'missing')->etc());
})->with([
    'no connection' => [fn () => fn () => throw new ConnectionException('timed out')],
    'not configured well' => [fn () => fn () => Http::response('', 422)],
    'broken' => [fn () => fn () => Http::response('', 500)],
    'another site' => [fn () => fn () => Http::response('<html><body>Hello</body></html>')],
    'no XML' => [fn () => fn () => Http::response('ok')],
    'a redirect' => [fn () => fn () => Http::response('', 302, ['Location' => 'http://elsewhere.test/'])],
]);

it('asks nobody for a plain PDF, without a service, or while something else is missing', function (string $format, string $url) {
    Http::fake();
    config(['projektrack.einvoice_check_url' => $url]);
    $draft = officialDraft($format);
    $this->post("/invoices/{$draft->id}/finalize", ['seen' => str_repeat('0', 64)])->assertSessionHasErrors('invoice');
    $this->post("/invoices/{$draft->id}/finalize", ['seen' => officialSeen($draft)])->assertSessionHasNoErrors()->assertRedirect();
    app(TenantContext::class)->set($this->tenant);
    expect($draft->refresh()->official_check)->toBeNull();
    Http::assertNothingSent();
})->with(['plain PDF' => ['pdf', 'http://validator.test:8081'], 'no service' => ['zugferd', '']]);

it('takes no other kind of address', function (string $url) {
    Http::fake();
    config(['projektrack.einvoice_check_url' => $url]);
    expect(app(OfficialCheck::class)->check('<x/>')['state'])->toBe('unavailable')->and(app(OfficialCheckFindings::class)->findings()[0]->ok)->toBeFalse();
    Http::assertNothingSent();
})->with(['file:///etc/passwd', 'validator.test:8081', 'ftp://validator.test']);

it('checks a draft on request and says which checks were made', function () {
    Http::fake(['*' => Http::sequence()->push(officialReport([['warning', 'BR-DE-21', 'A hint']]))->push(officialReport([['error', 'BR-1', 'Wrong']], false), 406)->push('', 500)]);
    $draft = officialDraft('xrechnung_ubl');
    $steps = fn (string $schema, string $rules, string $official): array => [['step' => 'schema', 'state' => $schema], ['step' => 'rules', 'state' => $rules], ['step' => 'official', 'state' => $official]];
    $check = fn () => $this->postJson("/invoices/{$draft->id}/check");
    $check()->assertOk()->assertJsonPath('steps', $steps('passed', 'passed', 'passed'))->assertJsonPath('problems.0', ['code' => 'BR-DE-21', 'field' => '', 'text' => __('invoices:official.error', ['code' => 'BR-DE-21', 'text' => 'A hint']), 'stops' => false]);
    $check()->assertOk()->assertJsonPath('steps', $steps('passed', 'passed', 'failed'))->assertJsonPath('problems.0.stops', true);
    $check()->assertOk()->assertJsonPath('steps', $steps('passed', 'passed', 'unavailable'))->assertJsonPath('problems', []);
    // The own rules come first: a document that breaks them does not leave the server.
    app(TenantContext::class)->set($this->tenant);
    Company::query()->findOrFail($draft->company_id)->update(['leitweg_id' => null]);
    $check()->assertOk()->assertJsonPath('steps', $steps('not_run', 'failed', 'not_run'));
    Http::assertSentCount(3);
    config(['projektrack.einvoice_check_url' => '']);
    Company::query()->findOrFail($draft->company_id)->update(['leitweg_id' => '04011000-1234512345-06']);
    $check()->assertOk()->assertJsonPath('steps', $steps('passed', 'passed', 'off'));
    app(TenantContext::class)->set($this->tenant);
    Company::query()->findOrFail($draft->company_id)->update(['einvoice_format' => 'pdf']);
    $check()->assertOk()->assertExactJson(['steps' => [], 'problems' => []]);
    // Nothing was issued or changed by looking.
    app(TenantContext::class)->set($this->tenant);
    expect($draft->refresh()->status)->toBe('draft')->and($draft->official_check)->toBeNull();
});

it('checks over the API with the right to make invoices, and only drafts', function () {
    Http::fake(['*' => Http::response(officialReport())]);
    $draft = officialDraft();
    Sanctum::actingAs($this->admin, ['invoices:read']);
    $this->postJson("/api/v1/invoices/{$draft->id}/check")->assertOk()->assertJsonPath('steps.2', ['step' => 'official', 'state' => 'passed']);
    app(TenantContext::class)->set($this->tenant);
    app(Invoices::class)->finalizeUnseen($draft->refresh(), $this->admin);
    $this->postJson("/api/v1/invoices/{$draft->id}/check")->assertNotFound();
    $adviser = User::factory()->withTwoFactor()->create();
    app(RoleManager::class)->assign($adviser, Role::query()->where('key', 'tax_adviser')->firstOrFail());
    app()->forgetScopedInstances();
    $this->actingAs($adviser)->postJson("/invoices/{$draft->id}/check")->assertForbidden();
});

it('tells the system check whether the service answers', function () {
    Http::fake(['validator.test:8081/server/health' => Http::sequence()->push('<health><status>UP</status></health>')->push('', 503)]);
    $findings = fn (): array => array_map(fn ($f): array => [$f->check, $f->ok, $f->detail], app(OfficialCheckFindings::class)->findings());
    expect($findings())->toBe([['einvoice_check', true, null]])->and($findings())->toBe([['einvoice_check', false, null]]);
    config(['projektrack.einvoice_check_url' => '']);
    expect($findings())->toBe([]);
});

// Against the real service where one runs, as in the CI job for e-invoices.
it('asks about the very document that would be issued, without the words of a draft', function (Closure $make) {
    $sent = '';
    Http::fake(function ($request) use (&$sent) {
        $sent = $request->body();

        return Http::response(officialReport([]));
    });
    $draft = $make();
    $xml = (string) app(Invoices::class)->finalizeUnseen($draft, $this->admin)->refresh()->content()['xml'];
    expect($sent)->toContain('<ram:ID>Draft</ram:ID>')->and(str_replace('<ram:ID>Draft</ram:ID>', "<ram:ID>{$draft->refresh()->number}</ram:ID>", $sent))->toBe($xml);
})->with([
    'two rates and a discount' => [fn (): Invoice => app(Invoices::class)->draft(officialCompany()->id, '2026-10-01', '2026-10-31', [
        ['description' => 'Work', 'quantity' => '3', 'unit' => 'piece', 'unit_price' => '33.33', 'rate_class' => 'standard', 'discount' => '10'],
        ['description' => 'Book', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => '19.99', 'rate_class' => 'reduced'],
    ], test()->admin)],
    'reverse charge' => [fn (): Invoice => app(Invoices::class)->draft(officialCompany('zugferd', ['tax_status' => 'eu_business', 'country_code' => 'AT', 'vat_id' => 'ATU12345675'])->id, '2026-10-01', '2026-10-31', [['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => '100', 'rate_class' => 'standard']], test()->admin)],
    'outside the EU' => [fn (): Invoice => app(Invoices::class)->draft(officialCompany('zugferd', ['tax_status' => 'non_eu_business', 'country_code' => 'CH', 'vat_id' => null])->id, '2026-10-01', '2026-10-31', [['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => '100', 'rate_class' => 'standard']], test()->admin)],
]);

it('takes a format its rules do not know for not checked, never for refused', function () {
    $none = '<rep:report xmlns:rep="http://www.xoev.de/de/validator/varl/1" valid="false"><rep:noScenarioMatched/></rep:report>';
    Http::fake(['*' => Http::response($none, 406)]);
    $draft = officialDraft();
    $this->post("/invoices/{$draft->id}/finalize", ['seen' => officialSeen($draft)])->assertSessionHasNoErrors()->assertRedirect();
    app(TenantContext::class)->set($this->tenant);
    expect($draft->refresh()->official_check)->toBe('missing');
});

it('takes the level the rules give a message, not the one it was written with', function () {
    $levels = '<s:customLevel xmlns:s="http://www.xoev.de/de/validator/framework/1/scenarios" level="error">CII-SR-465 CII-SR-466</s:customLevel><s:customLevel xmlns:s="http://www.xoev.de/de/validator/framework/1/scenarios" level="warning">BR-CL-21</s:customLevel>';
    Http::fake(['*' => Http::response(str_replace('</rep:report>', $levels.'</rep:report>', officialReport([['warning', 'CII-SR-465', 'Raised'], ['error', 'BR-CL-21', 'Lowered']], false)), 406)]);
    $result = app(OfficialCheck::class)->check('<x/>');
    expect(array_column($result['errors'], 'code'))->toBe(['CII-SR-465'])->and(array_column($result['hints'], 'code'))->toBe(['BR-CL-21']);
});

it('takes back what was issued without asking anybody, and asks about its replacement', function () {
    Http::fake(['*' => Http::response(officialReport())]);
    $invoices = app(Invoices::class);
    $first = $invoices->finalizeUnseen(officialDraft(), $this->admin);
    $second = $invoices->finalizeUnseen($invoices->draft($first->company_id, '2026-10-01', '2026-10-31', [['description' => 'Work', 'quantity' => '2', 'unit' => 'piece', 'unit_price' => '100', 'rate_class' => 'standard']], $this->admin), $this->admin);
    Http::assertSentCount(2);
    $invoices->credit($second->refresh(), [1 => '1'], 'Less work', $this->admin);
    $replacement = $invoices->correct($first->refresh(), $this->admin);
    Http::assertSentCount(2);
    $invoices->finalizeUnseen($replacement, $this->admin);
    Http::assertSentCount(3);
});

it('asks nobody about a draft that changed since it was seen', function () {
    Http::fake();
    $draft = officialDraft();
    $this->post("/invoices/{$draft->id}/finalize", ['seen' => str_repeat('0', 64)])->assertSessionHasErrors('invoice');
    Http::assertNothingSent();
});

it('waits for a service that hangs once, not for each invoice', function () {
    $asked = 0;
    Http::fake(function () use (&$asked): never {
        $asked++;
        throw new ConnectionException('timed out');
    });
    foreach (range(1, 3) as $i) {
        expect(app(OfficialCheck::class)->check('<x/>')['state'])->toBe('unavailable');
    }
    expect($asked)->toBe(1);
    $this->travel(31)->seconds();
    app(OfficialCheck::class)->check('<x/>');
    expect($asked)->toBe(2);
});

it('does one check of a person at a time', function () {
    Http::fake(['*' => Http::response(officialReport([]))]);
    $draft = officialDraft();
    $busy = Cache::lock("invoice-check:{$this->admin->id}", 30);
    $busy->get();
    $this->postJson("/invoices/{$draft->id}/check")->assertTooManyRequests();
    $busy->release();
    $this->postJson("/invoices/{$draft->id}/check")->assertOk();
});

it('takes an answer without an end for no answer', function () {
    Http::fake(['*' => Http::response(officialReport([['warning', 'BR-1', str_repeat('x', 6 * 1024 * 1024)]]))]);
    expect(app(OfficialCheck::class)->check('<x/>')['state'])->toBe('unavailable');
});

it('issues nothing that nobody checked because the draft was another one a moment before', function () {
    Http::fake();
    $draft = officialDraft('pdf');
    $seen = officialSeen($draft);
    // The format of the customer changes between the question and the issue.
    $once = false;
    DB::listen(function ($query) use (&$once): void {
        if (! $once && str_contains($query->sql, 'for update') || (! $once && str_contains($query->sql, 'document_number'))) {
            $once = true;
            Company::query()->update(['einvoice_format' => 'zugferd']);
        }
    });
    $this->post("/invoices/{$draft->id}/finalize", ['seen' => $seen]);
    app(TenantContext::class)->set($this->tenant);
    expect($draft->refresh()->status === 'finalized' && $draft->official_check === null && app(Invoices::class)->formatOf($draft) !== 'pdf')->toBeFalse();
});

it('understands the answers of the real validator', function (string $format) {
    config(['projektrack.einvoice_check_url' => getenv('KOSIT_VALIDATOR_URL')]);
    Http::allowStrayRequests();
    $draft = officialDraft($format);
    $xml = (string) app(Invoices::class)->finalizeUnseen($draft, $this->admin)->refresh()->content()['xml'];
    expect($draft->refresh()->official_check)->toBe('passed')->and(app(OfficialCheckFindings::class)->findings()[0]->ok)->toBeTrue();
    // Without its currency no format is right.
    $bad = app(OfficialCheck::class)->check(str_replace('>EUR<', '>XXQ<', $xml));
    expect($bad['state'])->toBe('failed')->and($bad['errors'][0]['code'])->not->toBe('');
})->with(['xrechnung_cii', 'xrechnung_ubl', 'zugferd'])->skip(! getenv('KOSIT_VALIDATOR_URL'), 'needs the validator');

/*
 * The other tests answer in place of the service. These two ask over the network, or a fault of the client is never seen.
 */
it('hears a service that answers over the network, and stops one that does not end', function (string $body, string $state, bool $ready) {
    $dir = storage_path('framework/testing/official-'.bin2hex(random_bytes(4)));
    mkdir($dir, 0777, true);
    file_put_contents("{$dir}/index.php", '<?php '.$body);
    $port = (static function (): int {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    })();
    $server = Process::start([PHP_BINARY, '-S', "127.0.0.1:{$port}", "{$dir}/index.php"]);
    try {
        for ($i = 0; $i < 100 && ! @fsockopen('127.0.0.1', $port, timeout: 1); $i++) {
            usleep(100_000);
        }
        Http::allowStrayRequests();
        config(['projektrack.einvoice_check_url' => "http://127.0.0.1:{$port}"]);
        expect(app(OfficialCheck::class)->answers())->toBe($ready)
            ->and(app(OfficialCheck::class)->check('<Invoice/>')['state'])->toBe($state);
    } finally {
        $server->stop(1);
        unlink("{$dir}/index.php");
        rmdir($dir);
    }
})->with([
    'a report' => ['echo "<report><assessment/></report>";', 'passed', true],
    'without an end' => ['echo "<report>"; for ($i = 0; $i < 200; $i++) { echo str_repeat("x", 100000); }', 'unavailable', false],
]);
