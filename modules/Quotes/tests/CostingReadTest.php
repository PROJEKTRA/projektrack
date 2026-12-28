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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Crm\Domain\Companies;
use Modules\Quotes\Domain\Quote;
use Modules\Quotes\Domain\QuoteLine;
use Modules\Rates\Domain\JobRole;
use Modules\Rates\Domain\Rates;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/*
 * S-1849: the changed prices of a costing sheet come back into the quote.
 */
beforeEach(function () {
    config(['queue.default' => 'sync']);
    $this->travelTo('2026-11-05 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('quotes');
    $this->admin = csUser('admin');
    app()->forgetScopedInstances();
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], $this->admin);
    $company = app(Companies::class)->create([
        'company' => ['name' => 'Customer One', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '1000', 'country_code' => 'DE'],
    ], $this->admin);
    $this->actingAs($this->admin);
    $this->post('/quotes', ['company_id' => $company->id, 'title' => 'Rollout'])->assertSessionHasNoErrors();
    $this->quote = Quote::query()->firstOrFail();
    csSave([csLine('Setup', '1', '500', '300'), csLine('Training', '2.5', '80', '50', ['discount' => '10']), csLine('Travel', '3', '20', null)], ['discount' => '3']);
});

function csUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

/**
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function csLine(string $description, string $quantity, string $price, ?string $cost, array $with = []): array
{
    return [...['id' => null, 'kind' => 'fixed', 'job_role_id' => null, 'description' => $description, 'quantity' => $quantity, 'unit' => 'piece', 'unit_price' => $price, 'unit_cost' => $cost, 'discount' => '0', 'rate_class' => 'standard', 'choice' => 'included'], ...$with];
}

/**
 * @param  list<array<string, mixed>>  $lines
 * @param  array<string, mixed>  $with
 */
function csSave(array $lines, array $with = []): void
{
    test()->put('/quotes/'.test()->quote->id, [...['title' => 'Rollout', 'valid_until' => '2026-12-05', 'discount' => '0', 'intro' => 'Hello', 'closing' => '', 'lines' => $lines], ...$with])->assertSessionHasNoErrors();
}

/** The lines as the form has them, each with the changes given by position. */
function csLines(array $changes = []): array
{
    return test()->quote->refresh()->latest()->lines()->get()->map(fn (QuoteLine $l): array => [
        ...$l->only(['id', 'kind', 'job_role_id', 'description', 'quantity', 'unit', 'unit_price', 'unit_cost', 'rate_class', 'choice']), 'discount' => (string) ($l->discount_ppm / 10_000), ...($changes[$l->position] ?? []),
    ])->all();
}

/** The sheet as it comes from the program, changed in a spreadsheet. */
function csSheet(?Closure $change = null): string
{
    $file = (string) tempnam(sys_get_temp_dir(), 'costing');
    file_put_contents($file, (string) test()->get('/quotes/'.test()->quote->id.'/costing')->assertOk()->getContent());
    try {
        $book = IOFactory::load($file);
        if ($change !== null) {
            $change($book->getActiveSheet());
        }
        (new Xlsx($book))->save($file);

        return (string) file_get_contents($file);
    } finally {
        @unlink($file);
    }
}

function csSend(string $content, array $with = []): TestResponse
{
    return test()->post('/quotes/'.test()->quote->id.'/costing', ['file' => UploadedFile::fake()->createWithContent('costing.xlsx', $content), ...$with]);
}

/** @return array<string, mixed> what the page shows before anything is taken over */
function csCheck(string $content, array $take = []): array
{
    csSend($content, ['preview' => true, 'take' => $take])->assertSessionHasNoErrors()->assertRedirect();

    return session('inertia.flash_data')['costing'];
}

/** @return list<list<mixed>> */
function csNow(): array
{
    return test()->quote->refresh()->latest()->lines()->get()->map(fn (QuoteLine $l): array => [$l->description, $l->quantity, $l->unit_cost, $l->unit_price, $l->discount_ppm])->all();
}

it('shows what the file changes and changes nothing before somebody says so', function () {
    $sheet = csSheet(function (Worksheet $s): void {
        $s->setCellValue('H2', 650);
        $s->setCellValue('E3', 4);
        $s->setCellValue('I3', 0.125);
        $s->setCellValue('G4', 12.5);
    });
    $before = csNow();
    $entries = AuditEntry::query()->count();
    $result = csCheck($sheet);

    expect(csNow())->toBe($before)->and(AuditEntry::query()->count())->toBe($entries)
        ->and(array_map(fn (array $c): array => [$c['position'], $c['description'], $c['both'], $c['taken'], $c['fields']], $result['changes']))->toEqual([
            [1, 'Setup', false, true, ['unit_price' => ['from' => '500.0000', 'to' => '650.0000']]],
            [2, 'Training', false, true, ['quantity' => ['from' => '2.5000', 'to' => '4.0000'], 'discount' => ['from' => '10', 'to' => '12.5']]],
            [3, 'Travel', false, true, ['unit_cost' => ['from' => null, 'to' => '12.5000']]],
        ])
        // 500 + 180 + 60 less 3 %; then 650 + 280 + 60 less 3 %.
        ->and($result['net_minor'])->toBe(['from' => 71_780, 'to' => 96_030])
        // 300 + 125; then 300 + 200 + 37.50.
        ->and($result['cost_minor'])->toBe(['from' => 42_500, 'to' => 53_750])
        ->and([$result['extra'], $result['missing'], $result['unreadable']])->toBe([[], [], []]);

    csSend($sheet, ['seen' => $result['seen']])->assertSessionHasNoErrors()->assertRedirect();
    $version = $this->quote->refresh()->latest();
    expect(csNow())->toBe([['Setup', '1.0000', '300.0000', '650.0000', 0], ['Training', '4.0000', '50.0000', '80.0000', 125_000], ['Travel', '3.0000', '12.5000', '20.0000', 0]])
        ->and([$version->version, $version->net_minor, $version->discount_ppm, $version->intro, $version->valid_until->toDateString()])->toBe([1, 96_030, 30_000, 'Hello', '2026-12-05'])
        ->and(AuditEntry::query()->where('action', 'quotes.costing_read')->firstOrFail()->contextData())->toEqual(['number' => $this->quote->number, 'version' => 1, 'lines' => 3]);
});

it('takes the discount on the total as well', function () {
    $sheet = csSheet(fn (Worksheet $s) => $s->setCellValue('I7', 0.05));
    $result = csCheck($sheet);
    expect($result['changes'])->toHaveCount(1)
        ->and([$result['changes'][0]['position'], $result['changes'][0]['fields']])->toBe([null, ['discount' => ['from' => '3', 'to' => '5']]])
        ->and($result['net_minor']['to'])->toBe(70_300);
    csSend($sheet, ['seen' => $result['seen']])->assertSessionHasNoErrors();
    expect($this->quote->refresh()->latest()->discount_ppm)->toBe(50_000);
});

it('never takes a sum from the file, and of a formula in a price the value a spreadsheet stored', function () {
    $sheet = csSheet(function (Worksheet $s): void {
        $s->setCellValue('K2', 1);
        $s->setCellValue('K8', 1);
        $s->setCellValue('H2', '=G2*1.33333333');
    });
    $result = csCheck($sheet);
    expect(array_column($result['changes'], 'fields'))->toBe([['unit_price' => ['from' => '500.0000', 'to' => '400.0000']]])
        // 400 + 180 + 60 less 3 %.
        ->and($result['net_minor']['to'])->toBe(62_080);
});

it('finds nothing to change in a sheet as it was written, also when its rows were sorted or its numbers look different', function () {
    $sheet = csSheet(function (Worksheet $s): void {
        foreach (range('A', 'N') as $column) {
            [$one, $two] = [$s->getCell("{$column}2")->getValue(), $s->getCell("{$column}3")->getValue()];
            $s->setCellValue("{$column}2", $two);
            $s->setCellValue("{$column}3", $one);
        }
        $s->getStyle('E2:I4')->getNumberFormat()->setFormatCode('0');
        $s->setCellValue('O2', 'my note');
    });
    $result = csCheck($sheet);
    expect([$result['changes'], $result['extra'], $result['missing'], $result['unreadable']])->toBe([[], [], [], []]);
    csSend($sheet, ['seen' => $result['seen']])->assertSessionHasErrors(['file' => __('quotes:costing_read.nothing', [], 'en')]);
    expect($this->quote->refresh()->latest()->version)->toBe(1);
});

it('refuses the sheet of another quote, of an older version, and a file that is none of ours', function () {
    $mine = csSheet();
    $first = $this->quote;
    $this->post('/quotes', ['company_id' => $first->company_id, 'title' => 'Other'])->assertSessionHasNoErrors();
    $this->quote = Quote::query()->whereKeyNot($first->id)->firstOrFail();
    csSend($mine, ['preview' => true])->assertSessionHasErrors(['file' => __('quotes:costing_read.other_quote', [], 'en')]);

    $this->quote = $first;
    $this->post("/quotes/{$first->id}/send", ['seen' => $this->get("/quotes/{$first->id}")->inertiaProps('version.seen')])->assertSessionHasNoErrors();
    csSave(csLines([1 => ['unit_price' => '510']]));
    csSend($mine, ['preview' => true])->assertSessionHasErrors(['file' => __('quotes:costing_read.other_version', ['file' => 1, 'quote' => 2], 'en')]);

    $none = __('quotes:costing_read.not_ours', [], 'en');
    csSend(csSheet(fn (Worksheet $s) => $s->removeColumn('N')), ['preview' => true])->assertSessionHasErrors(['file' => $none]);
    csSend(csSheet(fn (Worksheet $s) => $s->insertNewColumnBefore('E')), ['preview' => true])->assertSessionHasErrors(['file' => $none]);
    csSend("a;b\n1;2\n", ['preview' => true])->assertSessionHasErrors(['file' => $none]);
    csSend("PK\x03\x04 broken", ['preview' => true])->assertSessionHasErrors('file');
});

it('names lines that are only in the file or only in the quote and leaves both alone', function () {
    $sheet = csSheet(function (Worksheet $s): void {
        $s->removeRow(4);
        $s->insertNewRowBefore(3, 2);
        $s->setCellValue('B3', 'New work');
        $s->setCellValue('H3', 99);
        // A copy of the first line, with its hidden mark.
        foreach (range('A', 'N') as $column) {
            $s->setCellValue("{$column}4", $s->getCell("{$column}2")->getValue());
        }
        $s->setCellValue('B4', 'Setup again');
        $s->setCellValue('H4', 7);
        $s->setCellValue('H2', 505);
    });
    $result = csCheck($sheet);
    expect($result['extra'])->toBe(['New work', 'Setup again'])->and($result['missing'])->toBe(['3. Travel'])
        ->and(array_column($result['changes'], 'fields'))->toBe([['unit_price' => ['from' => '500.0000', 'to' => '505.0000']]]);
    csSend($sheet, ['seen' => $result['seen']])->assertSessionHasNoErrors();
    expect(array_column(csNow(), 3))->toBe(['505.0000', '80.0000', '20.0000']);
});

it('asks for each line that changed in the file and in the quote', function () {
    $sheet = csSheet(function (Worksheet $s): void {
        $s->setCellValue('H2', 600);
        $s->setCellValue('H3', 90);
        $s->setCellValue('H4', 25);
    });
    // Meanwhile somebody changes two of them, and a line goes in front of all.
    csSave([csLine('Before', '1', '10', '5'), ...csLines([1 => ['unit_price' => '550'], 2 => ['quantity' => '3']])], ['discount' => '3']);
    $result = csCheck($sheet);
    expect(array_map(fn (array $c): array => [$c['position'], $c['both'], $c['taken'], $c['fields']['unit_price']], $result['changes']))->toBe([
        [2, true, null, ['from' => '550.0000', 'to' => '600.0000']], [3, true, null, ['from' => '80.0000', 'to' => '90.0000']], [4, false, true, ['from' => '20.0000', 'to' => '25.0000']],
    ])->and($result['missing'])->toBe(['1. Before']);

    csSend($sheet, ['seen' => $result['seen']])->assertSessionHasErrors(['take' => __('quotes:costing_read.decide', ['lines' => '2, 3'], 'en')]);
    [$setup, $training] = array_column($result['changes'], 'key');
    $take = [$setup => 'quote', $training => 'file'];
    $again = csCheck($sheet, $take);
    csSend($sheet, ['seen' => $again['seen'], 'take' => $take])->assertSessionHasNoErrors();
    expect(array_map(fn (array $l): array => [$l[0], $l[1], $l[3]], csNow()))->toBe([['Before', '1.0000', '10.0000'], ['Setup', '1.0000', '550.0000'], ['Training', '3.0000', '90.0000'], ['Travel', '3.0000', '25.0000']])
        ->and($this->quote->refresh()->latest()->net_minor)->toBe($again['net_minor']['to']);
});

it('takes nothing over when the quote changed after the person looked', function () {
    $sheet = csSheet(fn (Worksheet $s) => $s->setCellValue('H2', 600));
    $seen = csCheck($sheet)['seen'];
    csSave(csLines([3 => ['unit_price' => '21']]));
    csSend($sheet, ['seen' => $seen])->assertSessionHasErrors('quote');
    csSend($sheet)->assertSessionHasErrors('seen');
    expect(array_column(csNow(), 3))->toBe(['500.0000', '80.0000', '21.0000']);
});

it('reads a sent quote into a new version only, and an accepted one not at all', function () {
    $this->post("/quotes/{$this->quote->id}/send", ['seen' => $this->get("/quotes/{$this->quote->id}")->inertiaProps('version.seen')])->assertSessionHasNoErrors();
    $sheet = csSheet(fn (Worksheet $s) => $s->setCellValue('H2', 600));
    $result = csCheck($sheet);
    expect($result['version'])->toBe(2)->and($this->quote->refresh()->latest()->version)->toBe(1);
    csSend($sheet, ['seen' => $result['seen']])->assertSessionHasNoErrors();
    $versions = $this->quote->refresh()->versions()->orderBy('version')->get();
    expect($versions->map(fn ($v): array => [$v->version, $v->status, $v->lines()->first()?->unit_price])->all())->toBe([[1, 'sent', '500.0000'], [2, 'draft', '600.0000']]);

    $this->delete("/quotes/{$this->quote->id}")->assertSessionHasNoErrors();
    $this->post("/quotes/{$this->quote->id}/decision", ['decision' => 'accept', 'decided_on' => '2026-11-05'])->assertSessionHasNoErrors();
    csSend($sheet, ['preview' => true])->assertSessionHasErrors('quote');
});

it('leaves out a line with a cell that is no number it could take, and says which', function (string $cell, mixed $value, string $field) {
    $sheet = csSheet(function (Worksheet $s) use ($cell, $value): void {
        is_string($value) && ! str_starts_with($value, '=') ? $s->setCellValueExplicit($cell, $value, DataType::TYPE_STRING) : $s->setCellValue($cell, $value);
        $s->setCellValue('H3', 90);
    });
    $result = csCheck($sheet);
    expect($result['unreadable'])->toBe([['row' => 2, 'description' => 'Setup', 'fields' => [$field]]])->and(array_column($result['changes'], 'position'))->toBe([2]);
})->with([
    'text' => ['H2', 'soon', 'unit_price'], 'empty' => ['H2', null, 'unit_price'], 'below zero' => ['H2', -5, 'unit_price'], 'too much' => ['E2', 1e11, 'quantity'],
    'an error' => ['H2', '=1/0', 'unit_price'], 'more than all' => ['I2', 10, 'discount_ppm'], 'comma as text' => ['H2', '1,234', 'unit_price'],
    'thousands as text' => ['H2', '1.234', 'unit_price'], 'thousands with a space' => ['H2', '1.234 ', 'unit_price'], 'a power that fills the memory' => ['H2', '1e999999999', 'unit_price'], 'a power that takes the time' => ['E2', '1e-40000000', 'quantity'],
]);

it('keeps the cost of the quote where the file says nothing', function () {
    $sheet = csSheet(function (Worksheet $s): void {
        $s->setCellValue('G2', null);
        $s->setCellValue('H2', 505);
    });
    $result = csCheck($sheet);
    csSend($sheet, ['seen' => $result['seen']])->assertSessionHasNoErrors();
    expect(csNow()[0])->toBe(['Setup', '1.0000', '300.0000', '505.0000', 0]);
});

it('shows a cost that a role gives a line meanwhile', function () {
    $role = JobRole::query()->create(['name' => 'Consultant']);
    app(Rates::class)->add('job_role', $role->id, '100', 'EUR', '2026-01-01', $this->admin);
    csSave([csLine('Advice', '10', '100', null, ['kind' => 'hours', 'unit' => 'hour', 'job_role_id' => $role->id]), csLine('Setup', '1', '500', '300')]);
    $sheet = csSheet(fn (Worksheet $s) => $s->setCellValue('H3', 510));
    app(Rates::class)->add('job_role', $role->id, '60', 'EUR', '2026-01-01', $this->admin, kind: 'cost');
    app()->forgetScopedInstances();
    $result = csCheck($sheet);
    expect(collect($result['changes'])->pluck('fields', 'position')->all())->toEqual([2 => ['unit_price' => ['from' => '500.0000', 'to' => '510.0000']], 1 => ['unit_cost' => ['from' => null, 'to' => '60.0000']]])
        ->and($result['cost_minor'])->toBe(['from' => 30_000, 'to' => 90_000]);
});

it('is only for who writes quotes and sees costs', function () {
    $sheet = csSheet();
    $role = Role::query()->where('key', 'employee')->firstOrFail();
    app(RoleManager::class)->grant($role, ['quotes.view', 'quotes.create']);
    app()->forgetScopedInstances();
    $this->actingAs(csUser('employee'));
    $this->get("/quotes/{$this->quote->id}")->assertOk();
    csSend($sheet, ['preview' => true])->assertForbidden();
    app(RoleManager::class)->revokePermissions($role, ['quotes.create']);
    app(RoleManager::class)->grant($role, ['rates.view_cost']);
    app()->forgetScopedInstances();
    $this->actingAs(csUser('employee'));
    csSend($sheet, ['preview' => true])->assertForbidden();
});

it('works over the API with both scopes', function () {
    $sheet = csSheet(fn (Worksheet $s) => $s->setCellValue('H2', 600));
    $both = app(ApiTokens::class)->create($this->admin, 'b', ['quotes:write', 'rates:read'], 30)['secret'];
    $one = app(ApiTokens::class)->create($this->admin, 'o', ['quotes:write'], 30)['secret'];
    auth()->logout();
    $send = fn (string $token, array $with) => $this->withToken($token)->post("/api/v1/quotes/{$this->quote->id}/costing", ['file' => UploadedFile::fake()->createWithContent('costing.xlsx', $sheet), ...$with], ['Accept' => 'application/json']);
    $send($one, ['preview' => true])->assertForbidden();
    auth()->forgetGuards();
    $result = $send($both, ['preview' => true])->assertOk()->assertJsonPath('net_minor.to', 81_480)->json();
    expect(csNow()[0][3])->toBe('500.0000');
    $send($both, [])->assertUnprocessable()->assertJsonValidationErrors('seen');
    $send($both, ['seen' => $result['seen']])->assertOk()->assertJsonPath('changes.0.taken', true);
    expect(csNow()[0][3])->toBe('600.0000');
});

it('refuses a number that a spreadsheet has turned into a date', function () {
    // "2.5" typed into a German or Bosnian spreadsheet is the second of May, kept as 46144.
    $sheet = csSheet(function (Worksheet $s): void {
        $s->setCellValue('E2', 46144);
        $s->getStyle('E2')->getNumberFormat()->setFormatCode('d.m.yyyy');
        $s->setCellValue('H3', 90);
    });
    expect(csCheck($sheet)['unreadable'])->toBe([['row' => 2, 'description' => 'Setup', 'fields' => ['quantity']]]);
});

it('takes over only the file that was looked at', function () {
    $seen = csCheck(csSheet(fn (Worksheet $s) => $s->setCellValue('H2', 600)))['seen'];
    csSend(csSheet(fn (Worksheet $s) => $s->setCellValue('H2', 900)), ['seen' => $seen])->assertSessionHasErrors('quote');
    expect(csNow()[0][3])->toBe('500.0000');
});

it('refuses a sheet with far more rows than a quote can have', function () {
    $sheet = csSheet(function (Worksheet $s): void {
        for ($row = 10; $row < 1100; $row++) {
            $s->setCellValue("B{$row}", 'Extra');
        }
    });
    csSend($sheet, ['preview' => true])->assertSessionHasErrors('file');
});

it('says that a cost is missing, before and after', function () {
    expect(csCheck(csSheet(fn (Worksheet $s) => $s->setCellValue('H2', 600)))['cost_missing'])->toBeTrue()
        ->and(csCheck(csSheet(fn (Worksheet $s) => $s->setCellValue('G4', 12)))['cost_missing'])->toBeFalse();
});

it('reads the quote only once it is locked, so nobody sends it in between', function () {
    $sheet = csSheet(fn (Worksheet $s) => $s->setCellValue('H2', 600));
    $seen = csCheck($sheet)['seen'];
    $asked = [];
    $open = DB::transactionLevel();
    DB::listen(function ($query) use (&$asked, $open): void {
        if (DB::transactionLevel() > $open) {
            $asked[] = str_replace('`', '"', $query->sql);
        }
    });
    csSend($sheet, ['seen' => $seen])->assertSessionHasNoErrors();
    expect($asked[0] ?? '')->toContain('from "quotes"')->toEndWith('for update');
})->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite has no row locks.');
