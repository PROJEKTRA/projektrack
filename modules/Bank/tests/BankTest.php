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
use Modules\Bank\Domain\Mt940;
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

    expect(refusal(fn () => importCamt($account, camt([camtEntry('10.00', day: '2026-12-02')], 'ST-2', '1200.00', '1210.00', '2026-12-01', '2026-12-31'))))->toBe('balance_gap');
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
        ->and(refusal(fn () => importCamt($account, camt([camtEntry('0.00', day: '2026-12-02')], 'ST-1', '1119.00', '1119.00', '2026-12-01', '2026-12-31'))))->toBe('statement_conflict');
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

// Findings of the security review of slice A: each test below failed before the change.

it('refuses a balance that is present but cannot be read, so the checks are never skipped silently', function () {
    $account = bankAccount();
    $xml = str_replace('<CdtDbtInd>CRDT</CdtDbtInd><Dt><Dt>2026-11-01', '<CdtDbtInd>XXXX</CdtDbtInd><Dt><Dt>2026-11-01', camt([camtEntry('119.00')]));

    expect(refusal(fn () => importCamt($account, $xml)))->toBe('balance_unreadable');
});

it('requires the account number of the file to be the one of the account', function () {
    $account = bankAccount();
    $noIban = str_replace('<Acct><Id><IBAN>DE89370400440532013000</IBAN></Id>', '<Acct><Id></Id>', camt([camtEntry('119.00')]));
    expect(refusal(fn () => importCamt($account, $noIban)))->toBe('other_account');

    $domestic = app(Accounts::class)->create(['name' => 'Local', 'currency' => 'BAM', 'domestic_number' => '1290079401028494'], $this->admin);
    $file = static fn (string $number): string => str_replace('<Acct><Id><IBAN>DE89370400440532013000</IBAN></Id><Ccy>BAM</Ccy>', "<Acct><Id><Othr><Id>{$number}</Id></Othr></Id><Ccy>BAM</Ccy>", camt([camtEntry('119.00', more: ['currency' => 'BAM'])], currency: 'BAM'));
    expect(refusal(fn () => importCamt($domestic, $file('9999999999999999'))))->toBe('other_account')
        ->and(importCamt($domestic, $file('1290 0794 0102 8494'))['added'])->toBe(1);
});

it('keeps every payment when the bank repeats a reference with the same day and amount, and takes the file again without change', function () {
    $account = bankAccount();
    $xml = camt([camtEntry('50.00', 'CRDT', '2026-11-03', 'SAME'), camtEntry('50.00', 'CRDT', '2026-11-03', 'SAME')], closing: '1100.00');
    importCamt($account, $xml);

    expect(BankTransaction::query()->count())->toBe(2)->and(importCamt($account, $xml)['added'])->toBe(0);
});

it('refuses an entry in another currency than the account', function () {
    $account = bankAccount();

    expect(refusal(fn () => importCamt($account, camt([camtEntry('119.00', more: ['currency' => 'JPY'])]))))->toBe('other_currency')
        ->and(BankTransaction::query()->count())->toBe(0);
});

it('refuses a statement nested too deeply inside, with too many statements or entries, and a bad period', function () {
    $deep = str_repeat('<X>', 60).str_repeat('</X>', 60);
    expect(refusal(fn () => Camt053::parse(str_replace('</Stmt>', $deep.'</Stmt>', camt([camtEntry('1.00')], opening: null, closing: null)))))->toBe('too_deep');

    $statements = str_repeat('<Stmt><Id>S</Id><Acct><Ccy>EUR</Ccy></Acct></Stmt>', 401);
    expect(refusal(fn () => Camt053::parse(str_replace('<Stmt>', $statements.'<Stmt>', camt([camtEntry('1.00')], opening: null, closing: null)))))->toBe('too_many_statements');

    expect(refusal(fn () => Camt053::parse(camt([camtEntry('1.00', day: '2026-11-03')], '1', '10.00', '11.00', '2020-01-01', '2026-11-30'))))->toBe('statement_period')
        ->and(refusal(fn () => Camt053::parse(camt([camtEntry('1.00', day: '2099-01-03')], '1', '10.00', '11.00', '2099-01-01', '2099-01-30'))))->toBe('statement_period')
        ->and(refusal(fn () => Camt053::parse(camt([camtEntry('1.00', day: '2026-12-15')], '1', '10.00', '11.00', '2026-11-01', '2026-11-30'))))->toBe('entry_outside');
});

it('stores the file only after the statement passed every check', function () {
    $account = bankAccount();
    $before = StoredFile::query()->count();
    refusal(fn () => importCamt($account, camt([camtEntry('119.00')], closing: '5.00')));
    refusal(fn () => importCamt($account, camt([camtEntry('119.00')], iban: 'GB82WEST12345698765432')));

    expect(StoredFile::query()->count())->toBe($before);
});

it('answers a second account with the same IBAN as a refusal of the field', function () {
    bankAccount();

    $this->actingAs($this->admin)->post('/bank/accounts', ['name' => 'Again', 'currency' => 'EUR', 'iban' => BANK_IBAN])->assertSessionHasErrors('iban');
});

it('keeps the statements and the numbers of an account as they were', function () {
    $account = bankAccount();
    importCamt($account, camt([camtEntry('119.00')]));

    expect(fn () => BankStatement::query()->firstOrFail()->update(['closing_minor' => 1]))->toThrow(LogicException::class)
        ->and(fn () => BankStatement::query()->firstOrFail()->delete())->toThrow(LogicException::class)
        ->and(fn () => BankAccount::query()->firstOrFail()->update(['currency' => 'USD']))->toThrow(LogicException::class)
        ->and(fn () => BankAccount::query()->firstOrFail()->update(['domestic_number' => '1']))->toThrow(LogicException::class)
        ->and(fn () => BankAccount::query()->firstOrFail()->delete())->toThrow(LogicException::class);
    BankAccount::query()->firstOrFail()->update(['name' => 'Renamed', 'active' => false]);
    expect(BankAccount::query()->firstOrFail()->name)->toBe('Renamed');
});

// S-1727, slice B: statements in the format MT940.

/** @param list<string> $lines the lines of the fields between the balances */
function mt940(array $lines, string $opening = 'C261101EUR1000,00', string $closing = 'C261130EUR1119,00', string $account = 'DE89370400440532013000', string $reference = 'STARS'): string
{
    return implode("\r\n", [":20:{$reference}", ":25:{$account}", ':28C:00001/001', ":60F:{$opening}", ...$lines, ":62F:{$closing}", '-']);
}

function mt940File(string $text, string $name = 'statement.sta'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $text);
}

it('reads an MT940 statement: signs, days, bank reference, counterparty and the balances', function () {
    $parsed = Mt940::parse(mt940([
        ':61:2611031103C119,00NTRFNONREF//BANKREF1',
        ':86:166?00GUTSCHR?20Payment INV-2026-0007?21second line?32Synthetic Customer?33GmbH?31GB82WEST12345698765432',
        ':61:261104D40,50NTRFRENT-1',
        ':86:Rent November',
        ':61:2611051105RC10,00NTRFNONREF',
        ':86:Returned',
    ], closing: 'C261130EUR1068,50'));

    expect($parsed)->toHaveCount(1)
        ->and($parsed[0])->toMatchArray(['iban' => 'DE89370400440532013000', 'currency' => 'EUR', 'opening_minor' => 100000, 'closing_minor' => 106850, 'from_on' => '2026-11-01', 'to_on' => '2026-11-30', 'statement_id' => 'STARS/00001/001'])
        ->and($parsed[0]['entries'][0])->toMatchArray(['amount_minor' => 11900, 'bank_ref' => 'BANKREF1', 'booked_on' => '2026-11-03', 'reference' => 'Payment INV-2026-0007 second line', 'counterparty_name' => 'Synthetic Customer GmbH', 'counterparty_iban' => 'GB82WEST12345698765432', 'reversal' => false])
        ->and($parsed[0]['entries'][1])->toMatchArray(['amount_minor' => -4050, 'booked_on' => '2026-11-04', 'reference' => 'Rent November', 'bank_ref' => null])
        ->and($parsed[0]['entries'][2])->toMatchArray(['amount_minor' => -1000, 'reversal' => true]);
});

it('refuses text that is not MT940, a balance that cannot be read and an entry outside the period', function () {
    expect(refusal(fn () => Mt940::parse('just some text')))->toBe('not_mt940')
        ->and(refusal(fn () => Mt940::parse(mt940([':61:2611031103C119,00NTRFNONREF'], opening: 'X261101EUR1000,00'))))->toBe('balance_unreadable')
        ->and(refusal(fn () => Mt940::parse(mt940([':61:2612151215C1,00NTRFNONREF'], closing: 'C261130EUR1001,00'))))->toBe('entry_outside')
        ->and(refusal(fn () => Mt940::parse(mt940([':61:261103C1,5x0NTRFNONREF']))))->toBe('entry_amount');
});

it('imports an MT940 file with the same rules as a CAMT file: balances, no duplicates, the account', function () {
    $account = bankAccount();
    $text = mt940([':61:2611031103C119,00NTRFNONREF//BANKREF1', ':86:?20Payment INV-2026-0007?32Synthetic Customer']);

    expect(app(Statements::class)->import($account, mt940File($text), $this->admin))->toBe(['statements' => 1, 'added' => 1, 'duplicates' => 0])
        ->and(BankStatement::query()->firstOrFail()->format)->toBe('mt940')
        ->and(app(Statements::class)->import($account, mt940File($text), $this->admin)['added'])->toBe(0)
        ->and(refusal(fn () => app(Statements::class)->import($account, mt940File(mt940([':61:2611041104C1,00NTRFNONREF'], closing: 'C261130EUR1001,00', reference: 'OTHER')), $this->admin)))->toBe('overlap')
        ->and(refusal(fn () => app(Statements::class)->import(bankAccount('GB82 WEST 1234 5698 7654 32'), mt940File($text), $this->admin)))->toBe('other_account');
});

it('takes the domestic account number of an MT940 file as the bank code and the account number', function () {
    $account = app(Accounts::class)->create(['name' => 'Local', 'currency' => 'EUR', 'domestic_number' => '37040044532013000'], $this->admin);

    expect(app(Statements::class)->import($account, mt940File(mt940([':61:2611031103C119,00NTRFNONREF'], account: '37040044/532013000')), $this->admin)['added'])->toBe(1);
});
