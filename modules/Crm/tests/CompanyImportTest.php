<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\I18n\Locales;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Support\TableFile;
use Illuminate\Http\UploadedFile;
use Modules\Crm\Domain\Address;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\CompanyTaxProfile;
use Modules\Crm\Domain\Contact;
use Modules\Crm\Http\CompanyImport;
use Modules\Crm\Http\CompanyImportController;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/*
 * S-1753: clients from a CSV file: check, then only the valid new ones. Synthetic data only.
 */

beforeEach(function () {
    $this->tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM', 'timezone' => 'Europe/Sarajevo', 'default_locale' => 'bs']);
    app(TenantModules::class)->enable('crm');
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    $this->controller = ciUser('controller');
    $this->actingAs($this->controller);
});

function ciUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

function ciFile(string ...$lines): UploadedFile
{
    return UploadedFile::fake()->createWithContent('clients.csv', implode("\r\n", $lines)."\r\n");
}

const CI_HEAD = 'name;line1;city;country_code;vat_id';

/** @param array<string, mixed> $more */
function ciSend(UploadedFile $file, array $more = [])
{
    return test()->post('/crm/companies/import', ['file' => $file, ...$more]);
}

/**
 * @param  array<string, mixed>  $more
 * @return array<string, mixed>
 */
function ciCheck(UploadedFile $file, array $more = []): array
{
    ciSend($file, ['preview' => '1', ...$more])->assertSessionHasNoErrors()->assertRedirect();

    return session('inertia.flash_data')['companyImport'];
}

it('shows new, double and faulty rows with the reason and saves nothing', function () {
    ciSend(ciFile(CI_HEAD, 'Known d.o.o.;Ulica 1;Travnik;BA;236999999999'))->assertSessionHasNoErrors();
    Company::query()->sole()->update(['status' => 'archived']);
    $audit = AuditEntry::query()->count();

    $result = ciCheck(ciFile(
        CI_HEAD,
        'New d.o.o.;Ulica 2;Zenica;BA;',
        ' KNOWN  d.o.o. ;Ulica 9;Zenica;BA;',
        'Other name;Ulica 9;Zenica;BA;236 999 999 999',
        'New D.O.O.;Ulica 3;Zenica;BA;',
        ';;Zenica;BA;12',
        'Shifted;Ulica 4;Zenica;BA;;more',
        'Beispiel GmbH;Teststr. 1;Stuttgart;de;DE 999 999 999',
    ));

    $at = array_map(fn (array $i): string => "{$i['row']}:{$i['status']}", $result['items']);
    expect($result)->toMatchArray(['rows' => 7, 'created' => 0, 'new' => 2, 'double' => 3, 'failed' => 2])
        ->and($at)->toEqualCanonicalizing(['2:new', '3:double', '4:double', '5:double', '6:error', '7:error', '8:new']);
    $items = array_column($result['items'], null, 'row');
    expect($items[2])->toMatchArray(['name' => 'New d.o.o.', 'city' => 'Zenica', 'country_code' => 'BA', 'tax_status' => 'domestic', 'messages' => []])
        ->and($items[8]['tax_status'])->toBe('eu_business')
        ->and($items[3]['messages'])->toBe([__('crm:import.double.name', ['number' => 'C-00001'])])
        ->and($items[4]['messages'])->toBe([__('crm:import.double.vat_id', ['number' => 'C-00001'])])
        ->and($items[5]['messages'])->toBe([__('crm:import.double.row', ['row' => 2])])
        ->and($items[6]['messages'])->toHaveCount(3)->toContain(__('crm:errors.vat_id_format'))
        ->and($items[7]['messages'])->toBe([__('crm:import.error.cells')])
        ->and(Company::query()->count())->toBe(1)
        ->and(AuditEntry::query()->count())->toBe($audit);
});

it('creates only the valid new clients, as by hand, and the audit log says how many', function () {
    app(Settings::class)->save('crm', ['payment_days' => 21, 'prospect_retention_months' => 12, 'vat_check' => false], $this->controller);
    app()->forgetScopedInstances();
    $file = fn () => ciFile(
        CI_HEAD.';email;last_name',
        'First d.o.o.;Ulica 1;Travnik;BA;236999999999;Office@First.test;',
        'Faulty;;Travnik;BA;;;',
        'Second GmbH;Teststr. 1;Stuttgart;DE;DE999999999;erika@second.test;Example',
        'first d.o.o.;Ulica 5;Zenica;BA;;;',
    );
    ciSend($file())->assertSessionHasNoErrors()->assertRedirect();

    $first = Company::query()->where('name', 'First d.o.o.')->sole();
    expect(Company::query()->orderBy('number')->pluck('name', 'number')->all())->toBe(['C-00001' => 'First d.o.o.', 'C-00002' => 'Second GmbH'])
        ->and($first->only(['kind', 'status', 'document_locale', 'currency', 'payment_days', 'einvoice_format', 'legal_name']))
        ->toBe(['kind' => 'customer', 'status' => 'active', 'document_locale' => 'bs', 'currency' => 'BAM', 'payment_days' => 21, 'einvoice_format' => 'pdf', 'legal_name' => null])
        ->and(CompanyTaxProfile::query()->where('company_id', $first->id)->sole()->only(['tax_status', 'country_code', 'vat_id', 'tax_number']))
        ->toBe(['tax_status' => 'domestic', 'country_code' => 'BA', 'vat_id' => '236999999999', 'tax_number' => null])
        ->and(Address::query()->where('owner_id', $first->id)->sole()->only(['line1', 'line2', 'city', 'country_code']))
        ->toBe(['line1' => 'Ulica 1', 'line2' => null, 'city' => 'Travnik', 'country_code' => 'BA'])
        // An address without a person is kept under the name of the client, as for a prospect.
        ->and(Contact::query()->where('company_id', $first->id)->sole()->only(['last_name', 'email_normalized', 'invoice_recipient']))
        ->toBe(['last_name' => 'First d.o.o.', 'email_normalized' => 'office@first.test', 'invoice_recipient' => true])
        ->and(AuditEntry::query()->where('action', 'crm.company.created')->count())->toBe(2)
        ->and(AuditEntry::query()->where('action', 'crm.company.imported')->sole()->context)->toBe('{"count":2}');

    // Sent twice: nothing doubles, and what is there stays as it is.
    $first->update(['payment_days' => 60]);
    ciSend($file())->assertSessionHasNoErrors();
    expect(Company::query()->count())->toBe(2)->and($first->refresh()->payment_days)->toBe(60)->and($first->updated_at)->not->toBeNull();
});

it('reads the columns a person chose and offers those it knows by their heading', function () {
    $file = fn () => ciFile("Firma,Name,Billing extra,Street and number,City,VAT ID,Kontakt\t", '"\'=SUM(1)",Alias,x,"Weg 1, back",Ort,,"Muster"');

    // The headings are those of the form in the language of the person.
    $guess = ciCheck($file());
    expect($guess['columns'])->toBe(['Firma', 'Name', 'Billing extra', 'Street and number', 'City', 'VAT ID', 'Kontakt'])
        ->and($guess['mapping'])->toBe(['name' => 1, 'line1' => 3, 'city' => 4, 'vat_id' => 5]);

    ciSend($file(), ['mapping' => ['name' => '0', 'line1' => '3', 'city' => '4', 'last_name' => '6', 'vat_id' => '']])->assertSessionHasNoErrors();
    expect(Company::query()->sole()->name)->toBe('=SUM(1)')
        ->and(Address::query()->sole()->line1)->toBe('Weg 1, back')
        ->and(Contact::query()->sole()->last_name)->toBe('Muster');
});

it('takes only fields a file may fill', function (array $mapping) {
    ciSend(ciFile(CI_HEAD, 'A;B;C;BA;'), ['mapping' => $mapping])->assertSessionHasErrors();
    expect(Company::query()->count())->toBe(0);
})->with([
    'a number' => [['name' => '0', 'number' => '1']],
    'a tenant' => [['tenant_id' => '0']],
    'no column' => [['name' => 'x']],
    'a column below zero' => [['name' => '-1']],
    'no list' => [['name' => ['0']]],
]);

it('guesses no tax status of a foreign client without a VAT ID', function () {
    $result = ciCheck(ciFile(CI_HEAD, 'Abroad;Weg 1;Ort;DE;', 'Overseas;Road 1;Town;US;', 'With number;Weg 1;Beograd;RS;123456789'));

    expect($result)->toMatchArray(['new' => 1, 'failed' => 2])
        ->and(array_column($result['items'], 'messages', 'row')[2])->toBe([__('crm:import.error.tax_unknown')])
        ->and(array_column($result['items'], 'tax_status', 'row')[4])->toBe('non_eu_business');
});

it('refuses a file that is too large, has too many rows or is no such CSV', function (Closure $file) {
    ciSend($file())->assertSessionHasErrors('file');
    expect(Company::query()->count())->toBe(0);
})->with([
    'too large' => [fn () => UploadedFile::fake()->create('c.csv', TableFile::MAX_KILOBYTES + 1)],
    'too many rows' => [fn () => ciFile(CI_HEAD, ...array_map(fn (int $i): string => "C{$i};A;B;BA;", range(1, CompanyImport::MAX_ROWS + 1)))],
    'too many columns' => [fn () => ciFile(implode(';', array_map(fn (int $i): string => "h{$i}", range(1, 61))), 'a')],
    'no rows' => [fn () => ciFile(CI_HEAD)],
    'nothing' => [fn () => ciFile('')],
    'not UTF-8' => [fn () => ciFile(CI_HEAD, "Gr\xFCn;b;c;BA;")],
    'binary' => [fn () => ciFile(CI_HEAD, "a\0;b;c;BA;")],
    'separators alone' => [fn () => ciFile(str_repeat(';', 150_000))],
]);

it('shows at most 100 rows of a kind and counts all of them', function () {
    $result = ciCheck(ciFile(CI_HEAD, ...array_map(fn (int $i): string => "C{$i};A;B;BA;", range(1, 120))));

    expect($result['new'])->toBe(120)->and($result['items'])->toHaveCount(100);
});

it('is only for who may create clients', function (string $role) {
    $this->actingAs(ciUser($role));

    ciSend(ciFile(CI_HEAD, 'A;B;C;BA;'))->assertForbidden();
    ciSend(ciFile(CI_HEAD, 'A;B;C;BA;'), ['preview' => '1'])->assertForbidden();
    expect(Company::query()->count())->toBe(0);
})->with(['employee', 'project_lead']);

it('needs the right for tax data and for contacts as the form does', function () {
    $roles = app(RoleManager::class);
    $role = Role::query()->where('key', 'project_lead')->firstOrFail();
    $roles->revokePermissions($role, ['crm.contacts.manage']);
    $roles->grant($role, ['crm.manage']);
    $this->actingAs(ciUser('project_lead'));
    ciSend(ciFile(CI_HEAD, 'A;B;C;BA;'), ['preview' => '1'])->assertForbidden();

    $roles->grant($role, ['crm.tax_profile.manage']);
    $this->actingAs(ciUser('project_lead'));
    // Without the right the column is not offered; asked for all the same it is refused.
    expect(ciCheck(ciFile(CI_HEAD.';email', 'A;B;C;BA;;a@example.test'))['mapping'])->not->toHaveKey('email');
    ciSend(ciFile(CI_HEAD.';email', 'A;B;C;BA;;a@example.test'), ['mapping' => ['name' => '0', 'line1' => '1', 'city' => '2', 'email' => '5']])->assertForbidden();
    expect(Company::query()->count())->toBe(0);
});

it('works over the API with the write scope', function () {
    $call = function (array $scopes) {
        $secret = app(ApiTokens::class)->create($this->controller, 't', $scopes, 30)['secret'];
        app('auth')->forgetGuards();

        return $this->withToken($secret)->withHeader('Accept', 'application/json');
    };
    $file = fn () => ciFile(CI_HEAD, 'Good;Ulica 1;Travnik;BA;', 'Bad;;Travnik;BA;');

    $call(['crm:read'])->post('/api/v1/crm/companies/import', ['file' => $file()])->assertForbidden();
    $call(['crm:write'])->post('/api/v1/crm/companies/import', ['file' => $file(), 'preview' => '1'])->assertOk()->assertJson(['rows' => 2, 'created' => 0, 'new' => 1, 'failed' => 1, 'mapping' => ['name' => 0]]);
    expect(Company::query()->count())->toBe(0);
    $call(['crm:write'])->post('/api/v1/crm/companies/import', ['file' => $file()])->assertOk()->assertJson(['created' => 1, 'failed' => 1]);
    expect(Company::query()->sole()->name)->toBe('Good');
    $call(['crm:write'])->post('/api/v1/crm/companies/import', ['file' => ciFile(CI_HEAD)])->assertUnprocessable()->assertJsonValidationErrors('file');
});

it('commits 50 rows at a time, says how many were created when it stops, and goes on when the file is sent again', function () {
    $file = fn () => ciFile(CI_HEAD, ...array_map(fn (int $i): string => "C{$i};A;B;BA;", range(1, 70)));
    $broken = true;
    Company::creating(function (Company $company) use (&$broken): void {
        throw_if($broken && $company->name === 'C60', RuntimeException::class, 'Synthetic failure');
    });

    ciSend($file())->assertSessionHasErrors(['file' => __('crm:import.stopped', ['created' => 50])]);
    $counts = fn (): array => AuditEntry::query()->where('action', 'crm.company.imported')->orderBy('seq')->pluck('context')->all();
    expect(Company::query()->count())->toBe(50)->and($counts())->toBe(['{"count":50}']);

    $broken = false;
    ciSend($file())->assertSessionHasNoErrors();
    expect(Company::query()->count())->toBe(70)
        ->and(Company::query()->distinct()->count('name'))->toBe(70)
        ->and($counts())->toBe(['{"count":50}', '{"count":20}']);
});

it('answers over the API what was created before the import stopped', function () {
    $secret = app(ApiTokens::class)->create($this->controller, 't', ['crm:write'], 30)['secret'];
    app('auth')->forgetGuards();
    Company::creating(function (Company $company): void {
        throw_if($company->name === 'C60', RuntimeException::class, 'Synthetic failure');
    });

    $this->withToken($secret)->withHeader('Accept', 'application/json')
        ->post('/api/v1/crm/companies/import', ['file' => ciFile(CI_HEAD, ...array_map(fn (int $i): string => "C{$i};A;B;BA;", range(1, 70)))])
        ->assertOk()->assertJson(['rows' => 70, 'created' => 50, 'new' => 50, 'stopped' => true]);
});

it('refuses contacts without the right before a row is created', function () {
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['crm.contacts.manage']);
    $this->actingAs(ciUser('controller'));
    $rows = array_map(fn (int $i): string => "C{$i};A;B;BA;;".($i === 60 ? 'a@example.test' : ''), range(1, 60));

    ciSend(ciFile(CI_HEAD.';email', ...$rows), ['mapping' => ['name' => '0', 'line1' => '1', 'city' => '2', 'email' => '5']])->assertForbidden();
    expect(Company::query()->count())->toBe(0);
});

it('takes no text that is no VAT ID for a business abroad', function (string $vatId, string $country, string $message) {
    $result = ciCheck(ciFile(CI_HEAD, "Abroad;Weg 1;Ort;{$country};{$vatId}"));

    expect($result)->toMatchArray(['new' => 0, 'failed' => 1])->and($result['items'][0]['messages'])->toBe([__($message)]);
})->with([
    'a dash' => ['-', 'RS', 'crm:import.error.tax_unknown'],
    'a word for none' => ['NEMA', 'RS', 'crm:errors.vat_id_format'],
    'a dash in the EU' => ['--', 'DE', 'crm:import.error.tax_unknown'],
    'a word in the EU' => ['none', 'DE', 'crm:errors.vat_id_format'],
]);

it('refuses a file with a quote that is not closed and names the line', function (int $line, string ...$lines) {
    ciSend(ciFile(CI_HEAD, ...$lines), ['preview' => '1'])->assertSessionHasErrors(['file' => __('core:table.quote', ['line' => $line])]);
})->with([
    'to the end of the file' => [3, 'A;S;T;BA;', '"B;S;T;BA;', 'C;S;T;BA;', 'D;S;T;BA;'],
    'to the next quote' => [2, '"A;S;T;BA;', '"B";S;T;BA;', 'C;S;T;BA;'],
    'inside a quoted cell' => [2, '"Firm "X" d.o.o.";S;T;BA;', 'C;S;T;BA;'],
]);

it('reads quotes as a spreadsheet writes them', function () {
    $result = ciCheck(ciFile(CI_HEAD, '"Firm ""X""" ;"Street 1', 'second line";T;BA;', 'Pipe 5" d.o.o.;S;T;BA;', '"";S;T;BA;', ' "B";S;T;BA;""'));

    expect($result)->toMatchArray(['rows' => 4, 'new' => 3, 'failed' => 1])
        ->and(array_column($result['items'], 'name', 'row'))->toEqualCanonicalizing([2 => 'Firm "X"', 3 => 'Pipe 5" d.o.o.', 4 => '', 5 => 'B']);
});

it('says how clients without a tax status were taken', function () {
    $result = ciCheck(ciFile(CI_HEAD.';tax_status', 'Home;S;T;BA;;', 'Private;S;T;BA;;private', 'Germany;S;T;DE;DE999999999;', 'Serbia;S;T;RS;123456789;', 'Faulty;;T;BA;;'));

    expect($result['tax_statuses'])->toBe(['domestic' => 1, 'private' => 1, 'eu_business' => 1, 'non_eu_business' => 1])
        ->and($result['tax_assumed'])->toBe(3);
});

it('takes an empty cell of a country column for an error, not for the own country', function () {
    $result = ciCheck(ciFile(CI_HEAD, 'A;S;T;;'));

    expect($result)->toMatchArray(['new' => 0, 'failed' => 1])->and($result['items'][0]['messages'])->toHaveCount(1)
        ->and(ciCheck(ciFile('name;line1;city', 'A;S;T'))['new'])->toBe(1);
});

it('gives a token without the read scope no number of a client that exists', function () {
    ciSend(ciFile(CI_HEAD, 'Known;S;T;BA;'))->assertSessionHasNoErrors();
    $message = function (array $scopes): array {
        $secret = app(ApiTokens::class)->create($this->controller, 't', $scopes, 30)['secret'];
        app('auth')->forgetGuards();

        return $this->withToken($secret)->withHeader('Accept', 'application/json')
            ->post('/api/v1/crm/companies/import', ['file' => ciFile(CI_HEAD, 'Known;S;T;BA;'), 'preview' => '1'])->assertOk()->json('items.0.messages');
    };

    expect($message(['crm:write']))->toBe([__('crm:import.double.known')])
        ->and($message(['crm:read', 'crm:write']))->toBe([__('crm:import.double.name', ['number' => 'C-00001'])]);
});

it('imports clients also where the organization has a language nobody has read (S-1773, review)', function () {
    config(['i18n.locales' => ['bs', 'en', 'de', 'ar']]);
    app()->forgetInstance(Locales::class);
    $this->tenant->update(['default_locale' => 'ar']);
    app()->forgetScopedInstances();
    ciSend(ciFile(CI_HEAD, 'First d.o.o.;Ulica 1;Travnik;BA;'))->assertSessionHasNoErrors();
    expect(Company::query()->sole()->document_locale)->toBe('bs');
});

it('takes the same list as a spreadsheet, with numbers and leading zeros as they look (S-1795)', function () {
    $book = new Spreadsheet;
    $sheet = $book->getActiveSheet();
    $sheet->fromArray([explode(';', 'name;line1;postal_code;city;country_code;vat_id'), ['First d.o.o.', 'Ulica 1', 72270, 'Travnik', 'BA', null], ['Second GmbH', 'Teststr. 1', null, 'Dresden', 'DE', 'DE999999999']]);
    $sheet->setCellValueExplicit('F2', '036999999999', 's');
    $sheet->setCellValueExplicit('C3', '01067', 's');
    ob_start();
    (new Xlsx($book))->save('php://output');
    $file = UploadedFile::fake()->createWithContent('clients.xlsx', (string) ob_get_clean());

    expect(ciCheck($file))->toMatchArray(['rows' => 2, 'new' => 2, 'failed' => 0]);
    ciSend($file)->assertSessionHasNoErrors()->assertRedirect();
    expect(Company::query()->orderBy('number')->pluck('name')->all())->toBe(['First d.o.o.', 'Second GmbH'])
        ->and(Address::query()->orderBy('city')->pluck('postal_code')->all())->toBe(['01067', '72270'])
        ->and(CompanyTaxProfile::query()->whereNotNull('vat_id')->orderBy('vat_id')->pluck('vat_id')->all())->toBe(['036999999999', 'DE999999999']);
});

it('names every field it takes in the description of the API (review of 0.26)', function () {
    expect(CompanyImportController::FIELDS)->toBe(array_keys(CompanyImport::FIELDS));
});
