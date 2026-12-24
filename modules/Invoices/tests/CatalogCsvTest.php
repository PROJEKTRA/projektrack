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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Modules\Invoices\Domain\CatalogItem;

/*
 * S-1739: the catalogue as a CSV file, out and in. An import is all or nothing. Synthetic data only.
 */

beforeEach(function () {
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR']);
    app(TenantModules::class)->enable('invoices');
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    $this->controller = ccUser('controller');
    $this->actingAs($this->controller);
    $this->withSession(['auth.password_confirmed_at' => time()]);
});

function ccUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

const CC_HEAD = 'name;description;unit;unit_price;currency;locale;rate_class';

function ccFile(string ...$lines): UploadedFile
{
    return UploadedFile::fake()->createWithContent('catalog.csv', implode("\r\n", $lines)."\r\n");
}

/** @param array<string, mixed> $more */
function ccItem(array $more = []): CatalogItem
{
    return CatalogItem::query()->create(['name' => 'Consulting day', 'description' => 'Consulting, one day', 'unit' => 'day', 'unit_price' => '800.00', 'currency' => 'EUR', 'locale' => 'en', 'rate_class' => 'standard', 'created_by' => test()->controller->id, ...$more]);
}

it('exports the catalogue as CSV and nothing in it runs as a formula', function () {
    ccItem();
    ccItem(['name' => '=HYPERLINK("x")', 'description' => "+two\nlines; \"quoted\"", 'unit_price' => '-10.50']);

    $response = $this->get('/invoices/catalog/export')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    $csv = (string) $response->getContent();

    expect($csv)->toStartWith("\xEF\xBB\xBF\"name\";\"description\";\"unit\";\"unit_price\";\"currency\";\"locale\";\"rate_class\"\r\n")
        ->toContain('"\'=HYPERLINK(""x"")"')->toContain("\"'+two\nlines; \"\"quoted\"\"\"")->toContain('"\'-10.50"')->toContain('"800.00"')
        ->and($response->headers->get('Content-Disposition'))->toContain('.csv')
        ->and(AuditEntry::query()->where('action', 'invoices.catalog_exported')->sole()->context)->toBe('{"count":2}');
});

it('reads its own export back as it was', function () {
    ccItem();
    ccItem(['name' => '=SUM(1)', 'description' => "-first\nsecond; \"q\"", 'unit_price' => '-10.50', 'locale' => 'de']);
    $csv = (string) $this->get('/invoices/catalog/export')->getContent();
    $before = CatalogItem::all1000();
    CatalogItem::query()->delete();

    $this->post('/invoices/catalog/import', ['file' => UploadedFile::fake()->createWithContent('c.csv', $csv)])->assertSessionHasNoErrors();

    $plain = fn (array $items): array => array_map(fn (array $i): array => array_diff_key($i, ['id' => 1]), $items);
    expect($plain(CatalogItem::all1000()))->toBe($plain($before));
});

it('imports rows with a comma as the delimiter and as the decimal mark, and records only the count', function () {
    $this->post('/invoices/catalog/import', ['file' => ccFile(
        'rate_class,locale,currency,unit_price,unit,description,name',
        'standard,en,EUR,"12,5",piece,A widget,Widget',
        ',,,,,,',
        'reduced,en,EUR,3,flat,A book,Book',
    )])->assertSessionHasNoErrors();

    expect(CatalogItem::query()->count())->toBe(2)
        ->and(CatalogItem::query()->where('name', 'Widget')->sole()->unit_price)->toBe('12.5')
        ->and(CatalogItem::query()->where('name', 'Book')->sole()->created_by)->toBe($this->controller->id)
        ->and(AuditEntry::query()->where('action', 'invoices.catalog_imported')->sole()->context)->toBe('{"count":2}')
        ->and(AuditEntry::query()->where('action', 'invoices.catalog_saved')->count())->toBe(0);
});

it('previews the errors of each row without saving anything', function () {
    ccItem(['name' => 'Known']);

    $response = $this->post('/invoices/catalog/import', ['preview' => '1', 'file' => ccFile(
        CC_HEAD,
        'Good;A line;day;800;EUR;en;standard',
        'Bad unit;A line;kilo;1,2,3;EUR;en;standard',
        ';A line;day;1;eur;en;goods',
        'Known;A line;day;1;EUR;en;standard',
        'Good;Again;day;1;EUR;en;standard',
        'Shifted;A line;day;1;EUR;en;standard;more',
    )])->assertSessionHasNoErrors()->assertRedirect();

    $result = session('inertia.flash_data')['catalogImport'];
    $at = array_map(fn (array $e): string => "{$e['row']}:{$e['field']}", $result['errors']);
    expect($result['rows'])->toBe(6)->and($result['failed'])->toBe(5)->and($result['added'])->toBe(0)
        ->and($at)->toBe(['3:unit', '3:unit_price', '4:name', '4:currency', '4:rate_class', '5:name', '6:name', '7:'])
        ->and($result['errors'][0]['message'])->not->toBe('')
        ->and(CatalogItem::query()->count())->toBe(1)
        ->and(AuditEntry::query()->where('action', 'invoices.catalog_imported')->count())->toBe(0);
    expect($response->getStatusCode())->toBe(302);
});

it('imports nothing when one row is wrong', function () {
    $this->post('/invoices/catalog/import', ['file' => ccFile(CC_HEAD, 'Good;A line;day;800;EUR;en;standard', 'Bad;A line;kilo;1;EUR;en;standard')])->assertSessionHasErrors('file');

    expect(CatalogItem::query()->count())->toBe(0);
});

it('refuses a file that is too large, has too many rows or is no such CSV', function (Closure $file) {
    $this->post('/invoices/catalog/import', ['file' => $file()])->assertSessionHasErrors('file');

    expect(CatalogItem::query()->count())->toBe(0);
})->with([
    'too large' => [fn () => UploadedFile::fake()->create('c.csv', 2049)],
    'too many rows' => [fn () => ccFile(CC_HEAD, ...array_map(fn (int $i): string => "I{$i};A;day;1;EUR;en;standard", range(1, 1001)))],
    'no rows' => [fn () => ccFile(CC_HEAD)],
    'a column missing' => [fn () => ccFile('name;description', 'a;b')],
    'a column unknown' => [fn () => ccFile(CC_HEAD.';cost', 'a;b;day;1;EUR;en;standard;2')],
    'a column twice' => [fn () => ccFile(CC_HEAD.';name', 'a;b;day;1;EUR;en;standard;a')],
    'not UTF-8' => [fn () => ccFile(CC_HEAD, "Gr\xFCn;b;day;1;EUR;en;standard")],
    'binary' => [fn () => ccFile(CC_HEAD, "a\0;b;day;1;EUR;en;standard")],
]);

it('takes as many rows as allowed', function () {
    $this->post('/invoices/catalog/import', ['file' => ccFile(CC_HEAD, ...array_map(fn (int $i): string => "I{$i};A;day;1;EUR;en;standard", range(1, 1000)))])->assertSessionHasNoErrors();

    expect(CatalogItem::query()->count())->toBe(1000);
});

it('is for who may create invoices', function () {
    $this->actingAs(ccUser('employee'));

    $this->get('/invoices/catalog/export')->assertForbidden();
    $this->post('/invoices/catalog/import', ['file' => ccFile(CC_HEAD, 'a;b;day;1;EUR;en;standard')])->assertForbidden();
    expect(CatalogItem::query()->count())->toBe(0);
});

it('works over the API with the invoice scopes', function () {
    $call = function (array $scopes) {
        $secret = app(ApiTokens::class)->create($this->controller, 't', $scopes, 30)['secret'];
        app('auth')->forgetGuards();

        return $this->withToken($secret)->withHeader('Accept', 'application/json');
    };
    $good = fn () => ccFile(CC_HEAD, 'Good;A line;day;800;EUR;en;standard');

    $call(['invoices:read'])->post('/api/v1/invoices/catalog/import', ['file' => $good()])->assertForbidden();
    $call(['invoices:write'])->post('/api/v1/invoices/catalog/import', ['file' => $good(), 'preview' => '1'])->assertOk()->assertExactJson(['rows' => 1, 'added' => 0, 'failed' => 0, 'errors' => []]);
    expect(CatalogItem::query()->count())->toBe(0);
    $call(['invoices:write'])->post('/api/v1/invoices/catalog/import', ['file' => ccFile(CC_HEAD, 'Bad;A line;kilo;1;EUR;en;standard')])->assertUnprocessable()->assertJsonValidationErrors(['file', 'rows.2.unit']);
    $call(['invoices:write'])->post('/api/v1/invoices/catalog/import', ['file' => $good()])->assertOk()->assertJsonPath('added', 1);
    expect((string) $call(['invoices:read'])->get('/api/v1/invoices/catalog/export')->assertOk()->getContent())->toContain('"Good"');
});

it('refuses a file of nothing but separators before it is taken apart', function () {
    $this->actingAs(ccUser('admin'))->post('/invoices/catalog/import', ['file' => ccFile(str_repeat(';', 150_000))])
        ->assertSessionHasErrors(['file' => __('invoices:catalog.import.error.not_csv')]);
});

it('refuses a file with a quote that is not closed and names the line', function (int $line, string ...$lines) {
    $this->post('/invoices/catalog/import', ['file' => ccFile(CC_HEAD, ...$lines)])
        ->assertSessionHasErrors(['file' => __('invoices:catalog.import.error.quote', ['line' => $line])]);
    expect(CatalogItem::query()->count())->toBe(0);
})->with([
    'to the end of the file' => [3, 'A;x;day;1;EUR;en;standard', '"B;x;day;1;EUR;en;standard', 'C;x;day;1;EUR;en;standard'],
    'to the next quote' => [2, '"A;x;day;1;EUR;en;standard', '"B";x;day;1;EUR;en;standard'],
]);

it('keeps the catalogue at the size the page can show', function () {
    $admin = ccUser('admin');
    ccItem();
    CatalogItem::query()->insert(array_map(fn (int $i): array => [...CatalogItem::query()->sole()->getAttributes(), 'id' => strtolower((string) Str::ulid()), 'name' => "Item {$i}"], range(1, 999)));

    $this->actingAs($admin)->post('/invoices/catalog', ['name' => 'One too many', 'description' => 'x', 'unit' => 'piece', 'unit_price' => '1', 'currency' => 'EUR', 'locale' => 'en', 'rate_class' => 'standard'])
        ->assertSessionHasErrors('name');
    expect(CatalogItem::query()->count())->toBe(1000);
});
