<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\DataReset\DataAreas;
use App\Doctor\Finding;
use App\I18n\TenantLanguages;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Bank\Domain\CashBook;
use Modules\Bank\Domain\CashEntry;
use Modules\Bank\Domain\CashFindings;
use Modules\Bank\Domain\CashMonth;
use Symfony\Component\Console\Output\BufferedOutput;

/*
 * S-1733: the cash book. Entries are only added, the balance is never below zero, numbers have no gap
 * and a month that is sealed stays as it was. Synthetic data only.
 */

beforeEach(function () {
    $this->travelTo('2026-12-23 12:00:00');
    $this->withoutVite();
    $this->tenant->update(['base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('bank');
    $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->admin, Role::query()->where('key', 'admin')->firstOrFail());
    app()->forgetScopedInstances();
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
});

function cashEnter(string $day, int $minor, string $text = 'Synthetic entry'): CashEntry
{
    return app(CashBook::class)->enter(['day' => $day, 'amount_minor' => $minor, 'description' => $text, 'reference' => null], test()->admin);
}

/** @param array<string, mixed>|null $new */
function cashCorrect(CashEntry $entry, ?array $new = null): void
{
    app(CashBook::class)->correct($entry->id, 'Typed wrong', $new, test()->admin);
}

/** @return array{day: string, amount_minor: int, description: string, reference: string|null} */
function cashNew(string $day, int $minor): array
{
    return ['day' => $day, 'amount_minor' => $minor, 'description' => 'Right entry', 'reference' => null];
}

/** The reason of the refusal as the field that carries it, or "none". */
function cashRefused(Closure $do): string
{
    try {
        $do();
    } catch (ValidationException $e) {
        return (string) array_key_first($e->errors());
    }

    return 'none';
}

/** @return list<int> the balance after each entry of a month */
function cashBalances(string $month): array
{
    return array_column(app(CashBook::class)->month($month)['entries'], 'balance_minor');
}

function cashSeal(string $month): CashMonth
{
    return app(CashBook::class)->seal($month, test()->admin);
}

it('records cash in and out with the balance after each entry and numbers without a gap', function () {
    cashEnter('2026-12-01', 10000);
    cashEnter('2026-12-02', -2550);
    cashEnter('2026-12-02', 1);

    $report = app(CashBook::class)->month('2026-12');
    expect($report)->toMatchArray(['month' => '2026-12', 'currency' => 'EUR', 'opening_minor' => 0, 'closing_minor' => 7451, 'sealed' => false])
        ->and(cashBalances('2026-12'))->toBe([10000, 7450, 7451])
        ->and(array_column($report['entries'], 'number'))->toBe(['CB-2026-0001', 'CB-2026-0002', 'CB-2026-0003'])
        ->and(app(CashBook::class)->balance())->toBe(7451);
});

it('never lets the balance go below zero, and a refused entry takes no number', function () {
    cashEnter('2026-12-01', 1000);

    expect(cashRefused(fn () => cashEnter('2026-12-02', -1001)))->toBe('amount')
        ->and(CashEntry::query()->count())->toBe(1);
    expect(cashEnter('2026-12-02', -1000)->number)->toBe('CB-2026-0002')
        ->and(app(CashBook::class)->balance())->toBe(0);
});

it('refuses an entry dated back when a later balance would go below zero', function () {
    cashEnter('2026-12-01', 1000);
    cashEnter('2026-12-10', -800);
    cashEnter('2026-12-20', 5000);

    // The end is positive, but on 10.12. only 200 were in the box.
    expect(cashRefused(fn () => cashEnter('2026-12-05', -300)))->toBe('amount');
    expect(cashRefused(fn () => cashEnter('2026-11-30', -1)))->toBe('amount');
    cashEnter('2026-12-05', -200);
    expect(cashBalances('2026-12'))->toBe([1000, 800, 0, 5000]);
});

it('refuses a day in the future by the calendar of the company', function () {
    // 23:30 UTC is already the next day in Berlin.
    $this->travelTo('2026-12-23 23:30:00');

    expect(cashRefused(fn () => cashEnter('2026-12-25', 100)))->toBe('day')
        ->and(cashEnter('2026-12-24', 100)->day->toDateString())->toBe('2026-12-24')
        ->and(cashRefused(fn () => cashEnter('1999-12-31', 100)))->toBe('day')
        ->and(cashRefused(fn () => cashEnter('2026-02-30', 100)))->toBe('day');
});

it('refuses no amount and an amount beyond the limit', function () {
    expect(cashRefused(fn () => cashEnter('2026-12-01', 0)))->toBe('amount')
        ->and(cashRefused(fn () => cashEnter('2026-12-01', CashBook::MAX_MINOR + 1)))->toBe('amount')
        ->and(cashRefused(fn () => cashEnter('2026-12-01', PHP_INT_MIN)))->toBe('amount')
        ->and(CashEntry::query()->count())->toBe(0);
});

it('starts the numbers of a new year at one', function () {
    $this->travelTo('2026-12-31 10:00:00');
    cashEnter('2026-12-31', 100);
    $this->travelTo('2027-01-02 10:00:00');

    expect(cashEnter('2027-01-02', 100)->number)->toBe('CB-2027-0001')
        ->and(cashEnter('2027-01-02', 100)->number)->toBe('CB-2027-0002');
});

it('keeps the cash book of another company apart', function () {
    cashEnter('2026-12-01', 1000);
    $other = Tenant::factory()->create(['base_currency' => 'EUR']);

    app(TenantContext::class)->run($other, function (): void {
        expect(app(CashBook::class)->balance())->toBe(0)
            ->and(app(CashBook::class)->month('2026-12')['entries'])->toBe([])
            ->and(CashEntry::query()->count())->toBe(0);
    });
});

it('corrects by a reversing entry and a new entry, and the first one stays as it was', function () {
    $wrong = cashEnter('2026-12-01', 5000, 'Sale');
    cashCorrect($wrong, cashNew('2026-12-01', 500));

    $entries = app(CashBook::class)->month('2026-12')['entries'];
    expect($entries)->toHaveCount(3)
        ->and(array_column($entries, 'amount_minor'))->toBe([5000, 500, -5000])
        ->and($entries[2])->toMatchArray(['reverses' => 'CB-2026-0001', 'day' => '2026-12-01', 'reason' => 'Typed wrong', 'description' => 'Sale'])
        ->and(app(CashBook::class)->balance())->toBe(500)
        ->and($wrong->refresh()->amount_minor)->toBe(5000);

    // Once only, and a reversal is not reversed again.
    expect(cashRefused(fn () => cashCorrect($wrong)))->toBe('entry')
        ->and(cashRefused(fn () => cashCorrect(CashEntry::query()->whereNotNull('reverses_id')->sole())))->toBe('entry')
        ->and(CashEntry::query()->count())->toBe(3);
});

it('records the money of a correction that comes in first, so the balance does not dip in between', function () {
    $in = cashEnter('2026-12-01', 10000);
    cashEnter('2026-12-01', -500);
    // Both on that day: the right 1,000 is written before the wrong 10,000 is taken out.
    cashCorrect($in, cashNew('2026-12-01', 1000));
    expect(cashBalances('2026-12'))->toBe([10000, 9500, 10500, 500]);

    $out = cashEnter('2026-12-02', -500);
    cashCorrect($out, cashNew('2026-12-02', -400));
    expect(app(CashBook::class)->balance())->toBe(100);
});

it('takes a correction back entirely when the balance would go below zero', function () {
    $in = cashEnter('2026-12-01', 1000);
    cashEnter('2026-12-05', -900);

    expect(cashRefused(fn () => cashCorrect($in, cashNew('2026-12-01', 100))))->toBe('amount')
        ->and(cashRefused(fn () => cashCorrect($in)))->toBe('amount')
        ->and(cashRefused(fn () => cashCorrect($in, cashNew('2027-01-01', 2000))))->toBe('day')
        ->and(CashEntry::query()->count())->toBe(2);
    expect(cashEnter('2026-12-06', 1)->number)->toBe('CB-2026-0003');
});

it('can reverse an entry without a new one', function () {
    $twice = cashEnter('2026-12-01', 1000);
    cashCorrect($twice);

    expect(app(CashBook::class)->balance())->toBe(0)->and(CashEntry::query()->count())->toBe(2);
});

it('never changes or deletes an entry or a sealed month', function () {
    $entry = cashEnter('2026-11-01', 1000);
    $month = cashSeal('2026-11');

    expect(fn () => $entry->update(['amount_minor' => 1]))->toThrow(LogicException::class)
        ->and(fn () => $entry->delete())->toThrow(LogicException::class)
        ->and(fn () => $month->update(['closing_minor' => 1]))->toThrow(LogicException::class)
        ->and(fn () => $month->delete())->toThrow(LogicException::class);
});

it('seals a month with its opening balance, entries and closing balance and a hash of them', function () {
    cashEnter('2026-10-15', 10000);
    cashSeal('2026-10');
    cashEnter('2026-11-02', -2500, 'Paper');
    $month = cashSeal('2026-11');

    expect($month->only(['period', 'opening_minor', 'closing_minor', 'currency', 'entry_count']))->toBe(['period' => '2026-11', 'opening_minor' => 10000, 'closing_minor' => 7500, 'currency' => 'EUR', 'entry_count' => 1])
        ->and($month->content_hash)->toBe(hash('sha256', $month->content));
    $content = json_decode($month->content, true);
    expect($content['entries'][0])->toMatchArray(['number' => 'CB-2026-0002', 'day' => '2026-11-02', 'amount_minor' => -2500, 'balance_minor' => 7500, 'description' => 'Paper'])
        ->and(app(CashBook::class)->month('2026-11'))->toMatchArray(['sealed' => true, 'hash' => $month->content_hash, 'closing_minor' => 7500]);
});

it('takes no entry dated into a sealed month or before it', function () {
    cashEnter('2026-10-15', 10000);
    cashSeal('2026-10');

    expect(cashRefused(fn () => cashEnter('2026-10-31', 100)))->toBe('day')
        ->and(cashRefused(fn () => cashEnter('2026-09-01', 100)))->toBe('day')
        ->and(cashEnter('2026-11-01', 100)->number)->toBe('CB-2026-0002');
});

it('seals only an ended month, once, and the months in their order', function () {
    cashEnter('2026-10-15', 10000);
    cashEnter('2026-11-15', 100);

    expect(cashRefused(fn () => cashSeal('2026-12')))->toBe('month')
        ->and(cashRefused(fn () => cashSeal('2027-01')))->toBe('month')
        ->and(cashRefused(fn () => cashSeal('2026-13')))->toBe('month')
        // October has entries and is open: November can not be closed over it.
        ->and(cashRefused(fn () => cashSeal('2026-11')))->toBe('month');
    cashSeal('2026-10');
    cashSeal('2026-11');
    expect(cashRefused(fn () => cashSeal('2026-11')))->toBe('month')->and(CashMonth::query()->count())->toBe(2);
});

it('seals the twenty-ninth of February with its month', function () {
    $this->travelTo('2028-02-29 10:00:00');
    cashEnter('2028-02-29', 100);
    expect(cashRefused(fn () => cashSeal('2028-02')))->toBe('month');
    $this->travelTo('2028-03-01 10:00:00');

    expect(cashSeal('2028-02')->closing_minor)->toBe(100)
        ->and(cashRefused(fn () => cashEnter('2028-02-29', 100)))->toBe('day');
});

it('dates the reversal of an entry of a sealed month on the day of the correction and leaves the report as it is', function () {
    $wrong = cashEnter('2026-11-10', 1000);
    $hash = cashSeal('2026-11')->content_hash;

    expect(cashRefused(fn () => cashCorrect($wrong, cashNew('2026-11-10', 100))))->toBe('day');
    cashCorrect($wrong, cashNew('2026-12-23', 100));

    $december = app(CashBook::class)->month('2026-12');
    expect($december['opening_minor'])->toBe(1000)->and($december['closing_minor'])->toBe(100)
        ->and(array_column($december['entries'], 'day'))->toBe(['2026-12-23', '2026-12-23'])
        ->and(app(CashBook::class)->month('2026-11'))->toMatchArray(['hash' => $hash, 'closing_minor' => 1000]);
});

it('keeps the currency the book was started in', function () {
    cashEnter('2026-12-01', 1000);
    $this->tenant->update(['base_currency' => 'BAM']);
    app()->forgetScopedInstances();

    expect(cashEnter('2026-12-02', 100)->currency)->toBe('EUR')->and(app(CashBook::class)->currency())->toBe('EUR');
});

it('enters, corrects and seals on the page, with amounts as a person types them', function () {
    $this->actingAs($this->admin)->post('/bank/cash/entries', ['day' => '2026-11-03', 'flow' => 'in', 'amount' => '1234,56', 'description' => 'Sale', 'document_no' => 'R-1'])->assertRedirect('/bank/cash?month=2026-11')->assertSessionHasNoErrors();
    $this->post('/bank/cash/entries', ['day' => '2026-11-04', 'flow' => 'out', 'amount' => '4.5', 'description' => 'Stamps'])->assertSessionHasNoErrors();
    expect(app(CashBook::class)->balance())->toBe(123006);

    foreach (['-5', '1.234,56', '1,005', 'abc', '0'] as $amount) {
        $this->post('/bank/cash/entries', ['day' => '2026-11-04', 'flow' => 'in', 'amount' => $amount, 'description' => 'x'])->assertSessionHasErrors('amount');
    }
    $this->post('/bank/cash/entries', ['day' => '2027-01-01', 'flow' => 'in', 'amount' => '1', 'description' => 'x'])->assertSessionHasErrors('day');
    $this->post('/bank/cash/entries', ['day' => '2026-11-04', 'flow' => 'in', 'amount' => '1', 'description' => ''])->assertSessionHasErrors('description');

    $stamps = CashEntry::query()->where('description', 'Stamps')->sole();
    $this->post("/bank/cash/entries/{$stamps->id}/correct", ['reason' => ''])->assertSessionHasErrors('reason');
    $this->post("/bank/cash/entries/{$stamps->id}/correct", ['reason' => 'Wrong amount', 'with_new' => true, 'day' => '2026-11-04', 'flow' => 'out', 'amount' => '5', 'description' => 'Stamps'])->assertSessionHasNoErrors();
    expect(app(CashBook::class)->balance())->toBe(122956);

    $props = $this->get('/bank/cash?month=2026-11')->assertOk()->inertiaProps();
    expect($props['report']['closing_minor'])->toBe(122956)
        ->and($props['balance'])->toBe(122956)
        ->and($props['months'])->toBe(['2026-12', '2026-11'])
        ->and($props['can'])->toBe(['write' => true, 'seal' => true])
        ->and(collect($props['report']['entries'])->firstWhere('description', 'Sale')['correctable'])->toBeTrue()
        ->and(collect($props['report']['entries'])->where('description', 'Stamps')->pluck('correctable')->all())->toBe([false, false, true]);

    $this->post('/bank/cash/seal', ['month' => '2026-11'])->assertSessionHasNoErrors();
    expect($this->get('/bank/cash?month=2026-11')->inertiaProps('report.sealed'))->toBeTrue()
        ->and($this->get('/bank/cash?month=2026-11')->inertiaProps('can.seal'))->toBeFalse();
    $this->get('/bank/cash?month=nonsense')->assertSessionHasErrors('month');
});

it('exports a month as CSV without formulas and as PDF, both from the sealed content once sealed', function () {
    cashEnter('2026-10-01', 1000);
    cashSeal('2026-10');
    cashEnter('2026-11-02', 2000, '=HYPERLINK("x")');
    cashEnter('2026-11-03', -550, 'Paper');

    $csv = $this->actingAs($this->admin)->get('/bank/cash/export?month=2026-11&format=csv')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->assertHeader('X-Robots-Tag');
    expect($csv->headers->get('Content-Disposition'))->toContain('cash-book-2026-11.csv')
        ->and($csv->getContent())->toContain('"\'=HYPERLINK(""x"")"', '"5.50"', '"24.50"', '"10.00"', 'CB-2026-0003')
        ->and($csv->getContent())->not->toContain('"-5.50"');

    $pdf = $this->get('/bank/cash/export?month=2026-10&format=pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($pdf->getContent())->toStartWith('%PDF');
    $this->get('/bank/cash/export?month=2026-11&format=xlsx')->assertSessionHasErrors('format');

    $exports = AuditEntry::query()->where('action', 'bank.cash_exported')->get();
    expect($exports)->toHaveCount(2);
});

it('refuses a sealed month whose stored content no longer fits its hash', function () {
    cashEnter('2026-11-01', 1000);
    $month = cashSeal('2026-11');
    // Changed past the program, as somebody with the database could.
    DB::table('cash_months')->where('id', $month->id)->update(['content' => str_replace('1000', '9000', $month->content)]);

    $this->actingAs($this->admin)->get('/bank/cash/export?month=2026-11&format=csv')->assertStatus(409);
});

it('notes who entered, corrected and sealed, with ids and amounts only', function () {
    $entry = cashEnter('2026-11-01', 1000, 'Secret Person GmbH');
    cashCorrect($entry, cashNew('2026-11-01', 100));
    cashSeal('2026-11');

    $log = AuditEntry::query()->where('action', 'like', 'bank.cash%')->orderBy('seq')->get();
    expect($log->pluck('action')->all())->toBe(['bank.cash_entered', 'bank.cash_corrected', 'bank.cash_sealed'])
        ->and($log->pluck('context')->implode(' '))->not->toContain('Secret Person', 'Typed wrong', 'Right entry')
        ->and($log[1]->subject_id)->toBe($entry->id)
        ->and((string) $log[1]->context)->toContain('"amount_minor":1000', '"replacement_amount_minor":100');
});

it('shows the cash book only with the right to see the bank and lets only the right to write it change it', function () {
    $entry = cashEnter('2026-11-01', 1000);
    $employee = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($employee, Role::query()->where('key', 'employee')->firstOrFail());
    $reader = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    $role = Role::query()->create(['key' => 'reader', 'name_string' => 'core:roles.employee', 'is_system' => false, 'is_portal' => false, 'requires_two_factor' => false]);
    app(RoleManager::class)->grant($role, ['bank.view']);
    app(RoleManager::class)->assign($reader, $role);
    app()->forgetScopedInstances();

    $this->actingAs($employee)->get('/bank/cash')->assertForbidden();
    $this->get('/bank/cash/export?month=2026-11&format=csv')->assertForbidden();

    app('auth')->forgetGuards();
    $this->actingAs($reader)->get('/bank/cash')->assertOk();
    $this->post('/bank/cash/entries', ['day' => '2026-11-03', 'flow' => 'in', 'amount' => '1', 'description' => 'x'])->assertForbidden();
    $this->post("/bank/cash/entries/{$entry->id}/correct", ['reason' => 'x'])->assertForbidden();
    $this->post('/bank/cash/seal', ['month' => '2026-11'])->assertForbidden();
    expect(CashEntry::query()->count())->toBe(1)->and(CashMonth::query()->count())->toBe(0)
        ->and($this->get('/bank/cash?month=2026-11')->inertiaProps('can'))->toBe(['write' => false, 'seal' => false]);
});

it('gives the right to write the cash book to administrators and controllers', function () {
    $holders = DB::table('role_permissions')->join('roles', 'roles.id', '=', 'role_permissions.role_id')
        ->where('roles.tenant_id', $this->tenant->id)->where('permission_key', 'bank.cash.write')->orderBy('roles.key')->pluck('roles.key')->all();

    expect($holders)->toBe(['admin', 'controller']);
});

it('gives the roles a company made itself no right of the bank when the module is switched on', function () {
    // A company that sees the bank for the first time, as after an update (S-1727).
    $tenant = Tenant::factory()->create();
    app(TenantContext::class)->run($tenant, function (): void {
        $own = Role::factory()->create(['key' => 'own-finance']);

        app(TenantModules::class)->enable('bank');

        expect($own->refresh()->permissionKeys())->toBe([])
            ->and(Role::query()->where('key', 'controller')->sole()->permissionKeys())->toContain('bank.view');
    });
});

it('counts cash entries as records the law keeps before a data reset', function () {
    cashEnter('2026-12-01', 1000);

    $preview = app(DataAreas::class)->preview([], [], $this->admin);
    expect(collect($preview['areas'])->firstWhere('key', 'bank'))->toMatchArray(['reason' => 'legal', 'rows' => 1]);
});

it('works over the API with integer minor units and the bank scopes', function () {
    $api = function (array $scopes): mixed {
        $secret = app(ApiTokens::class)->create($this->admin, 't', $scopes, 30)['secret'];
        app('auth')->forgetGuards();

        return $this->withToken($secret);
    };

    $api(['bank:read'])->postJson('/api/v1/bank/cash/entries', ['day' => '2026-11-03', 'amount_minor' => 1000, 'description' => 'Sale'])->assertForbidden();
    $id = $api(['bank:write'])->postJson('/api/v1/bank/cash/entries', ['day' => '2026-11-03', 'amount_minor' => 1000, 'description' => 'Sale'])->assertCreated()->assertJsonPath('number', 'CB-2026-0001')->json('id');
    $api(['bank:write'])->postJson('/api/v1/bank/cash/entries', ['day' => '2026-11-03', 'amount_minor' => 10.5, 'description' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('amount_minor');
    $api(['bank:write'])->postJson('/api/v1/bank/cash/entries', ['day' => '2026-11-03', 'amount_minor' => -2000, 'description' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('amount');
    $api(['bank:write'])->postJson("/api/v1/bank/cash/entries/{$id}/correct", ['reason' => 'Wrong', 'with_new' => true, 'day' => '2026-11-03', 'amount_minor' => 900, 'description' => 'Sale'])->assertOk()->assertJsonPath('done', true);
    $api(['bank:write'])->postJson('/api/v1/bank/cash/seal', ['month' => '2026-11'])->assertOk()->assertJsonPath('done', true);
    $api(['bank:read'])->getJson('/api/v1/bank/cash?month=2026-11')->assertOk()->assertJsonPath('data.closing_minor', 900)->assertJsonPath('data.sealed', true)->assertJsonCount(3, 'data.entries');
    $api(['bank:read'])->get('/api/v1/bank/cash/export?month=2026-11&format=csv')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    $api(['crm:read'])->getJson('/api/v1/bank/cash')->assertForbidden();
});

it('corrects the day of a payment out that was entered too late, without a false shortage', function () {
    cashEnter('2026-11-01', 50000);
    $paid = cashEnter('2026-11-10', -50000);

    // It was really paid on the 5th: the money comes back on the 10th before anything else of that day.
    cashCorrect($paid, cashNew('2026-11-05', -50000));

    expect(array_values(cashBalances('2026-11')))->toBe([50000, 0, 50000, 0]);
});

it('refuses a month that no database can hold', function () {
    $this->actingAs($this->admin)->get('/bank/cash?month=0000-01')->assertSessionHasErrors('month');
});

it('keeps the order as recorded on a day without a shortage, so a reversal stands below its entry', function () {
    cashEnter('2026-11-01', 50000);
    $paid = cashEnter('2026-11-10', -3000);
    cashCorrect($paid, cashNew('2026-11-10', -4000));

    expect(array_values(cashBalances('2026-11')))->toBe([50000, 47000, 50000, 46000]);
});

/** The nightly check of the cash book (BL-167): its exit and what it says. */
function cashCheck(): array
{
    $out = new BufferedOutput;

    return [Artisan::call('projektrack:cash:check', [], $out), $out->fetch()];
}

it('finds nothing in a book kept through the program, and tells the doctor (BL-167)', function () {
    cashEnter('2026-11-03', 10000);
    cashCorrect(cashEnter('2026-11-04', -500), cashNew('2026-11-04', -600));
    cashSeal('2026-11');
    cashEnter('2026-12-01', 100);
    expect(app(CashFindings::class)->findings())->toBe([]);

    expect(cashCheck()[0])->toBe(0)
        ->and(array_map(fn (Finding $f): array => [$f->check, $f->ok], app(CashFindings::class)->findings()))->toBe([['cash_book', true]]);
});

it('raises an alarm for an entry removed in the database (BL-167)', function () {
    cashEnter('2026-12-01', 10000);
    $gone = cashEnter('2026-12-02', -500);
    cashEnter('2026-12-03', 100);
    DB::table('cash_entries')->where('id', $gone->id)->delete();

    [$exit, $said] = cashCheck();

    expect($exit)->toBe(1)->and($said)->toContain(__('bank:check.gap', ['tenant' => $this->tenant->slug, 'number' => '2026 2']))
        ->and(app(CashFindings::class)->findings()[0]->ok)->toBeFalse();
});

it('raises an alarm for a sealed month that changed or is gone (BL-167)', function (string $how) {
    $entry = cashEnter('2026-11-03', 10000);
    cashSeal('2026-11');
    match ($how) {
        'amount' => DB::table('cash_entries')->where('id', $entry->id)->update(['amount_minor' => 9000]),
        'content' => DB::table('cash_months')->update(['content' => '{}']),
        'month' => DB::table('cash_months')->delete(),
        'currency' => DB::table('cash_entries')->where('id', $entry->id)->update(['currency' => 'BAM']),
    };

    [$exit, $said] = cashCheck();

    expect($exit)->toBe(1)->and($said)->toContain(__('bank:check.seal', ['tenant' => $this->tenant->slug, 'number' => '2026-11']));
})->with(['amount', 'content', 'month', 'currency']);

it('raises an alarm when the number series of a year is gone (BL-167)', function () {
    cashEnter('2026-12-01', 10000);
    DB::table('number_sequences')->where('document_type', 'cash_entry')->delete();

    [$exit, $said] = cashCheck();

    expect($exit)->toBe(1)->and($said)->toContain(__('bank:check.beyond', ['tenant' => $this->tenant->slug, 'number' => '2026 1']));
});

// The reversal of a sealed entry is of today: the right entry dated earlier would count beside the
// wrong one until today, and money could be taken out that is not in the box.
it('dates the right entry of a sealed one like its reversal, never earlier (S-1733, review)', function () {
    $entry = cashEnter('2026-11-10', 1000);
    cashSeal('2026-11');

    expect(cashRefused(fn () => cashCorrect($entry, cashNew('2026-12-01', 100))))->toBe('day')
        ->and(app(CashBook::class)->balance())->toBe(1000);

    cashCorrect($entry, cashNew('2026-12-23', 100));
    expect(app(CashBook::class)->balance())->toBe(100);
});

it('writes the cash book and the export for the accountant in a language somebody has read (S-1773, review)', function () {
    app(TenantLanguages::class)->setActive('fr', true, $this->admin);
    $this->admin->update(['locale' => 'fr']);
    cashEnter('2026-11-02', 2000);
    app()->forgetScopedInstances();
    $head = fn (string $id, string $locale): string => (string) __($id, [], $locale);
    $own = app(TenantLanguages::class)->official();

    expect($this->actingAs($this->admin)->get('/bank/cash/export?month=2026-11&format=csv')->assertOk()->getContent())->toContain($head('bank:cash.col.description', $own));
    app(TenantModules::class)->enable('invoices');
    expect($this->get('/invoices/accounting/export?format=csv')->assertOk()->getContent())->toContain($head('invoices:accounting.column.customer_number', $own))->not->toContain($head('invoices:accounting.column.customer_number', 'fr'));
});
