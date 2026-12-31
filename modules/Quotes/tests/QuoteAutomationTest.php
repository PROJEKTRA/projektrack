<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Automation\Happened;
use App\Models\Role;
use App\Models\SharedLink;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Privacy\ContactData;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Modules\Automation\Domain\Heard;
use Modules\Automation\Domain\Rule;
use Modules\Automation\Domain\RuleNotice;
use Modules\Automation\Domain\Rules;
use Modules\Automation\Domain\Run;
use Modules\Crm\Domain\Companies;
use Modules\Quotes\Domain\Quote;
use Modules\Quotes\Domain\QuoteAutomation;
use Modules\Quotes\Domain\QuoteLink;
use Modules\Quotes\Domain\Quotes;
use Modules\Quotes\Domain\QuoteVersion;

/*
 * S-1885: rules on quotes: sent, accepted, declined, about to end and ended without an answer.
 */

beforeEach(function () {
    $this->travelTo('2027-03-01 09:00:00');
    $this->tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM', 'timezone' => 'Europe/Sarajevo']);
    foreach (['quotes', 'automation'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    Notification::fake();
    $this->admin = offerUser('admin', 'Amra');
    $this->selma = offerUser('controller', 'Selma');
    app(Settings::class)->save('invoices', ['legal_name' => 'Demo d.o.o.', 'street' => 'Ulica 1', 'postal_code' => '72270', 'city' => 'Travnik', 'tax_number' => '4200000000009', 'vat_status' => 'registered', 'vat_id' => '200000000009', 'legal_texts_confirmed' => true], $this->admin);
    app()->forgetScopedInstances();
    $this->client = offerClient('Klijent d.o.o.');
    $this->actingAs($this->admin);
});

function offerUser(string $role, string $name): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => $name]);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

function offerClient(string $name, string $currency = 'BAM'): string
{
    return app(Companies::class)->create([
        'company' => ['name' => $name, 'kind' => 'customer', 'document_locale' => 'en', 'currency' => $currency, 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => $currency === 'BAM' ? ['tax_status' => 'domestic', 'country_code' => 'BA', 'vat_id' => null] : ['tax_status' => 'non_eu_business', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Ulica 2', 'city' => 'Zenica', 'postal_code' => '72000', 'country_code' => 'BA'],
    ], test()->admin)->id;
}

function offerSent(string $price, string $currency = 'BAM', string $until = '2027-03-31'): Quote
{
    $quote = app(Quotes::class)->create($currency === 'BAM' ? test()->client : offerClient('Kunde GmbH', $currency), 'Web shop', test()->admin);
    offerSend($quote, $price, $until);

    return $quote->refresh();
}

function offerSend(Quote $quote, string $price, string $until = '2027-03-31'): void
{
    // Days later the session of before is over.
    test()->flushSession();
    test()->actingAs(test()->admin)->put("/quotes/{$quote->id}", ['title' => 'Web shop', 'valid_until' => $until, 'discount' => '0', 'intro' => '', 'closing' => '', 'lines' => [
        ['id' => null, 'kind' => 'fixed', 'job_role_id' => null, 'description' => 'Build', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => $price, 'unit_cost' => null, 'discount' => '0', 'rate_class' => 'standard', 'choice' => 'included'],
    ]])->assertSessionHasNoErrors()->assertRedirect("/quotes/{$quote->id}");
    $quote = $quote->fresh() ?? $quote;
    test()->post("/quotes/{$quote->id}/send", ['seen' => app(Quotes::class)->seen($quote, $quote->latest())])->assertSessionHasNoErrors();
}

/** @param list<array<string, mixed>> $conditions */
function offerRule(string $trigger, array $conditions = [], ?User $tell = null): Rule
{
    $rule = app(Rules::class)->save(null, 'Rule', null, ['trigger' => $trigger, 'on' => [], 'query' => '', 'conditions' => $conditions, 'steps' => [
        ['do' => 'automation.notify', 'settings' => ['to' => [$tell === null ? 'owner' : $tell->id], 'text' => '{{quote.number}}|{{quote.customer}}|{{quote.amount}}|{{quote.until}}|{{quote.decided_by}}']],
    ]], null, test()->admin);
    app(Rules::class)->switch($rule, true, test()->admin);

    return $rule->refresh();
}

/** @return list<Run> the runs so far, and all are forgotten */
function offerRuns(): array
{
    $tenant = app(TenantContext::class)->current();
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--memory' => 4096]);
    app(TenantContext::class)->set($tenant);
    $found = Run::query()->orderBy('id')->get()->all();
    Run::query()->toBase()->delete();

    return $found;
}

function offerDaily(string $utc): void
{
    test()->travelTo($utc);
    $tenant = app(TenantContext::class)->current();
    Artisan::call('projektrack:quotes:reminders');
    app(TenantContext::class)->set($tenant);
}

it('tells once that a customer accepted through the link, also when the page is sent twice', function () {
    offerRule('quotes.accepted', [], $this->selma);
    $quote = offerSent('10000');
    $this->post("/quotes/{$quote->id}/link")->assertSessionHasNoErrors();
    $path = (string) parse_url((string) session('quote_link'), PHP_URL_PATH);
    auth()->logout();
    $this->post("{$path}/accept", ['name' => 'Tarik'])->assertSessionHasNoErrors();
    $this->post("{$path}/accept", ['name' => 'Tarik']);

    expect(array_map(fn (Run $r): string => $r->status, offerRuns()))->toBe(['done']);
    Notification::assertSentToTimes($this->selma, RuleNotice::class, 1);
    Notification::assertSentTo($this->selma, RuleNotice::class, fn (RuleNotice $n): bool => str_contains(json_encode($n) ?: '', 'Tarik') || str_contains(serialize($n), 'Tarik'));
});

it('does not run for a small quote or one in another currency, and the log says why', function () {
    offerRule('quotes.accepted', [['field' => 'net', 'op' => 'min', 'value' => '5000', 'currency' => 'BAM']]);
    foreach ([['4999.99', 'BAM'], ['9000', 'EUR'], ['5000', 'BAM']] as [$price, $currency]) {
        $quote = offerSent($price, $currency);
        $this->post("/quotes/{$quote->id}/decision", ['decision' => 'accept', 'decided_on' => '2027-03-01', 'name' => 'Tarik', 'note' => null])->assertSessionHasNoErrors();
    }
    $runs = offerRuns();

    expect(array_map(fn (Run $r): string => $r->status, $runs))->toBe(['skipped', 'skipped', 'done'])
        ->and($runs[0]->log[0]['what'])->toContain('Amount (net)')->toContain('5.000,00')->toContain('4.999,99')
        ->and($runs[1]->log[0]['what'])->toContain('9.000,00')->toContain('EUR');
});

it('tells that a quote was sent and that it was declined, each once', function () {
    offerRule('quotes.sent');
    offerRule('quotes.declined');
    $quote = offerSent('100');
    // A new link of a sent quote is no second sending.
    $this->post("/quotes/{$quote->id}/link")->assertSessionHasNoErrors();
    expect(offerRuns())->toHaveCount(1);
    $this->post("/quotes/{$quote->id}/decision", ['decision' => 'decline', 'decided_on' => '2027-03-01', 'name' => 'Tarik', 'note' => null])->assertSessionHasNoErrors();
    expect(offerRuns())->toHaveCount(1);
});

it('tells once three days before the end in the time of the company and anew for a new version', function () {
    offerRule('quotes.ending');
    offerRule('quotes.ended');
    $quote = offerSent('100', until: '2027-03-15');
    // Still 11 March in Travnik.
    offerDaily('2027-03-11 22:59:00');
    expect(offerRuns())->toHaveCount(0);
    // 12 March begins there.
    offerDaily('2027-03-11 23:00:00');
    offerDaily('2027-03-12 03:40:00');
    offerDaily('2027-03-13 03:40:00');
    expect(offerRuns())->toHaveCount(1);

    $this->travelTo('2027-03-13 09:00:00');
    offerSend($quote, '120', '2027-03-20');
    offerDaily('2027-03-16 03:40:00');
    // The replaced version ended, but the newer one stands.
    expect(offerRuns())->toHaveCount(0);
    offerDaily('2027-03-17 03:40:00');
    expect(offerRuns())->toHaveCount(1);
    offerDaily('2027-03-21 03:40:00');
    offerDaily('2027-03-22 03:40:00');
    expect(offerRuns())->toHaveCount(1);
});

it('tells nothing about the end of a quote that has an answer', function () {
    offerRule('quotes.ending');
    offerRule('quotes.ended');
    $quote = offerSent('100', until: '2027-03-15');
    $this->post("/quotes/{$quote->id}/decision", ['decision' => 'decline', 'decided_on' => '2027-03-01', 'name' => 'Tarik', 'note' => null])->assertSessionHasNoErrors();
    offerDaily('2027-03-13 03:40:00');
    offerDaily('2027-03-16 03:40:00');
    expect(offerRuns())->toHaveCount(0);
});

it('does not run when the owner may no longer see quotes', function () {
    offerRule('quotes.sent');
    $plain = offerPlain();
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'admin')->firstOrFail(), ['quotes.view']);
    app()->forgetScopedInstances();
    app(QuoteAutomation::class)->raise('sent', ...$plain);

    expect(array_map(fn (Run $r): array => [$r->status, $r->log[0]['what'] ?? ''], offerRuns()))->toBe([['skipped', 'Did not run: the owner of the rule may not see what happened.']]);
    Notification::assertNothingSentTo($this->admin);
});

/** @return array{Quote, QuoteVersion} */
function offerPlain(): array
{
    $quote = app(Quotes::class)->create(test()->client, 'Web shop', test()->selma);

    return [$quote, $quote->latest()];
}

it('never starts the rule of another company', function () {
    offerRule('quotes.sent');
    $other = Tenant::factory()->create();
    [$quote, $version] = offerPlain();
    app(TenantContext::class)->run($other, fn () => app(QuoteAutomation::class)->raise('sent', $quote, $version));

    expect(offerRuns())->toHaveCount(0);
});

it('offers two templates that are off until a person switches them on', function () {
    $this->get('/automation/new')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('templates', fn ($found): bool => collect($found)->pluck('name')->intersect(['quotes:auto.template.ask', 'quotes:auto.template.accepted'])->count() === 2));
    $ask = app(QuoteAutomation::class)->templates()[0];
    $rule = app(Rules::class)->save(null, 'Ask', null, $ask['content'], null, $this->admin);

    expect($rule->refresh()->enabled)->toBeFalse();
});

it('forgets with a contact also the name given with an answer (S-1783, review)', function () {
    $quote = offerSent('100');
    $version = $quote->latest();
    $link = SharedLink::query()->create(['created_by' => $this->admin->id, 'target_type' => QuoteLink::TYPE, 'target_id' => $version->id, 'actions' => ['view'], 'token' => str_repeat('a', 64), 'recipient' => 'nora@customer.test', 'expires_at' => now()->addMonth()]);
    DB::table('quote_versions')->where('id', $version->id)->update(['status' => 'declined', 'decided_name' => 'Nora N. Neu', 'decided_link_id' => $link->id]);
    event(new Happened('quotes.declined', null, null, null, values: ['quote.decided_by' => 'Nora N. Neu']));
    event(new Happened('quotes.declined', null, null, null, values: ['quote.decided_by' => 'Emir Demo']));
    $heard = fn (): int => Heard::query()->where('trigger', 'quotes.declined')->count();
    expect($heard())->toBe(2);
    app(ContactData::class)->forget('nora@customer.test', $this->admin);
    expect($version->refresh()->decided_name)->toBeNull()->and($heard())->toBe(1);
});
