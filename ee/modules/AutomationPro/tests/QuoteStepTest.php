<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Authorization\RoleManager;
use App\Automation\Automations;
use App\Automation\Happened;
use App\Documents\NumberSequence;
use App\Licensing\InstanceId;
use App\Licensing\InstanceLicense;
use App\Licensing\LicenseToken;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Modules\Automation\Domain\Rule;
use Modules\Automation\Domain\Run;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Quotes\Domain\Quote;

/*
 * S-1892: a rule prepares a quote; a person looks at it and sends it.
 */

beforeEach(function () {
    $this->travelTo('2026-12-31 12:00:00');
    $this->tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM', 'timezone' => 'Europe/Sarajevo']);
    $pair = sodium_crypto_sign_keypair();
    config(['license-keys.keys' => [['kid' => 'k', 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)), 'valid_from' => '2026-09-01T00:00:00Z', 'valid_until' => '2027-12-31T00:00:00Z', 'status' => 'active']]]);
    app()->forgetScopedInstances();
    app(InstanceLicense::class)->install(LicenseToken::encode([
        'addons' => [], 'features' => [], 'binding' => ['domains' => ['localhost'], 'instance_id' => app(InstanceId::class)->get()], 'customer' => ['id' => 'lc_1', 'name' => 'Demo d.o.o.'],
        'edition' => 'business', 'plan' => 'founding_customer_business', 'issued_at' => '2026-09-02T09:00:00Z', 'not_before' => '2026-09-02T00:00:00Z', 'expires_at' => '2027-09-01T00:00:00Z',
        'grace' => ['expiry_days' => 14], 'iss' => 'projektra-licensing', 'kid' => 'k', 'license_id' => 'lic_01JD8QA2H6W4C8E0G2J4L6N8Q0', 'seats' => ['full' => 12, 'light' => 5], 'serial' => 3, 'status' => 'active', 'v' => 1,
    ], sodium_crypto_sign_secretkey($pair)));
    app()->forgetInstance(InstanceLicense::class);
    foreach (['quotes', 'automation', 'automation_pro'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    app()->forgetScopedInstances();
    config(['queue.default' => 'database']);
    Notification::fake();
    $this->selma = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => 'Selma']);
    app(RoleManager::class)->assign($this->selma, Role::query()->where('key', 'admin')->firstOrFail());
    app()->forgetScopedInstances();
    $this->client = app(Companies::class)->create([
        'company' => ['name' => 'Demo d.o.o.', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'eu_business', 'country_code' => 'DE', 'vat_id' => 'DE999999999'],
        'address' => ['line1' => 'Ulica 2', 'city' => 'Zenica', 'postal_code' => '72000', 'country_code' => 'DE'],
    ], $this->selma)->id;
});

/** @param array<string, string> $with */
function quoteStep(array $with = []): array
{
    return ['do' => 'automation_pro.quote', 'settings' => ['customer' => test()->client, 'title' => 'Quarterly order', 'line' => 'Service', 'quantity' => '10', 'price' => '80.00', ...$with]];
}

/** @param list<array<string, mixed>> $steps */
function quarterly(array $steps): Rule
{
    test()->actingAs(test()->selma)->post('/automation', ['name' => 'Quarter', 'project_id' => null, 'trigger' => 'automation_pro.schedule', 'on' => ['every' => 'month', 'time' => '08:00', 'weekday' => '', 'monthday' => '1'], 'query' => '', 'steps' => $steps])->assertSessionHasNoErrors();
    $rule = Rule::query()->sole();
    test()->put("/automation/{$rule->id}/switch", ['enabled' => true])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();

    return $rule->refresh();
}

function quarterBegins(): Run
{
    $tenant = app(TenantContext::class)->current();
    test()->travelTo('2027-01-01 07:00:30');
    Artisan::call('projektrack:automation:due');
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--memory' => 4096]);
    app(TenantContext::class)->set($tenant);

    return Run::query()->sole();
}

it('makes the draft of a quote in the currency of the client, as the owner of the rule, and sends nothing', function () {
    quarterly([quoteStep()]);
    $run = quarterBegins();
    $quote = Quote::query()->sole();
    $version = $quote->latest();
    expect($run->log[0]['what'] ?? null)->toContain('Demo d.o.o.')->and($run->status)->toBe('done')->and($quote->only(['title', 'company_id', 'currency', 'created_by']))->toBe(['title' => 'Quarterly order', 'company_id' => $this->client, 'currency' => 'EUR', 'created_by' => $this->selma->id])
        ->and($version->status)->toBe('draft')->and($version->net_minor)->toBe(80_000)->and($version->lines()->sole()->only(['description', 'unit', 'net_minor', 'rate_class', 'choice']))->toBe(['description' => 'Service', 'unit' => 'piece', 'net_minor' => 80_000, 'rate_class' => 'standard', 'choice' => 'included']);
    Notification::assertNothingSent();
});

it('rounds as a quote does and takes a comma', function () {
    quarterly([quoteStep(['quantity' => '3', 'price' => '33,33'])]);
    quarterBegins();
    expect(Quote::query()->sole()->latest()->net_minor)->toBe(9_999);
});

it('fails and keeps nothing when the owner may no longer write quotes', function () {
    quarterly([quoteStep()]);
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'admin')->firstOrFail(), ['quotes.create']);
    app()->forgetScopedInstances();
    $run = quarterBegins();
    expect($run->status)->toBe('failed')->and($run->log[0]['error'] ?? $run->log[0]['what'] ?? '')->not->toBe('')->and(Quote::query()->count())->toBe(0)
        ->and(NumberSequence::query()->where('document_type', 'quote')->count())->toBe(0);
});

it('fails and keeps nothing for an amount that is none', function () {
    $this->actingAs($this->selma)->post('/automation', ['name' => 'Quarter', 'project_id' => null, 'trigger' => 'automation_pro.schedule', 'on' => ['every' => 'month', 'time' => '08:00', 'weekday' => '', 'monthday' => '1'], 'query' => '', 'steps' => [quoteStep(['price' => 'much'])]])->assertSessionHasErrors('steps.0.settings.price');
    expect(Rule::query()->count())->toBe(0);
    // What a word fills in is known only when the rule runs: here it is the name of the rule.
    quarterly([quoteStep(['price' => '{{rule}}'])]);
    expect(quarterBegins()->status)->toBe('failed')->and(Quote::query()->count())->toBe(0);
});

it('fails and keeps nothing for a client who is not one any more', function () {
    quarterly([quoteStep()]);
    Company::query()->findOrFail($this->client)->update(['status' => 'inactive']);
    app()->forgetScopedInstances();
    expect(quarterBegins()->status)->toBe('failed')->and(Quote::query()->count())->toBe(0);
});

it('says in a trial what it would make, and uses no number', function () {
    $done = app(Automations::class)->source('automation_pro')->act('automation_pro.quote', quoteStep()['settings'], new Happened('automation_pro.schedule'), $this->selma, true);
    expect($done->what)->toContain('Demo d.o.o.')->toContain('Quarterly order')->and(Quote::query()->count())->toBe(0)
        ->and(NumberSequence::query()->where('document_type', 'quote')->count())->toBe(0);
});

it('is not offered while the module is off, and a rule that has the step says so', function () {
    $rule = quarterly([quoteStep()]);
    app(TenantModules::class)->disable('quotes');
    app()->forgetScopedInstances();
    $offered = array_column(app(Automations::class)->source('automation_pro')->actions($this->selma, null), 'key');
    expect($offered)->not->toContain('automation_pro.quote');
    $run = quarterBegins();
    expect($run->status)->toBe('failed')->and(json_encode($run->log))->toContain('Quotes are switched off')->and(Quote::query()->count())->toBe(0)->and($rule->id)->not->toBeNull();
});
