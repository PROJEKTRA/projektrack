<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\I18n\Locales;
use App\I18n\StringCatalog;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\StoredFile;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Crm\Domain\Address;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\CompanyTaxProfile;
use Modules\Crm\Domain\Contact;
use Modules\Crm\Domain\LeitwegId;
use Modules\Crm\Domain\Prospects;
use Modules\Crm\Domain\TaxStatus;
use Modules\Crm\Domain\VatId;

/*
 * S-0939: customers and contacts.
 */

beforeEach(function () {
    $this->tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM', 'timezone' => 'Europe/Sarajevo']);
    app(TenantModules::class)->enable('crm');
});

function crmUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

/** @return array<string, mixed> */
function companyInput(array $changes = []): array
{
    return array_replace([
        'name' => 'Beispiel GmbH', 'legal_name' => null, 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'eur',
        'payment_days' => 14, 'einvoice_format' => 'zugferd', 'leitweg_id' => null,
        'tax' => ['tax_status' => 'eu_business', 'country_code' => 'DE', 'vat_id' => 'DE 999 999 999', 'tax_number' => null],
        'address' => ['line1' => 'Teststr. 1', 'city' => 'Stuttgart', 'postal_code' => '70173', 'country_code' => 'de'],
        'contacts' => [['last_name' => 'Example', 'email' => 'Erika@Example.test', 'invoice_recipient' => true]],
        'sites' => [['name' => 'Plant', 'address' => ['line1' => 'Werkstr. 2', 'city' => 'Ulm', 'country_code' => 'DE']]],
    ], $changes);
}

it('creates a customer with address, tax profile, contact and site in one request', function () {
    $this->actingAs(crmUser('controller'))->post('/crm/companies', companyInput())->assertSessionHasNoErrors();

    $company = Company::query()->sole();
    expect($company->number)->toBe('C-00001')
        ->and($company->currency)->toBe('EUR')
        ->and($company->payment_days)->toBe(14)
        ->and(CompanyTaxProfile::query()->sole()->vat_id)->toBe('DE999999999')
        ->and(Contact::query()->sole()->email_normalized)->toBe('erika@example.test')
        ->and(Contact::query()->sole()->invoice_recipient)->toBeTrue()
        ->and(Address::query()->count())->toBe(2)
        ->and(AuditEntry::query()->where('action', 'crm.company.created')->count())->toBe(1);

    $this->get("/crm/companies/{$company->id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Crm::Company', false)
        ->where('company.address.city', 'Stuttgart')
        ->where('company.sites.0.address.city', 'Ulm'));
});

it('numbers customers one after another and keeps numbers of archived ones', function () {
    $user = crmUser('controller');
    $this->actingAs($user)->post('/crm/companies', companyInput());
    Company::query()->sole()->update(['status' => 'archived']);
    $this->actingAs($user)->post('/crm/companies', companyInput());

    expect(Company::query()->orderBy('number')->pluck('number')->all())->toBe(['C-00001', 'C-00002']);
    $this->get('/crm/companies')->assertInertia(fn (AssertableInertia $page) => $page->has('companies.data', 1)->where('companies.data.0.number', 'C-00002'));
    $this->get('/crm/companies?status=archived')->assertInertia(fn (AssertableInertia $page) => $page->where('companies.data.0.number', 'C-00001'));
    $this->get('/crm/companies?search=BEISP')->assertInertia(fn (AssertableInertia $page) => $page->has('companies.data', 1));
    $this->get('/crm/companies?search=%25')->assertInertia(fn (AssertableInertia $page) => $page->has('companies.data', 0));
});

it('saves nothing when one part is wrong', function (array $changes, string $field) {
    $this->actingAs(crmUser('controller'))->post('/crm/companies', companyInput($changes))->assertSessionHasErrors($field);
    expect(Company::query()->count())->toBe(0);
})->with([
    'VAT ID of another country' => [['tax' => ['tax_status' => 'eu_business', 'country_code' => 'DE', 'vat_id' => 'ATU12345678']], 'tax.vat_id'],
    'domestic abroad' => [['tax' => ['tax_status' => 'domestic', 'country_code' => 'DE']], 'tax.tax_status'],
    'EU business in Serbia' => [['tax' => ['tax_status' => 'eu_business', 'country_code' => 'RS', 'vat_id' => 'X1234']], 'tax.tax_status'],
    'Leitweg-ID' => [['leitweg_id' => '04011000-1234512345-07'], 'leitweg_id'],
    'address without city' => [['address' => ['line1' => 'x', 'country_code' => 'DE']], 'address.city'],
    'same contact address twice' => [['contacts' => [['last_name' => 'A', 'email' => 'a@example.test'], ['last_name' => 'B', 'email' => 'A@example.test']]], 'contacts.0.email'],
    'unknown language' => [['document_locale' => 'zz'], 'document_locale'],
    'unknown key' => [['tax' => ['tax_status' => 'private', 'country_code' => 'BA', 'tenant_id' => 'x']], 'tax'],
]);

it('refuses a currency that does not exist', function () {
    $this->actingAs(crmUser('controller'))->post('/crm/companies', companyInput(['currency' => 'XXQ']))->assertSessionHasErrors('currency');
    expect(Company::query()->count())->toBe(0);
});

it('offers BAM, EUR, USD and the base currency for a new customer', function (string $currency, bool $valid) {
    $this->tenant->update(['base_currency' => 'CHF']);
    $response = $this->actingAs(crmUser('controller'))->post('/crm/companies', companyInput(['currency' => $currency]));
    $valid ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('currency');
    expect(Company::query()->count())->toBe($valid ? 1 : 0);
})->with([['BAM', true], ['eur', true], ['USD', true], ['CHF', true], ['GBP', false], ['JPY', false]]);

it('keeps the stored currency of a customer valid when it is edited', function () {
    $user = crmUser('controller');
    $this->actingAs($user)->post('/crm/companies', companyInput())->assertSessionHasNoErrors();
    $company = Company::query()->sole();
    $company->update(['currency' => 'GBP']);
    $base = companyInput(['currency' => 'GBP']);
    unset($base['contacts'], $base['sites'], $base['tax'], $base['address']);

    $this->put("/crm/companies/{$company->id}", [...$base, 'name' => 'Renamed'])->assertSessionHasNoErrors();
    $this->put("/crm/companies/{$company->id}", [...$base, 'currency' => 'JPY'])->assertSessionHasErrors('currency');
    expect($company->refresh()->currency)->toBe('GBP')->and($company->name)->toBe('Renamed');
});

it('takes only ISO country codes', function (array $changes, string $field) {
    $this->actingAs(crmUser('controller'))->post('/crm/companies', companyInput($changes))->assertSessionHasErrors($field);
    expect(Company::query()->count())->toBe(0);
})->with([
    'address' => [['address' => ['line1' => 'x', 'city' => 'y', 'country_code' => 'QQ']], 'address.country_code'],
    'site' => [['sites' => [['name' => 'Plant', 'address' => ['line1' => 'x', 'city' => 'y', 'country_code' => 'EU']]]], 'sites.0.address.country_code'],
    'tax' => [['tax' => ['tax_status' => 'private', 'country_code' => 'ZZ']], 'tax.country_code'],
]);

it('takes a region from the list or as free text', function () {
    $this->actingAs(crmUser('controller'))->post('/crm/companies', companyInput([
        'address' => ['line1' => 'Teststr. 1', 'city' => 'Stuttgart', 'region' => 'Baden-Württemberg', 'country_code' => 'DE'],
        'sites' => [['name' => 'Plant', 'address' => ['line1' => 'Rue 2', 'city' => 'Rennes', 'region' => 'Bretagne', 'country_code' => 'FR']]],
    ]))->assertSessionHasNoErrors();

    expect(Address::query()->pluck('region')->sort()->values()->all())->toBe(['Baden-Württemberg', 'Bretagne']);
});

it('takes the limits of payment days', function (mixed $days, bool $valid) {
    $response = $this->actingAs(crmUser('controller'))->post('/crm/companies', companyInput(['payment_days' => $days]));
    $valid ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('payment_days');
    expect(Company::query()->count())->toBe($valid ? 1 : 0);
})->with([[0, true], [365, true], [366, false], [-1, false], ['14.5', false]]);

it('keeps the history of the tax profile', function () {
    $user = crmUser('controller');
    $this->travelTo('2026-11-24 10:00:00');
    $this->actingAs($user)->post('/crm/companies', companyInput());
    $id = Company::query()->sole()->id;

    // Without a date: a correction of the profile itself.
    app(Companies::class)->update(Company::query()->findOrFail($id), ['company' => [], 'tax' => ['tax_status' => 'eu_business', 'country_code' => 'DE', 'vat_id' => 'DE111111111']], $user);
    expect(CompanyTaxProfile::query()->sole()->vat_id)->toBe('DE111111111');

    $private = ['tax' => ['tax_status' => 'private', 'country_code' => 'DE', 'valid_from' => '2026-12-01']];
    $this->travelTo('2026-12-01 00:30:00');
    $save = fn () => app(Companies::class)->update(Company::query()->findOrFail($id), ['company' => [], ...$private], $user);
    $save();
    // Unchanged data adds no second entry.
    $save();

    $profiles = CompanyTaxProfile::query()->orderBy('id')->get();
    expect($profiles)->toHaveCount(2)
        ->and($profiles[0]->valid_from)->toBeNull()
        ->and($profiles[0]->valid_to->toDateString())->toBe('2026-11-30')
        ->and($profiles[1]->valid_from->toDateString())->toBe('2026-12-01')
        ->and($profiles[1]->valid_to)->toBeNull();
});

it('replaces contacts, lets them swap addresses and keeps parts that are left out', function () {
    $user = crmUser('controller');
    $this->actingAs($user)->post('/crm/companies', companyInput(['contacts' => [['last_name' => 'A', 'email' => 'a@example.test'], ['last_name' => 'B', 'email' => 'b@example.test']]]));
    $id = Company::query()->sole()->id;
    [$a, $b] = Contact::query()->orderBy('last_name')->get()->all();

    $swapped = companyInput(['contacts' => [['id' => $a->id, 'last_name' => 'A', 'email' => 'b@example.test'], ['id' => $b->id, 'last_name' => 'B', 'email' => 'a@example.test']]]);
    $this->put("/crm/companies/{$id}", $swapped)->assertSessionHasNoErrors();
    expect($a->refresh()->email_normalized)->toBe('b@example.test');

    $base = companyInput();
    unset($base['contacts'], $base['sites'], $base['tax'], $base['address']);
    $this->put("/crm/companies/{$id}", [...$base, 'name' => 'Renamed'])->assertSessionHasNoErrors();
    expect(Contact::query()->count())->toBe(2)->and(Company::query()->sole()->name)->toBe('Renamed');

    $this->put("/crm/companies/{$id}", [...$base, 'contacts' => [], 'sites' => []])->assertSessionHasNoErrors();
    expect(Contact::query()->count())->toBe(0)->and(Address::query()->count())->toBe(1);
});

it('follows the permissions', function () {
    $this->get('/crm/companies')->assertRedirect(route('login'));
    $this->actingAs(crmUser('employee'))->get('/crm/companies')->assertForbidden();

    $lead = crmUser('project_lead');
    $this->actingAs($lead)->get('/crm/companies')->assertOk();
    $this->actingAs($lead)->post('/crm/companies', companyInput())->assertForbidden();

    $this->actingAs(crmUser('controller'))->post('/crm/companies', companyInput());
    $id = Company::query()->sole()->id;

    // Manage without the rights for contacts and tax data.
    $role = Role::query()->where('key', 'employee')->firstOrFail();
    app(RoleManager::class)->grant($role, ['crm.view', 'crm.manage']);
    $clerk = crmUser('employee');
    $base = companyInput();
    unset($base['contacts'], $base['tax']);
    $this->actingAs($clerk)->post('/crm/companies', $base)->assertForbidden();
    $this->actingAs($clerk)->put("/crm/companies/{$id}", [...$base, 'contacts' => []])->assertForbidden();
    $this->actingAs($clerk)->put("/crm/companies/{$id}", [...$base, 'tax' => companyInput()['tax']])->assertForbidden();
    $this->actingAs($clerk)->put("/crm/companies/{$id}", $base)->assertSessionHasNoErrors();
});

it('is closed while the module is switched off', function () {
    $user = crmUser('controller');
    app(TenantModules::class)->disable('crm');
    app()->forgetScopedInstances();

    $status = $this->actingAs($user)->get('/crm/companies')->status();
    expect($status)->toBeIn([403, 404]);
});

it('never reaches another tenant', function () {
    $this->actingAs(crmUser('controller'))->post('/crm/companies', companyInput());
    $mine = Company::query()->sole();

    $other = Tenant::factory()->create();
    $foreign = app(TenantContext::class)->run($other, fn () => Company::query()->create([
        ...$mine->only(['number', 'name', 'kind', 'status', 'document_locale', 'currency', 'payment_days', 'einvoice_format']),
    ]));
    $foreignContact = app(TenantContext::class)->run($other, fn () => $foreign->contacts()->create(['last_name' => 'Foreign']));

    $this->get("/crm/companies/{$foreign->id}")->assertNotFound();
    $this->put("/crm/companies/{$foreign->id}", companyInput())->assertNotFound();
    $this->get('/crm/companies')->assertInertia(fn (AssertableInertia $page) => $page->has('companies.data', 1));
    $this->put("/crm/companies/{$mine->id}", companyInput(['contacts' => [['id' => $foreignContact->id, 'last_name' => 'Taken']]]))->assertNotFound();
    expect(Contact::query()->count())->toBe(1);

    expect(fn () => Contact::query()->create(['company_id' => $foreign->id, 'last_name' => 'x']))->toThrow(QueryException::class);
});

it('ships its texts', function () {
    expect(__('crm:errors.leitweg_id'))->not->toContain('crm:')->and(app(StringCatalog::class)->message('bs', 'crm:title'))->toBe('Klijenti');
});

it('knows the formats of VAT IDs', function (string $country, string $value, bool $valid) {
    expect(VatId::isValid(VatId::normalize($value), $country))->toBe($valid);
})->with([
    ['DE', 'DE 123456789', true], ['DE', 'DE12345678', false], ['AT', 'ATU12345678', true], ['GR', 'EL123456789', true], ['GR', 'GR123456789', false],
    ['NL', 'NL123456789B01', true], ['BA', '123456789012', true], ['BA', 'BA123', false], ['US', '12-3456789', true], ['RS', 'NEMA', false], ['DE', "DE123456789\n1", false],
]);

it('checks the Leitweg-ID', function (string $value, bool $valid) {
    expect(LeitwegId::isValid($value))->toBe($valid);
})->with([['04011000-1234512345-06', true], ['04011000-1234512345-07', false], ['abc', false], ['04011000-1234512345', false]]);

it('serves the API with the same rules', function () {
    $user = crmUser('admin');
    app(RoleManager::class)->grant(Role::query()->where('key', 'admin')->firstOrFail(), ['core.api_tokens.manage']);
    $token = fn (array $scopes): string => app(ApiTokens::class)->create($user, 't', $scopes, 30)['secret'];

    $created = $this->withToken($token(['crm:read', 'crm:write']))->postJson('/api/v1/crm/companies', companyInput())->assertCreated()->json();
    expect($created['contacts'][0]['email'])->toBe('erika@example.test');
    $this->getJson("/api/v1/crm/companies/{$created['id']}")->assertOk()->assertJsonPath('tax.vat_id', 'DE999999999');
    $this->getJson('/api/v1/crm/companies')->assertOk()->assertJsonPath('data.0.number', 'C-00001');
    $this->putJson("/api/v1/crm/companies/{$created['id']}", companyInput(['name' => 'API']))->assertOk()->assertJsonPath('name', 'API');
    $this->postJson('/api/v1/crm/companies', [])->assertUnprocessable();
});

it('gives invoices the billing data of the dialog from the first one', function () {
    $this->actingAs(crmUser('controller'))->post('/crm/companies', companyInput())->assertSessionHasNoErrors();

    $billing = app(CompanyDirectory::class)->billing(Company::query()->sole()->id, '2026-12-01');
    expect($billing)->not->toBeNull()
        ->and($billing['document_locale'])->toBe('en')
        ->and($billing['currency'])->toBe('EUR')
        ->and($billing['payment_days'])->toBe(14)
        ->and($billing['einvoice_format'])->toBe('zugferd')
        ->and($billing['email'])->toBe('erika@example.test')
        ->and($billing['tax'])->toBe(['tax_status' => 'eu_business', 'country_code' => 'DE', 'vat_id' => 'DE999999999', 'tax_number' => null])
        ->and($billing['address']['city'])->toBe('Stuttgart')
        ->and($billing['address']['country_code'])->toBe('DE');
});

it('checks a VAT ID without any outside call', function () {
    Http::preventStrayRequests();

    $this->actingAs(crmUser('controller'))->post('/crm/companies', companyInput())->assertSessionHasNoErrors();
    $this->post('/crm/companies', companyInput(['tax' => ['tax_status' => 'eu_business', 'country_code' => 'DE', 'vat_id' => 'DE12345678']]))->assertSessionHasErrors('tax.vat_id');

    expect(Company::query()->count())->toBe(1);
});

it('takes a Leitweg-ID of a public sector customer only in a valid format', function () {
    $public = fn (string $leitweg): array => companyInput([
        'einvoice_format' => 'xrechnung_cii', 'leitweg_id' => $leitweg,
        'tax' => ['tax_status' => 'public_sector', 'country_code' => 'DE', 'vat_id' => null],
    ]);

    $this->actingAs(crmUser('controller'))->post('/crm/companies', $public('04011000-1234512345-07'))->assertSessionHasErrors('leitweg_id');
    expect(Company::query()->count())->toBe(0);

    $this->post('/crm/companies', $public('04011000-1234512345-06'))->assertSessionHasNoErrors();
    expect(Company::query()->sole()->leitweg_id)->toBe('04011000-1234512345-06')
        ->and(CompanyTaxProfile::query()->sole()->tax_status)->toBe('public_sector');
});

it('keeps several sites and contacts and sends invoices only to the marked recipients', function () {
    $this->actingAs(crmUser('controller'))->post('/crm/companies', companyInput([
        'contacts' => [
            ['last_name' => 'Accounts', 'email' => 'accounts@example.test', 'invoice_recipient' => true],
            ['last_name' => 'Buyer', 'email' => 'buyer@example.test', 'invoice_recipient' => false],
            ['last_name' => 'Archive', 'email' => 'archive@example.test', 'invoice_recipient' => true],
        ],
        'sites' => [
            ['name' => 'Plant', 'address' => ['line1' => 'Werkstr. 2', 'city' => 'Ulm', 'country_code' => 'DE']],
            ['name' => 'Warehouse', 'address' => ['line1' => 'Lagerweg 3', 'city' => 'Augsburg', 'country_code' => 'DE']],
        ],
    ]))->assertSessionHasNoErrors();
    $company = Company::query()->sole();

    expect(Contact::query()->count())->toBe(3)
        ->and(Address::query()->where('owner_type', 'site')->count())->toBe(2)
        ->and(app(CompanyDirectory::class)->invoiceRecipients($company->id))->toBe(['accounts@example.test', 'archive@example.test']);
    $this->get("/crm/companies/{$company->id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->has('company.sites', 2)
        ->has('company.contacts', 3)
        ->where('company.sites.1.address.city', 'Augsburg'));
});

it('needs the write scope to write', function () {
    $user = crmUser('admin');
    $secret = app(ApiTokens::class)->create($user, 't', ['crm:read'], 30)['secret'];
    $this->withToken($secret)->postJson('/api/v1/crm/companies', companyInput())->assertForbidden();
});

/** A small PNG, made in memory. */
function companyLogoPng(): string
{
    $image = imagecreatetruecolor(2, 2);
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

it('puts a logo on a customer, shows it, replaces it and takes it away', function () {
    $user = crmUser('controller');
    $this->actingAs($user)->post('/crm/companies', companyInput());
    $company = Company::query()->sole();

    $this->actingAs($user)->post("/crm/companies/{$company->id}/logo", ['logo' => UploadedFile::fake()->createWithContent('first.png', companyLogoPng())])->assertSessionHasNoErrors();
    $first = $company->refresh()->logo_file_id;
    expect($first)->not->toBeNull();

    $this->get("/crm/companies/{$company->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('logoUrl', "/crm/companies/{$company->id}/logo?v={$first}"));
    $this->get("/crm/companies/{$company->id}/logo")->assertOk()->assertHeader('Content-Type', 'image/png');

    $this->post("/crm/companies/{$company->id}/logo", ['logo' => UploadedFile::fake()->createWithContent('second.png', companyLogoPng())])->assertSessionHasNoErrors();
    $second = $company->refresh()->logo_file_id;
    expect($second)->not->toBe($first)->and(StoredFile::query()->find($first))->toBeNull();

    $this->delete("/crm/companies/{$company->id}/logo")->assertRedirect();
    expect($company->refresh()->logo_file_id)->toBeNull()->and(StoredFile::query()->find($second))->toBeNull();
    $this->get("/crm/companies/{$company->id}/logo")->assertNotFound();
    expect(AuditEntry::query()->whereIn('action', ['crm.company.logo_set', 'crm.company.logo_removed'])->count())->toBe(3);
});

it('refuses a logo that is no image of a known type, and leaves the old one', function () {
    $user = crmUser('controller');
    $this->actingAs($user)->post('/crm/companies', companyInput());
    $company = Company::query()->sole();
    $this->post("/crm/companies/{$company->id}/logo", ['logo' => UploadedFile::fake()->createWithContent('a.png', companyLogoPng())]);
    $kept = $company->refresh()->logo_file_id;

    foreach (['x.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>', 'x.php' => '<?php echo 1;', 'x.png' => 'not an image'] as $name => $content) {
        $this->post("/crm/companies/{$company->id}/logo", ['logo' => UploadedFile::fake()->createWithContent($name, $content)])->assertSessionHasErrors('logo');
    }
    $this->post("/crm/companies/{$company->id}/logo", [])->assertSessionHasErrors('logo');
    expect($company->refresh()->logo_file_id)->toBe($kept);
});

it('lets only who manages customers change a logo, and no other tenant see it', function () {
    $this->actingAs(crmUser('controller'))->post('/crm/companies', companyInput());
    $company = Company::query()->sole();
    $this->post("/crm/companies/{$company->id}/logo", ['logo' => UploadedFile::fake()->createWithContent('a.png', companyLogoPng())]);

    $lead = crmUser('project_lead');
    $this->actingAs($lead)->get("/crm/companies/{$company->id}/logo")->assertOk();
    $this->actingAs($lead)->post("/crm/companies/{$company->id}/logo", ['logo' => UploadedFile::fake()->createWithContent('b.png', companyLogoPng())])->assertForbidden();
    $this->actingAs($lead)->delete("/crm/companies/{$company->id}/logo")->assertForbidden();
    $this->actingAs(crmUser('employee'))->get("/crm/companies/{$company->id}/logo")->assertForbidden();

    $other = Tenant::factory()->create();
    $foreign = app(TenantContext::class)->run($other, fn () => Company::query()->create([
        ...$company->only(['number', 'name', 'kind', 'status', 'document_locale', 'currency', 'payment_days', 'einvoice_format']),
    ]));
    // Not fillable: set as the controller does, so there is a logo to keep hidden.
    app(TenantContext::class)->run($other, fn () => $foreign->forceFill(['logo_file_id' => $company->logo_file_id])->save());
    $this->actingAs(crmUser('controller'))->get("/crm/companies/{$foreign->id}/logo")->assertNotFound();
    $this->post("/crm/companies/{$foreign->id}/logo", ['logo' => UploadedFile::fake()->createWithContent('c.png', companyLogoPng())])->assertNotFound();
    $this->delete("/crm/companies/{$foreign->id}/logo")->assertNotFound();
});

it('sets and removes a logo through the API with the write scope', function () {
    $user = crmUser('admin');
    app(RoleManager::class)->grant(Role::query()->where('key', 'admin')->firstOrFail(), ['core.api_tokens.manage']);
    $this->actingAs($user)->post('/crm/companies', companyInput());
    $company = Company::query()->sole();
    $token = fn (array $scopes): string => app(ApiTokens::class)->create($user, 't', $scopes, 30)['secret'];
    $png = UploadedFile::fake()->createWithContent('api.png', companyLogoPng());
    // Each request authenticates with its own token only, not with the session or the token before.
    $api = function (array $scopes) use ($token) {
        app('auth')->forgetGuards();

        return $this->withToken($token($scopes));
    };

    $api(['crm:read'])->post("/api/v1/crm/companies/{$company->id}/logo", ['logo' => $png], ['Accept' => 'application/json'])->assertForbidden();
    $api(['crm:read', 'crm:write'])->post("/api/v1/crm/companies/{$company->id}/logo", ['logo' => $png], ['Accept' => 'application/json'])->assertOk()->assertJson(['logo' => true]);
    expect($company->refresh()->logo_file_id)->not->toBeNull();
    $api(['crm:write'])->deleteJson("/api/v1/crm/companies/{$company->id}/logo")->assertOk()->assertJson(['logo' => false]);
    expect($company->refresh()->logo_file_id)->toBeNull();
});

it('prefills only new customers with the default term of payment of the company (S-1742)', function () {
    $user = crmUser('controller');
    $this->actingAs($user)->post('/crm/companies', companyInput());
    $this->get('/crm/companies')->assertInertia(fn (AssertableInertia $page) => $page->where('form.defaults.payment_days', 14));

    // The page saves all settings of a module in one form.
    app(Settings::class)->save('crm', ['prospect_retention_months' => 12, 'payment_days' => 21, 'vat_check' => false], crmUser('admin'));
    app()->forgetScopedInstances();

    $this->get('/crm/companies')->assertInertia(fn (AssertableInertia $page) => $page->where('form.defaults.payment_days', 21));
    $prospect = app(Prospects::class)->start(['name' => 'Novi upit', 'email' => 'upit@example.test', 'country_code' => 'BA', 'business' => false, 'line1' => 'Testna 1', 'city' => 'Travnik', 'postal_code' => '72270'], $user);
    expect($prospect->payment_days)->toBe(21)
        ->and(Company::query()->where('kind', 'customer')->sole()->payment_days)->toBe(14);
});

it('takes no document language that nobody has read, but keeps the one a customer already has (S-1773, review)', function () {
    config(['i18n.locales' => ['bs', 'en', 'de', 'ar']]);
    app()->forgetInstance(Locales::class);
    $this->actingAs(crmUser('controller'))->post('/crm/companies', companyInput(['document_locale' => 'ar']))->assertSessionHasErrors('document_locale');
    $this->post('/crm/companies', companyInput())->assertSessionHasNoErrors();
    $company = Company::query()->sole();
    $change = fn (string $locale) => $this->put("/crm/companies/{$company->id}", array_diff_key(companyInput(['name' => 'Renamed GmbH', 'document_locale' => $locale]), ['contacts' => 1, 'sites' => 1]));
    $change('ar')->assertSessionHasErrors('document_locale');

    $company->update(['document_locale' => 'ar']);
    $change('ar')->assertSessionHasNoErrors();
    expect($company->refresh()->only(['name', 'document_locale']))->toBe(['name' => 'Renamed GmbH', 'document_locale' => 'ar']);
});

it('saves a business in the EU whose VAT ID is still missing (S-1791)', function () {
    $this->actingAs(crmUser('admin'))->post('/crm/companies', companyInput(['tax' => ['tax_status' => 'eu_business', 'country_code' => 'DE', 'vat_id' => '']]))->assertSessionHasNoErrors()->assertRedirect();

    expect(CompanyTaxProfile::query()->sole()->only(['tax_status', 'vat_id']))->toBe(['tax_status' => 'eu_business', 'vat_id' => null]);
});

it('suggests the tax status that goes with the country, and asks where it cannot know (S-1791)', function (string $status, string $country, ?string $vatId, ?string $suggested, ?string $ask) {
    expect(TaxStatus::suggest($status, $country, $vatId, 'BA'))->toBe(['status' => $suggested, 'ask' => $ask]);
})->with([
    'fits' => ['domestic', 'BA', null, null, null],
    'own country' => ['eu_business', 'BA', null, 'domestic', null],
    'EU with a number' => ['domestic', 'DE', 'de 999 999 999', 'eu_business', null],
    'EU without a number' => ['domestic', 'DE', null, null, 'vat_id'],
    'EU with a wrong number' => ['domestic', 'DE', 'DE12', null, 'vat_id'],
    'outside the EU' => ['domestic', 'RS', '123456789', null, 'kind'],
    'private person with a number' => ['private', 'DE', 'DE999999999', 'eu_business', null],
    'private person' => ['private', 'DE', null, null, null],
    'exempt' => ['exempt', 'DE', 'DE999999999', null, null],
]);

it('lists the clients whose tax status no longer goes with the country of the company (S-1791)', function () {
    $admin = crmUser('admin');
    $make = fn (string $name, string $status, string $country): Company => app(Companies::class)->create([
        'company' => ['name' => $name, 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => $status, 'country_code' => $country], 'address' => ['line1' => 'A 1', 'city' => 'B', 'country_code' => $country],
    ], $admin);
    $make('Home', 'domestic', 'BA');
    $make('German', 'eu_business', 'DE');
    $make('Serbian', 'non_eu_business', 'RS');
    $make('Person', 'private', 'BA');
    $list = fn (string $query = ''): array => [$this->actingAs($admin)->get("/crm/companies{$query}")->assertOk()->inertiaProps('misfits'), array_column($this->get("/crm/companies{$query}")->inertiaProps('companies.data'), 'name')];
    expect($list('?tax=check'))->toBe([0, ['German', 'Home', 'Person', 'Serbian']]);

    // The company moves to Germany.
    $this->tenant->update(['country_code' => 'DE']);
    app(TenantContext::class)->set($this->tenant);
    expect($list())->toBe([2, ['German', 'Home', 'Person', 'Serbian']])->and($list('?tax=check'))->toBe([2, ['German', 'Home']]);

    // Whoever does not keep the tax data is not told.
    expect($this->actingAs(crmUser('project_lead'))->get('/crm/companies?tax=check')->inertiaProps('misfits'))->toBe(0);
});

it('keeps the telephone number of a contact as it was typed, also over the API (S-1859)', function (string $typed) {
    $contact = ['last_name' => 'Example', 'email' => 'erika@example.test', 'phone' => $typed];
    $this->withToken(app(ApiTokens::class)->create(crmUser('admin'), 't', ['crm:read', 'crm:write'], 30)['secret']);
    $made = $this->postJson('/api/v1/crm/companies', companyInput(['contacts' => [$contact]]))->assertCreated()->assertJsonPath('contacts.0.phone', $typed)->json();
    $this->getJson("/api/v1/crm/companies/{$made['id']}")->assertOk()->assertJsonPath('contacts.0.phone', $typed);
    $this->putJson("/api/v1/crm/companies/{$made['id']}", array_diff_key(companyInput(['name' => 'Another name']), ['contacts' => 1]))->assertOk()->assertJsonPath('contacts.0.phone', $typed);
    expect(Contact::query()->sole()->phone)->toBe($typed);
})->with(['033 123 456 / 061 222 333', '0711/12 34-56 (mornings)', '2125550123 ext. 12', 'over the switchboard']);

it('gives the logo and the tax certificate of a customer over the API (S-1872)', function () {
    $user = crmUser('admin');
    $this->actingAs($user)->post('/crm/companies', companyInput());
    $company = Company::query()->sole();
    $api = function (string $scope) use ($user) {
        $secret = app(ApiTokens::class)->create($user, 't', [$scope], 30)['secret'];
        app('auth')->forgetGuards();

        return $this->withToken($secret);
    };
    $logo = "/api/v1/crm/companies/{$company->id}/logo";
    $api('crm:read')->getJson($logo)->assertNotFound();
    $this->actingAs($user)->post("/crm/companies/{$company->id}/logo", ['logo' => UploadedFile::fake()->createWithContent('a.png', companyLogoPng())])->assertSessionHasNoErrors();
    $api('crm:read')->get($logo)->assertOk()->assertHeader('Content-Type', 'image/png');
    $api('invoices:read')->getJson($logo)->assertForbidden();

    $paper = ['number' => 'X-1', 'reason' => 'Resale', 'valid_from' => '2026-01-01'];
    $of = "/api/v1/crm/companies/{$company->id}/certificates";
    $none = $api('crm:write')->postJson($of, $paper)->assertCreated()->json('id');
    $with = $api('crm:write')->post($of, [...$paper, 'file' => UploadedFile::fake()->createWithContent('proof.png', companyLogoPng())], ['Accept' => 'application/json'])->assertCreated()->json('id');
    expect($api('crm:read')->get("{$of}/{$with}/file")->assertOk()->streamedContent())->toStartWith("\x89PNG");
    $api('crm:read')->getJson("{$of}/{$none}/file")->assertNotFound();
});

it('names a person in charge of a customer, and a list of those whose person has left (S-2002)', function () {
    $this->actingAs($by = crmUser('controller'))->post('/crm/companies', companyInput());
    $company = Company::query()->sole();
    $selma = crmUser('employee');
    $save = fn (?string $id) => $this->put("/crm/companies/{$company->id}", companyInput(['contacts' => [], 'account_owner_id' => $id]));
    $portal = User::factory()->create(['user_type' => 'portal']);
    $save($portal->id)->assertSessionHasErrors('account_owner_id');
    $save($selma->id)->assertSessionHasNoErrors();
    $this->get("/crm/companies/{$company->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('company.account_owner', $selma->name));
    $this->get('/crm/companies')->assertInertia(fn (AssertableInertia $p) => $p->where('left', 0));
    expect(app(CompanyDirectory::class)->owner($company->id)?->id)->toBe($selma->id);

    $selma->forceFill(['deactivated_at' => now()])->save();
    expect(app(CompanyDirectory::class)->owner($company->id))->toBeNull();
    $this->get("/crm/companies/{$company->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('company.account_owner', null)->where('company.account_owner_id', $selma->id));
    $this->get('/crm/companies?owner=left')->assertInertia(fn (AssertableInertia $p) => $p->where('left', 1)->where('orphans', true)->has('companies.data', 1));
    // Another change does not take the customer off that list, a new person does.
    $save($selma->id)->assertSessionHasNoErrors();
    $save($by->id)->assertSessionHasNoErrors();
    $this->get('/crm/companies')->assertInertia(fn (AssertableInertia $p) => $p->where('left', 0));
    $this->actingAs(crmUser('project_lead'))->put("/crm/companies/{$company->id}", companyInput())->assertForbidden();
});
