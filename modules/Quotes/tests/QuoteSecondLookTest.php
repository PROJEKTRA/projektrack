<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\ApiToken;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantModule;
use App\Models\User;
use App\Modules\TenantModules;
use App\SecondLook\SecondLook;
use App\SecondLook\SecondLookNeeded;
use App\SecondLook\SecondLookNotice;
use App\SecondLook\SecondLooks;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Address;
use Modules\Crm\Domain\Companies;
use Modules\Quotes\Domain\Quote;
use Modules\Quotes\Domain\QuoteFiles;
use Modules\Quotes\Domain\Quotes;
use Modules\Rates\Contracts\CurrencyRates;
use Modules\Rates\Domain\ExchangeRate;

/*
 * S-1890: the yes of a second person before a large quote goes out.
 */

beforeEach(function () {
    $this->travelTo('2027-03-01 09:00:00');
    $this->tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM', 'timezone' => 'Europe/Sarajevo']);
    app(TenantModules::class)->enable('quotes');
    app()->forgetScopedInstances();
    Notification::fake();
    $this->amra = lookPerson('admin', 'Amra');
    $this->selma = lookPerson('project_lead', 'Selma');
    $this->tarik = lookPerson('controller', 'Tarik');
    app(Settings::class)->save('invoices', ['legal_name' => 'Demo d.o.o.', 'street' => 'Ulica 1', 'postal_code' => '72270', 'city' => 'Travnik', 'tax_number' => '4200000000009', 'vat_status' => 'registered', 'vat_id' => '200000000009', 'legal_texts_confirmed' => true], $this->amra);
    app()->forgetScopedInstances();
    lookFrom('5000');
});

function lookPerson(string $role, string $name): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => $name]);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

function lookFrom(?string $amount): void
{
    app(Settings::class)->save('quotes', ['approval_from' => $amount], test()->amra, only: true);
    app()->forgetScopedInstances();
}

function lookClient(string $currency = 'BAM'): string
{
    return app(Companies::class)->create([
        'company' => ['name' => "Client {$currency}", 'kind' => 'customer', 'document_locale' => 'en', 'currency' => $currency, 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => $currency === 'BAM' ? ['tax_status' => 'domestic', 'country_code' => 'BA', 'vat_id' => null] : ['tax_status' => 'non_eu_business', 'country_code' => 'CH', 'vat_id' => null],
        'address' => ['line1' => 'Ulica 2', 'city' => 'Zenica', 'postal_code' => '72000', 'country_code' => 'BA'],
    ], test()->amra)->id;
}

/**
 * @param  list<array<string, mixed>>  $lines
 * @return array<string, mixed>
 */
function lookData(array $lines): array
{
    return ['title' => 'Web shop', 'valid_until' => '2027-03-31', 'discount_ppm' => 0, 'intro' => null, 'closing' => null, 'lines' => array_map(fn (array $l): array => [
        'id' => null, 'kind' => 'fixed', 'job_role_id' => null, 'description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_cost' => null, 'discount_ppm' => 0, 'rate_class' => 'standard', 'choice' => 'included', ...$l,
    ], $lines)];
}

function lookQuote(string $price, string $currency = 'BAM', ?User $by = null): Quote
{
    $by ??= test()->selma;
    $quote = app(Quotes::class)->create(lookClient($currency), 'Web shop', $by);
    app(Quotes::class)->save($quote, lookData([['unit_price' => $price]]), $by, false);

    return $quote->refresh();
}

/** @return array<string, mixed> */
function lookPage(Quote $quote, User $user): array
{
    $props = [];
    test()->flushSession()->actingAs($user)->get("/quotes/{$quote->id}")->assertOk()->assertInertia(function (AssertableInertia $page) use (&$props): void {
        $props = $page->toArray()['props'];
    });

    return $props;
}

function lookSend(Quote $quote, User $user)
{
    $seen = lookPage($quote, $user)['version']['seen'];

    return test()->post("/quotes/{$quote->id}/send", ['recipients' => ['client@example.test'], 'seen' => $seen]);
}

function lookAsk(Quote $quote, User $user): SecondLook
{
    $seen = lookPage($quote, $user)['version']['seen'];
    test()->post("/quotes/{$quote->id}/looks", ['seen' => $seen])->assertSessionHasNoErrors()->assertRedirect();

    return SecondLook::query()->where('record_id', $quote->id)->where('status', 'open')->sole();
}

function lookAnswer(SecondLook $look, User $user, bool $yes, ?string $reason = null)
{
    app()->forgetScopedInstances();

    return test()->flushSession()->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->actingAs($user)->post("/quotes/{$look->record_id}/looks/{$look->id}", ['approved' => $yes, 'reason' => $reason]);
}

it('lets a quote below the amount go out as before', function () {
    $quote = lookQuote('4999.99');
    expect(lookPage($quote, $this->selma)['looks'])->toEqual(['needed' => false, 'answers' => []]);
    lookSend($quote, $this->selma)->assertSessionHasNoErrors();
    expect($quote->latest()->status)->toBe('sent')->and(SecondLook::query()->count())->toBe(0);
});

it('changes nothing while no amount is set', function () {
    lookFrom(null);
    $quote = lookQuote('900000');
    expect(lookPage($quote, $this->selma)['looks'])->toEqual(['needed' => false, 'answers' => []]);
    $this->post("/quotes/{$quote->id}/looks", ['seen' => lookPage($quote, $this->selma)['version']['seen']])->assertSessionHasErrors('second_look');
    lookSend($quote, $this->selma)->assertSessionHasNoErrors();
    expect($quote->latest()->status)->toBe('sent')->and(SecondLook::query()->count())->toBe(0);
});

it('holds a quote from the amount on until somebody else says yes, and tells both', function () {
    $quote = lookQuote('5000');
    $page = lookPage($quote, $this->selma);
    expect($page['looks']['needed'])->toBeTrue()->and($page['version']['status'])->toBe('draft');
    lookSend($quote, $this->selma)->assertSessionHasErrors('second_look');
    expect($quote->latest()->status)->toBe('draft');

    $look = lookAsk($quote, $this->selma);
    // The one who asks is told nothing, and what was tried left no trace.
    Notification::assertSentTo([$this->amra, $this->tarik], SecondLookNotice::class);
    Notification::assertNotSentTo($this->selma, SecondLookNotice::class);
    expect($quote->latest()->status)->toBe('draft')->and($look->amount_minor)->toBe(500_000)->and(AuditEntry::query()->where('action', 'quotes.sent')->count())->toBe(0);
    lookSend($quote, $this->selma)->assertSessionHasErrors('second_look');

    lookAnswer($look, $this->amra, true)->assertSessionHasNoErrors();
    Notification::assertSentTo($this->selma, SecondLookNotice::class, fn (SecondLookNotice $n): bool => $n->message() === 'core:second_look.notice.approved');
    lookSend($quote, $this->selma)->assertSessionHasNoErrors();
    expect($quote->latest()->status)->toBe('sent')->and($look->refresh()->used_at)->not->toBeNull()
        ->and(AuditEntry::query()->whereIn('action', ['quotes.second_look_asked', 'quotes.second_look_given'])->count())->toBe(2);
});

it('needs the yes again when anything was changed after it', function (string $what) {
    $quote = lookQuote('6000');
    lookAnswer(lookAsk($quote, $this->selma), $this->amra, true)->assertSessionHasNoErrors();
    match ($what) {
        'price' => app(Quotes::class)->save($quote, lookData([['unit_price' => '6000.01']]), $this->selma, false),
        'text' => app(Quotes::class)->save($quote, [...lookData([['unit_price' => '6000']]), 'closing' => 'Paid in 90 days'], $this->selma, false),
        'day' => app(Quotes::class)->save($quote, [...lookData([['unit_price' => '6000']]), 'valid_until' => '2027-12-31'], $this->selma, false),
    };
    $page = lookPage($quote, $this->selma);
    expect($page['looks']['answers'][0]['current'])->toBeFalse();
    lookSend($quote, $this->selma)->assertSessionHasErrors('second_look');
    lookAsk($quote, $this->selma);
    expect($quote->latest()->status)->toBe('draft');
})->with(['price', 'text', 'day']);

it('refuses a yes for a draft that was changed since it was asked for', function () {
    $quote = lookQuote('6000');
    $look = lookAsk($quote, $this->selma);
    app(Quotes::class)->save($quote, lookData([['unit_price' => '60000']]), $this->selma, false);
    lookAnswer($look, $this->amra, true)->assertSessionHasErrors('second_look');
    expect($look->refresh()->status)->toBe('open');
});

it('lets nobody approve what they wrote, changed last or asked for', function () {
    $quote = lookQuote('6000', by: $this->tarik);
    app(Quotes::class)->save($quote, lookData([['unit_price' => '6100']]), $this->selma, false);
    // Tarik wrote it, Selma changed it last and asks.
    $look = lookAsk($quote, $this->selma);
    Notification::assertNotSentTo($this->tarik, SecondLookNotice::class);
    lookAnswer($look, $this->tarik, true)->assertSessionHasErrors('second_look');

    // Tarik changes it last, somebody else asks: still not Tarik.
    $other = lookQuote('7000');
    app(Quotes::class)->save($other, lookData([['unit_price' => '7100']]), $this->tarik, false);
    lookAnswer(lookAsk($other, $this->selma), $this->tarik, true)->assertSessionHasErrors('second_look');

    // Amra asks for what Selma wrote: Amra may not answer herself.
    $third = lookQuote('8000');
    lookAnswer(lookAsk($third, $this->amra), $this->amra, true)->assertSessionHasErrors('second_look');
    expect(SecondLook::query()->where('status', 'approved')->count())->toBe(0);
});

it('asks for the right to approve, and tells those without it nothing they could press', function () {
    $quote = lookQuote('6000', by: $this->tarik);
    $look = lookAsk($quote, $this->tarik);
    lookAnswer($look, $this->selma, true)->assertForbidden();
    expect(lookPage($quote, $this->selma)['looks']['answers'][0]['can_decide'])->toBeFalse()
        ->and(lookPage($quote, $this->amra)['looks']['answers'][0]['can_decide'])->toBeTrue()
        ->and(lookPage($quote, $this->tarik)['looks']['answers'][0]['can_decide'])->toBeFalse();
});

it('can be switched on only with two people who may approve', function () {
    lookFrom(null);
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['quotes.approve']);
    app()->forgetScopedInstances();
    $save = fn () => $this->flushSession()->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->actingAs($this->amra)->put('/admin/settings/quotes', ['valid_days' => 30, 'convert_prospect_on_accept' => true, 'approval_from' => '5000']);
    $save()->assertSessionHasErrors('approval_from');
    // Somebody who left does not count.
    lookPerson('admin', 'Lena')->forceFill(['deactivated_at' => now()])->save();
    app()->forgetScopedInstances();
    $save()->assertSessionHasErrors('approval_from');
    lookPerson('admin', 'Emir');
    $save()->assertSessionHasNoErrors();
    expect(app(Settings::class)->get('quotes.approval_from'))->toBe('5000');
});

it('needs the yes for a currency without a rate of the day, and counts with the rate where there is one', function () {
    $small = lookQuote('10', 'CHF');
    lookSend($small, $this->selma)->assertSessionHasErrors('second_look');
    ExchangeRate::query()->create(['from_currency' => 'CHF', 'to_currency' => 'BAM', 'rate' => '2', 'rate_date' => '2027-03-01', 'source' => 'manual', 'created_by' => $this->amra->id]);
    lookSend($small, $this->selma)->assertSessionHasNoErrors();
    lookSend(lookQuote('2500', 'CHF'), $this->selma)->assertSessionHasErrors('second_look');
    lookSend(lookQuote('2499.99', 'CHF'), $this->selma)->assertSessionHasNoErrors();
});

it('counts the most the customer could take: optional lines and the dearest alternative', function () {
    $quote = lookQuote('1000');
    $save = fn (array $lines) => app(Quotes::class)->save($quote, lookData($lines), $this->selma, false);
    $needs = fn (): bool => app(Quotes::class)->needsLook($quote->refresh(), $quote->latest());
    $save([['unit_price' => '3000'], ['unit_price' => '1999.99', 'choice' => 'optional']]);
    expect($needs())->toBeFalse();
    $save([['unit_price' => '3000'], ['unit_price' => '2000', 'choice' => 'optional']]);
    expect($needs())->toBeTrue();
    // The alternative takes the place of the line above it.
    $save([['unit_price' => '3000'], ['unit_price' => '4999.99', 'choice' => 'alternative'], ['unit_price' => '100', 'choice' => 'alternative']]);
    expect($needs())->toBeFalse();
    $save([['unit_price' => '3000'], ['unit_price' => '5000', 'choice' => 'alternative'], ['unit_price' => '100', 'choice' => 'alternative']]);
    expect($needs())->toBeTrue();
});

it('keeps the draft and the reason after a no, and asks for a reason', function () {
    $quote = lookQuote('6000');
    $look = lookAsk($quote, $this->selma);
    lookAnswer($look, $this->amra, false)->assertSessionHasErrors('reason');
    lookAnswer($look, $this->amra, false, 'The price is too low')->assertSessionHasNoErrors();
    lookSend($quote, $this->selma)->assertSessionHasErrors('second_look');
    $answers = lookPage($quote, $this->selma)['looks']['answers'];
    expect($quote->latest()->status)->toBe('draft')->and($answers[0]['status'])->toBe('refused')->and($answers[0]['reason'])->toBe('The price is too low')->and($answers[0]['decided_by'])->toBe('Amra')
        // Not readable for who holds only the database.
        ->and(DB::table('second_looks')->value('reason'))->not->toContain('price');
    lookAnswer($look, $this->tarik, true)->assertSessionHasErrors('second_look');
});

it('uses a yes for one version only', function () {
    $quote = lookQuote('6000');
    lookAnswer(lookAsk($quote, $this->selma), $this->amra, true);
    lookSend($quote, $this->selma)->assertSessionHasNoErrors();
    app(Quotes::class)->save($quote->refresh(), lookData([['unit_price' => '6000']]), $this->selma, false);
    lookSend($quote, $this->selma)->assertSessionHasErrors('second_look');
});

it('refuses in the API too, asks there, and lets no app decide', function () {
    $quote = lookQuote('6000');
    $token = fn (User $user, ?string $app = null): string => tap($user->createToken('t', ['quotes:read', 'quotes:write'], now()->addDay()), fn ($t) => $app === null ? null : ApiToken::query()->whereKey($t->accessToken->getKey())->update(['app_id' => $app]))->plainTextToken;
    app(RoleManager::class)->grant(Role::query()->where('key', 'project_lead')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    $call = function (User $user, string $method, string $path, array $data = [], ?string $app = null) use ($token) {
        auth()->forgetGuards();
        app()->forgetScopedInstances();

        return $this->withToken($token($user, $app))->json($method, "/api/v1/quotes/{$path}", $data);
    };
    $seen = $call($this->selma, 'GET', $quote->id)->assertOk()->json('seen');
    $call($this->selma, 'POST', "{$quote->id}/send", ['seen' => $seen])->assertStatus(422)->assertJsonValidationErrors('second_look');
    $id = $call($this->selma, 'POST', "{$quote->id}/looks", ['seen' => $seen])->assertOk()->json('looks.answers.0.id');
    $call($this->selma, 'POST', "{$quote->id}/looks/{$id}", ['approved' => true])->assertForbidden();
    $call($this->amra, 'POST', "{$quote->id}/looks/{$id}", ['approved' => true], '01JD8QA2H6W4C8E0G2J4L6N8Q0')->assertForbidden();
    expect(SecondLook::query()->sole()->status)->toBe('open');
    $call($this->amra, 'POST', "{$quote->id}/looks/{$id}", ['approved' => true])->assertOk()->assertJsonPath('looks.answers.0.status', 'approved');
    $call($this->selma, 'POST', "{$quote->id}/send", ['seen' => $seen])->assertOk()->assertJsonPath('status', 'sent');
});

it('leaves no way around it for whoever calls the domain without having seen it', function () {
    $quote = lookQuote('6000');
    expect(fn () => app(Quotes::class)->send($quote, [], $this->amra))->toThrow(SecondLookNeeded::class);
    expect($quote->refresh()->latest()->status)->toBe('draft');
});

it('asks nobody about a draft that was thrown away', function () {
    $quote = lookQuote('6000');
    $look = lookAsk($quote, $this->selma);
    app(Quotes::class)->discard($quote, $this->selma);
    expect($look->refresh()->status)->toBe('replaced');
});

it('knows no question of another company', function () {
    $quote = lookQuote('6000');
    $look = lookAsk($quote, $this->selma);
    $other = Tenant::factory()->create();
    app(TenantContext::class)->run($other, function () use ($look): void {
        expect(SecondLook::query()->find($look->id))->toBeNull();
    });
    // A question about one quote is none about another.
    $second = lookQuote('7000');
    $this->flushSession()->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->actingAs($this->amra)->post("/quotes/{$second->id}/looks/{$look->id}", ['approved' => true])->assertNotFound();
});

it('gives the new right once to who sees quotes as administrator or controller', function () {
    $role = Role::query()->where('key', 'controller')->firstOrFail();
    app(RoleManager::class)->revokePermissions($role, ['quotes.approve']);
    DB::table('tenant_upgrades')->where('step', 'quotes.approve')->delete();
    TenantModule::query()->where('module_key', 'quotes')->firstOrFail();
    $migration = require base_path('modules/Quotes/Database/Migrations/2027_02_01_130000_grant_quotes_approve.php');
    $migration->up();
    $holds = fn (): bool => DB::table('role_permissions')->where('role_id', $role->id)->where('permission_key', 'quotes.approve')->exists();
    expect($holds())->toBeTrue();
    app(RoleManager::class)->revokePermissions($role, ['quotes.approve']);
    $migration->up();
    expect($holds())->toBeFalse();
});

/** Whether an amount in minor units would need the yes today, with the rates of the company. */
function lookNeeds(int $minor, string $currency): bool
{
    return app(SecondLooks::class)->needs('quotes', $minor, $currency, fn (string $from, string $to) => app(CurrencyRates::class)->on($from, $to, now()->toDateString()));
}

function lookRate(string $from, string $to, string $rate, string $day = '2027-03-01'): void
{
    ExchangeRate::query()->create(['from_currency' => $from, 'to_currency' => $to, 'rate' => $rate, 'rate_date' => $day, 'source' => 'manual', 'created_by' => test()->amra->id]);
}

/** @return array<string, mixed> what the audit log keeps of the newest entry of this kind */
function lookLogged(string $action): array
{
    return AuditEntry::query()->where('action', $action)->orderByDesc('seq')->firstOrFail()->contextData();
}

it('keeps nothing longer than its column, which only some databases refuse', function () {
    $quote = lookQuote('6000');
    $look = lookAsk($quote, $this->selma);
    // char(64), string(64), string(16), char(3) and string(16) of the table.
    expect(strlen($look->mark))->toBe(64)->and(strlen($look->record_type))->toBeLessThanOrEqual(64)->and(strlen($look->action))->toBeLessThanOrEqual(16)
        ->and(strlen($look->currency))->toBe(3)->and(strlen($look->status))->toBeLessThanOrEqual(16);
});

it('leaves the evidence of each step in the audit log, with the yes at the quote that was sent', function () {
    $quote = lookQuote('3000', 'EUR');
    lookFrom('5867.49');
    $look = lookAsk($quote, $this->selma);
    $terms = ['look' => $look->id, 'version' => 1, 'mark' => $look->mark, 'limit' => '5867.49', 'rate' => '1.95583'];
    expect($look->version)->toBe(1)->and(lookLogged('quotes.second_look_asked'))->toMatchArray($terms);
    lookAnswer($look, $this->amra, false, 'Emir asked for a discount')->assertSessionHasNoErrors();
    expect(lookLogged('quotes.second_look_refused'))->toMatchArray($terms);

    $look = lookAsk($quote, $this->selma);
    lookAnswer($look, $this->tarik, true)->assertSessionHasNoErrors();
    $terms['look'] = $look->id;
    expect(lookLogged('quotes.second_look_given'))->toMatchArray($terms)->and(AuditEntry::query()->where('action', 'quotes.second_look_used')->count())->toBe(0);
    // Another amount since: the use says what counted then.
    lookFrom('5000');
    lookSend($quote, $this->selma)->assertSessionHasNoErrors();
    expect(lookLogged('quotes.second_look_used'))->toMatchArray([...$terms, 'limit' => '5000'])->and(lookLogged('quotes.sent')['look'])->toBe($look->id)
        // The reason stays where it can be forgotten.
        ->and(json_encode(AuditEntry::query()->get()->map(fn (AuditEntry $e): array => $e->contextData())))->not->toContain('discount');
});

it('says nothing of a yes where none was needed', function () {
    lookSend(lookQuote('100'), $this->selma)->assertSessionHasNoErrors();
    expect(lookLogged('quotes.sent'))->not->toHaveKey('look')->and(AuditEntry::query()->where('action', 'like', 'quotes.second_look%')->count())->toBe(0);
});

it('counts everybody who changed the quote as an author, not only the first and the last', function () {
    $quote = lookQuote('6000');
    app(Quotes::class)->save($quote, lookData([['unit_price' => '60000']]), $this->tarik, false);
    app(Quotes::class)->save($quote, [...lookData([['unit_price' => '60000']]), 'closing' => 'A typo less'], $this->selma, false);
    $look = lookAsk($quote, $this->selma);
    Notification::assertNotSentTo($this->tarik, SecondLookNotice::class);
    expect(lookPage($quote, $this->tarik)['looks']['answers'][0]['can_decide'])->toBeFalse();
    lookAnswer($look, $this->tarik, true)->assertSessionHasErrors('second_look');
    lookAnswer($look, $this->amra, true)->assertSessionHasNoErrors();
    lookSend($quote, $this->selma)->assertSessionHasNoErrors();
    // The next version starts from the same prices, so their author still does not approve them.
    app(Quotes::class)->save($quote->refresh(), lookData([['unit_price' => '60000']]), $this->selma, false);
    lookAnswer(lookAsk($quote, $this->selma), $this->tarik, true)->assertSessionHasErrors('second_look');
});

it('does not take who only read, mailed or answered for an author', function () {
    $quote = lookQuote('6000');
    test()->flushSession()->actingAs($this->tarik)->get("/quotes/{$quote->id}/pdf");
    lookAnswer(lookAsk($quote, $this->selma), $this->tarik, false, 'Too low')->assertSessionHasNoErrors();
    // Tarik said no, and may say yes to the changed one.
    app(Quotes::class)->save($quote, lookData([['unit_price' => '7000']]), $this->selma, false);
    lookAnswer(lookAsk($quote, $this->selma), $this->tarik, true)->assertSessionHasNoErrors();
});

it('compares what the document prints: rounded to the currency of the company', function (string $limit, int $minor, string $currency, bool $needs) {
    lookFrom($limit);
    lookRate('BAM', 'USD', '0.55');
    lookRate('JPY', 'BAM', '0.012');
    lookRate('KWD', 'BAM', '5.5');
    expect(lookNeeds($minor, $currency))->toBe($needs);
})->with([
    '999.9963 prints as 1,000.00' => ['1000', 51_129, 'EUR', true],
    '1,000.02' => ['1000', 51_130, 'EUR', true],
    '999.98' => ['1000', 51_128, 'EUR', false],
    '4,999.98' => ['5000', 255_645, 'EUR', false],
    '5,000.00' => ['5000', 255_646, 'EUR', true],
    'only the other direction is stored' => ['5000', 275_000, 'USD', true],
    'a cent less' => ['5000', 274_999, 'USD', false],
    'no digits' => ['1000', 100_000, 'JPY', true],
    'three digits' => ['5500', 1_000_000, 'KWD', true],
    'a fil less rounds down' => ['5500', 999_999, 'KWD', false],
]);

it('compares three digits in a company that counts with them', function () {
    $this->tenant->update(['base_currency' => 'KWD']);
    app(TenantContext::class)->set($this->tenant->refresh());
    lookFrom('1000');
    expect(lookNeeds(1_000_000, 'KWD'))->toBeTrue()->and(lookNeeds(999_999, 'KWD'))->toBeFalse();
});

it('takes a rate of the last 31 days, and none that is older', function () {
    lookRate('CHF', 'BAM', '2', '2027-01-29');
    expect(lookNeeds(1_000, 'CHF'))->toBeFalse();
    $this->travelTo('2027-03-02 09:00:00');
    expect(lookNeeds(1_000, 'CHF'))->toBeTrue();
});

it('counts a discount on the whole quote before it compares', function () {
    $quote = lookQuote('3000');
    app(Quotes::class)->save($quote, [...lookData([['unit_price' => '3000'], ['unit_price' => '2000', 'choice' => 'optional']]), 'discount_ppm' => 100_000], $this->selma, false);
    expect(app(Quotes::class)->needsLook($quote->refresh(), $quote->latest()))->toBeFalse();
    lookFrom('4500');
    expect(app(Quotes::class)->needsLook($quote, $quote->latest()))->toBeTrue();
});

it('asks by the amount and the rate of the day it is sent, not of the day of the yes', function () {
    lookRate('CHF', 'BAM', '2');
    $quote = lookQuote('3000', 'CHF');
    lookAnswer(lookAsk($quote, $this->selma), $this->amra, true)->assertSessionHasNoErrors();
    // A yes is for the document: another rate or a lower amount does not end it.
    lookRate('CHF', 'BAM', '3', '2027-03-02');
    $this->travelTo('2027-03-02 09:00:00');
    lookFrom('1000');
    $small = lookQuote('400', 'CHF');
    lookSend($small, $this->selma)->assertSessionHasErrors('second_look');
    // The day stands in the quote through its tax only, so the yes still holds.
    lookSend($quote, $this->selma)->assertSessionHasNoErrors();
    // Above the new amount nobody has to answer any more, and the question is closed.
    $look = lookAsk($small, $this->selma);
    lookFrom('90000');
    lookSend($small, $this->selma)->assertSessionHasNoErrors();
    expect($look->refresh()->status)->toBe('replaced')->and($small->latest()->status)->toBe('sent');
});

it('needs a new yes when a file, the look or the address of the client changed', function (string $what) {
    $quote = lookQuote('6000');
    lookAnswer(lookAsk($quote, $this->selma), $this->amra, true)->assertSessionHasNoErrors();
    match ($what) {
        'file' => app(QuoteFiles::class)->add($quote, UploadedFile::fake()->createWithContent('plan.txt', 'A synthetic plan'), $this->selma),
        'bank' => app(Settings::class)->save('invoices', ['iban' => 'BA391290079401028494', 'bank' => 'Demo bank'], $this->amra, only: true),
        'address' => Address::query()->where('owner_id', $quote->company_id)->update(['line1' => 'Ulica 99']),
    };
    app()->forgetScopedInstances();
    lookSend($quote, $this->selma)->assertSessionHasErrors('second_look');
})->with(['file', 'bank', 'address']);
