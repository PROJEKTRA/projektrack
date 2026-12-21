<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\Role;
use App\Models\StoredFile;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Bank\Domain\Accounts;
use Modules\Bank\Domain\BankAccount;
use Modules\Bank\Domain\BankStatement;
use Modules\Bank\Domain\BankTransaction;
use Modules\Bank\Domain\Camt053;
use Modules\Bank\Domain\StatementRefused;
use Modules\Bank\Domain\Statements;

/*
 * S-1727: bank accounts and the import of statements in the format CAMT.053. Synthetic data only.
 */

const BANK_IBAN = 'DE89 3704 0044 0532 0130 00';

beforeEach(function () {
    Storage::fake('local');
    app(TenantModules::class)->enable('bank');
    $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->admin, Role::query()->where('key', 'admin')->firstOrFail());
    app()->forgetScopedInstances();
    $this->withSession(['auth.password_confirmed_at' => time()]);
});

/**
 * One entry of a statement as a test writes it.
 *
 * @param  array<string, string|null>  $more
 */
function camtEntry(string $amount, string $mark = 'CRDT', string $day = '2026-11-03', ?string $ref = null, string $text = 'Payment INV-2026-0007', array $more = []): string
{
    $reference = $ref !== null ? "<AcctSvcrRef>{$ref}</AcctSvcrRef>" : '';
    $reversal = $more['reversal'] ?? 'false';
    $party = $mark === 'CRDT' ? 'Dbtr' : 'Cdtr';
    $currency = $more['currency'] ?? 'EUR';

    return "<Ntry><NtryRef>1</NtryRef><Amt Ccy=\"{$currency}\">{$amount}</Amt><CdtDbtInd>{$mark}</CdtDbtInd><RvslInd>{$reversal}</RvslInd><Sts>BOOK</Sts>"
        ."<BookgDt><Dt>{$day}</Dt></BookgDt><ValDt><Dt>{$day}</Dt></ValDt>{$reference}"
        ."<NtryDtls><TxDtls><RltdPties><{$party}><Nm>Synthetic Customer GmbH</Nm></{$party}><{$party}Acct><Id><IBAN>GB82WEST12345698765432</IBAN></Id></{$party}Acct></RltdPties>"
        ."<RmtInf><Ustrd>{$text}</Ustrd></RmtInf></TxDtls></NtryDtls></Ntry>";
}

/**
 * A statement file.
 *
 * @param  list<string>  $entries
 */
function camt(array $entries, string $id = 'ST-1', ?string $opening = '1000.00', ?string $closing = '1119.00', string $from = '2026-11-01', string $to = '2026-11-30', string $iban = 'DE89370400440532013000', string $currency = 'EUR', string $doctype = ''): string
{
    $balance = static fn (string $code, string $amount, string $day): string => "<Bal><Tp><CdOrPrtry><Cd>{$code}</Cd></CdOrPrtry></Tp><Amt Ccy=\"{$currency}\">".ltrim($amount, '-').'</Amt><CdtDbtInd>'.(str_starts_with($amount, '-') ? 'DBIT' : 'CRDT')."</CdtDbtInd><Dt><Dt>{$day}</Dt></Dt></Bal>";

    return '<?xml version="1.0" encoding="UTF-8"?>'.$doctype.'<Document xmlns="urn:iso:std:62:20022:tech:xsd:camt.053.001.02"><BkToCstmrStmt><GrpHdr><MsgId>M1</MsgId></GrpHdr>'
        ."<Stmt><Id>{$id}</Id><Acct><Id><IBAN>{$iban}</IBAN></Id><Ccy>{$currency}</Ccy></Acct>"
        .($opening !== null ? $balance('OPBD', $opening, $from) : '').($closing !== null ? $balance('CLBD', $closing, $to) : '')
        .implode('', $entries).'</Stmt></BkToCstmrStmt></Document>';
}

function bankFile(string $xml, string $name = 'statement.xml'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $xml);
}

function bankAccount(string $iban = BANK_IBAN, string $currency = 'EUR'): BankAccount
{
    return app(Accounts::class)->create(['name' => 'Main account', 'currency' => $currency, 'iban' => $iban], test()->admin);
}

/** @return array{statements: int, added: int, duplicates: int} */
function importCamt(BankAccount $account, string $xml): array
{
    return app(Statements::class)->import($account, bankFile($xml), test()->admin);
}

function refusal(callable $do): string
{
    try {
        $do();
    } catch (StatementRefused $refused) {
        return $refused->reason;
    }

    return 'none';
}

it('reads signed amounts, days, parties, references and balances as integer minor units', function () {
    $parsed = Camt053::parse(camt([
        camtEntry('119.00', 'CRDT', '2026-11-03', 'REF-1'),
        camtEntry('40.50', 'DBIT', '2026-11-04', 'REF-2', 'Rent', ['reversal' => 'true']),
    ], closing: '1078.50'));

    expect($parsed)->toHaveCount(1)
        ->and($parsed[0]['iban'])->toBe('DE89370400440532013000')
        ->and($parsed[0]['opening_minor'])->toBe(100000)
        ->and($parsed[0]['closing_minor'])->toBe(107850)
        ->and($parsed[0]['entries'][0])->toMatchArray(['amount_minor' => 11900, 'bank_ref' => 'REF-1', 'booked_on' => '2026-11-03', 'reversal' => false, 'counterparty_name' => 'Synthetic Customer GmbH', 'reference' => 'Payment INV-2026-0007'])
        ->and($parsed[0]['entries'][1])->toMatchArray(['amount_minor' => -4050, 'reversal' => true, 'counterparty_iban' => 'GB82WEST12345698765432']);
});

it('reads a currency without minor units and refuses an amount that has more digits than the currency', function () {
    $yen = Camt053::parse(camt([camtEntry('1500', 'CRDT', '2026-11-03', null, 'x', ['currency' => 'JPY'])], opening: null, closing: null, currency: 'JPY'));
    expect($yen[0]['entries'][0]['amount_minor'])->toBe(1500);

    expect(refusal(fn () => Camt053::parse(camt([camtEntry('10.505')], opening: null, closing: null))))->toBe('entry_amount');
    expect(refusal(fn () => Camt053::parse(camt([camtEntry('1,50')], opening: null, closing: null))))->toBe('entry_amount');
});

it('refuses a document type declaration, text that is not XML and XML that is not a statement', function () {
    $entity = '<!DOCTYPE d [<!ENTITY x SYSTEM "file:///etc/passwd">]>';
    expect(refusal(fn () => Camt053::parse(camt([camtEntry('1.00')], doctype: $entity))))->toBe('doctype')
        ->and(refusal(fn () => Camt053::parse('not xml at all')))->toBe('not_camt')
        ->and(refusal(fn () => Camt053::parse('<a><b/></a>')))->toBe('not_camt')
        ->and(refusal(fn () => Camt053::parse('')))->toBe('file_size')
        ->and(refusal(fn () => Camt053::parse(camt([camtEntry('1.00')]).'<broken')))->toBe('not_camt');
});

it('adds an account with a checked IBAN, keeps it encrypted and refuses the same account twice', function () {
    $account = bankAccount();
    expect($account->iban())->toBe('DE89370400440532013000')
        ->and($account->iban_enc)->not->toContain('DE89')
        ->and(fn () => bankAccount('de89 3704 0044 0532 0130 00'))->toThrow(ValidationException::class)
        ->and(fn () => bankAccount('DE89 3704 0044 0532 0130 01'))->toThrow(ValidationException::class)
        ->and(fn () => app(Accounts::class)->create(['name' => 'X', 'currency' => 'ZZZ', 'iban' => 'GB82 WEST 1234 5698 7654 32'], $this->admin))->toThrow(ValidationException::class);

    $domestic = app(Accounts::class)->create(['name' => 'Local', 'currency' => 'BAM', 'domestic_number' => '1290079401028494'], $this->admin);
    expect($domestic->iban())->toBeNull()->and($domestic->domestic_number)->toBe('1290079401028494');
});

it('imports a statement and checks the balances against its entries', function () {
    $account = bankAccount();
    $result = importCamt($account, camt([camtEntry('119.00', 'CRDT', '2026-11-03', 'REF-1')]));

    expect($result)->toBe(['statements' => 1, 'added' => 1, 'duplicates' => 0])
        ->and(BankTransaction::query()->count())->toBe(1)
        ->and(BankTransaction::query()->firstOrFail()->amount_minor)->toBe(11900)
        ->and(BankStatement::query()->firstOrFail()->closing_minor)->toBe(111900)
        ->and(StoredFile::query()->where('context', 'bank_statements')->count())->toBe(1);
});

it('refuses a statement whose entries do not add up and leaves nothing behind', function () {
    $account = bankAccount();
    $files = StoredFile::query()->count();

    expect(refusal(fn () => importCamt($account, camt([camtEntry('119.00')], closing: '1120.00'))))->toBe('balance_mismatch')
        ->and(BankStatement::query()->count())->toBe(0)
        ->and(BankTransaction::query()->count())->toBe(0)
        ->and(StoredFile::query()->count())->toBe($files);
});

it('takes the same file twice without a second transaction', function () {
    $account = bankAccount();
    $xml = camt([camtEntry('119.00', 'CRDT', '2026-11-03', 'REF-1')]);
    importCamt($account, $xml);

    expect(importCamt($account, $xml))->toBe(['statements' => 0, 'added' => 0, 'duplicates' => 1])
        ->and(BankTransaction::query()->count())->toBe(1)
        ->and(BankStatement::query()->count())->toBe(1);
});

it('keeps two identical payments of one day when the bank gave no reference', function () {
    $account = bankAccount();
    importCamt($account, camt([camtEntry('50.00'), camtEntry('50.00')], closing: '1100.00'));

    expect(BankTransaction::query()->count())->toBe(2);
});

it('refuses a statement that does not follow the balance of the one before and takes one that does', function () {
    $account = bankAccount();
    importCamt($account, camt([camtEntry('119.00')], 'ST-1'));

    expect(refusal(fn () => importCamt($account, camt([camtEntry('10.00')], 'ST-2', '1200.00', '1210.00', '2026-12-01', '2026-12-31'))))->toBe('balance_gap');
    importCamt($account, camt([camtEntry('10.00', day: '2026-12-02')], 'ST-2', '1119.00', '1129.00', '2026-12-01', '2026-12-31'));
    expect(BankStatement::query()->count())->toBe(2);
});

it('takes an older statement later when it fits both neighbours and refuses it when it does not', function () {
    $account = bankAccount();
    importCamt($account, camt([camtEntry('10.00', day: '2026-12-02')], 'ST-2', '1119.00', '1129.00', '2026-12-01', '2026-12-31'));

    expect(refusal(fn () => importCamt($account, camt([camtEntry('100.00')], 'ST-1', '1000.00', '1100.00'))))->toBe('balance_gap');
    importCamt($account, camt([camtEntry('119.00')], 'ST-1'));
    expect(BankStatement::query()->count())->toBe(2);
});

it('takes a statement without balances as it is', function () {
    $account = bankAccount();
    importCamt($account, camt([camtEntry('119.00')], opening: null, closing: null));

    expect(BankStatement::query()->firstOrFail()->closing_minor)->toBeNull()->and(BankTransaction::query()->count())->toBe(1);
});

it('refuses a statement of another account, another currency, an overlap and a changed statement under the same number', function () {
    $account = bankAccount();
    $xml = camt([camtEntry('119.00')]);
    importCamt($account, $xml);

    expect(refusal(fn () => importCamt($account, camt([camtEntry('1.00')], 'ST-9', iban: 'GB82WEST12345698765432'))))->toBe('other_account')
        ->and(refusal(fn () => importCamt($account, camt([camtEntry('1.00', more: [])], 'ST-9', null, null, currency: 'USD'))))->toBe('other_currency')
        ->and(refusal(fn () => importCamt($account, camt([camtEntry('5.00', day: '2026-11-05')], 'ST-3', '1000.00', '1005.00', '2026-11-05', '2026-11-20'))))->toBe('overlap')
        ->and(refusal(fn () => importCamt($account, camt([camtEntry('119.00'), camtEntry('0.00')], 'ST-1', closing: '1119.00', from: '2027-01-01', to: '2027-01-31'))))->toBe('statement_conflict');
});

it('keeps a transaction as the bank reported it: it is never changed or deleted, only matched or ignored', function () {
    $account = bankAccount();
    importCamt($account, camt([camtEntry('119.00')]));
    $fresh = static fn (): BankTransaction => BankTransaction::query()->firstOrFail();

    expect(fn () => $fresh()->update(['amount_minor' => 1]))->toThrow(LogicException::class)
        ->and(fn () => $fresh()->update(['reference' => 'other']))->toThrow(LogicException::class)
        ->and(fn () => $fresh()->delete())->toThrow(LogicException::class);
    $fresh()->update(['status' => 'ignored', 'ignore_reason' => 'private']);
    expect($fresh()->status)->toBe('ignored')->and($fresh()->amount_minor)->toBe(11900);
});

it('shows the accounts and the transactions only to those with the right, and never across tenants', function () {
    $account = bankAccount();
    importCamt($account, camt([camtEntry('119.00')]));

    $employee = User::factory()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($employee, Role::query()->where('key', 'employee')->firstOrFail());
    app()->forgetScopedInstances();
    $this->actingAs($employee)->get('/bank')->assertForbidden();
    $this->actingAs($employee)->get("/bank/accounts/{$account->id}")->assertForbidden();
    $this->actingAs($employee)->post("/bank/accounts/{$account->id}/import", ['file' => bankFile(camt([camtEntry('1.00')]))])->assertForbidden();

    $this->actingAs($this->admin)->get('/bank')->assertOk()->assertInertia(fn ($page) => $page->component('Bank::Accounts', false)->has('accounts', 1)->where('accounts.0.iban', fn ($v) => str_ends_with((string) $v, '3000') && ! str_contains((string) $v, 'DE89')));
    $this->actingAs($this->admin)->get("/bank/accounts/{$account->id}")->assertOk()->assertInertia(fn ($page) => $page->component('Bank::Account', false)->has('transactions', 1)->where('transactions.0.amount', '119.00'));

    $other = Tenant::factory()->withDomain('other.test')->create();
    $foreign = app(TenantContext::class)->run($other, fn () => BankAccount::query()->create(['name' => 'Foreign', 'currency' => 'EUR', 'domestic_number' => '1']));
    expect(BankAccount::query()->count())->toBe(1);
    $this->actingAs($this->admin)->get("/bank/accounts/{$foreign->id}")->assertNotFound();
});

it('imports through the page and tells a refusal in the field', function () {
    $account = bankAccount();

    $this->actingAs($this->admin)->post("/bank/accounts/{$account->id}/import", ['file' => bankFile(camt([camtEntry('119.00')]))])->assertRedirect("/bank/accounts/{$account->id}");
    expect(BankTransaction::query()->count())->toBe(1);

    $this->actingAs($this->admin)->post("/bank/accounts/{$account->id}/import", ['file' => bankFile('not xml')])->assertSessionHasErrors('file');
    $this->actingAs($this->admin)->post("/bank/accounts/{$account->id}/import", ['file' => UploadedFile::fake()->createWithContent('x.exe', 'MZ')])->assertSessionHasErrors('file');
    $this->actingAs($this->admin)->post('/bank/accounts', ['name' => 'Second', 'currency' => 'EUR', 'iban' => 'GB82 WEST 1234 5698 7654 32'])->assertRedirect();
    expect(BankAccount::query()->count())->toBe(2);
});
