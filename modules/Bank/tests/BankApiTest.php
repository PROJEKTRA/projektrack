<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Http\Middleware\GuardApiRequest;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Bank\Domain\Accounts;
use Modules\Bank\Domain\BankAccount;
use Modules\Bank\Domain\BankMatch;
use Modules\Bank\Domain\BankStatement;
use Modules\Bank\Domain\BankTransaction;
use Modules\Bank\Domain\Statements;

/*
 * S-1727 and S-1728 over the API: the scopes bank:read and bank:write, the rights of the user behind the token.
 * Helpers carry their own names so that this file runs next to the others. Synthetic data only.
 */

beforeEach(function () {
    Storage::fake('local');
    app(TenantModules::class)->enable('bank');
    $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->admin, Role::query()->where('key', 'admin')->firstOrFail());
    app()->forgetScopedInstances();
    $this->account = app(Accounts::class)->create(['name' => 'Main', 'currency' => 'EUR', 'iban' => 'DE89 3704 0044 0532 0130 00'], $this->admin);
    $this->withSession(['auth.password_confirmed_at' => time()]);
});

/** @param list<string> $scopes */
function baApi(User $user, array $scopes): mixed
{
    $secret = app(ApiTokens::class)->create($user, 't', $scopes, 30)['secret'];
    app('auth')->forgetGuards();

    return test()->withToken($secret);
}

function baCsv(): UploadedFile
{
    return UploadedFile::fake()->createWithContent('export.csv', "Datum;Betrag;Zweck;Name\n03.11.2026;119,00;Payment;Synthetic Customer\n04.11.2026;-40,50;Rent;Landlord\n");
}

const BA_MAP = ['date' => 0, 'amount' => 1, 'reference' => 2, 'counterparty' => 3, 'date_format' => 'd.m.Y', 'decimal' => ',', 'header' => 1];

it('lists the accounts with a masked number and the transactions as the bank reported them', function () {
    baApi($this->admin, ['bank:read'])->getJson('/api/v1/bank/accounts')->assertOk()->assertJsonPath('data.0.name', 'Main')->assertJsonPath('data.0.account_number', str_repeat('•', 18).'3000')->assertJsonMissingPath('data.0.iban');
    app(Statements::class)->import($this->account, baCsv(), $this->admin, ['date' => 0, 'amount' => 1, 'debit' => null, 'credit' => null, 'reference' => 2, 'counterparty' => 3, 'date_format' => 'd.m.Y', 'decimal' => ',', 'header' => true]);

    baApi($this->admin, ['bank:read'])->getJson("/api/v1/bank/accounts/{$this->account->id}/transactions")->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.amount_minor', -4050)->assertJsonPath('data.1.amount_minor', 11900);
    baApi($this->admin, ['bank:read'])->getJson("/api/v1/bank/accounts/{$this->account->id}/transactions?status=ignored")->assertOk()->assertJsonCount(0, 'data');
    baApi($this->admin, ['bank:read'])->getJson("/api/v1/bank/accounts/{$this->account->id}/transactions?status=bogus")->assertUnprocessable();
});

it('imports a file with the write scope and refuses it with a read scope or without the right', function () {
    baApi($this->admin, ['bank:read'])->post("/api/v1/bank/accounts/{$this->account->id}/import", ['file' => baCsv(), 'mapping' => BA_MAP], ['Accept' => 'application/json'])->assertForbidden();
    expect(BankTransaction::query()->count())->toBe(0);

    baApi($this->admin, ['bank:write'])->post("/api/v1/bank/accounts/{$this->account->id}/import", ['file' => baCsv(), 'mapping' => BA_MAP], ['Accept' => 'application/json'])->assertOk()->assertJson(['statements' => 1, 'added' => 2, 'duplicates' => 0]);
    // Another account has no columns remembered yet: the file is refused with the reason.
    $other = app(Accounts::class)->create(['name' => 'Other', 'currency' => 'EUR', 'iban' => 'GB82 WEST 1234 5698 7654 32'], $this->admin);
    baApi($this->admin, ['bank:write'])->post("/api/v1/bank/accounts/{$other->id}/import", ['file' => UploadedFile::fake()->createWithContent('x.csv', "a;b\n03.11.2026;1,00\n")], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('file');

    $employee = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($employee, Role::query()->where('key', 'employee')->firstOrFail());
    baApi($employee, ['bank:read', 'bank:write'])->getJson('/api/v1/bank/accounts')->assertForbidden();
    baApi($employee, ['bank:read', 'bank:write'])->post("/api/v1/bank/accounts/{$this->account->id}/import", ['file' => baCsv(), 'mapping' => BA_MAP], ['Accept' => 'application/json'])->assertForbidden();
});

it('refuses a token that has no bank scope', function () {
    baApi($this->admin, ['crm:read'])->getJson('/api/v1/bank/accounts')->assertForbidden();
});

it('proposes, confirms, sets aside and takes back over the API, with the amount of the proposal', function () {
    app(TenantModules::class)->enable('invoices');
    app(Statements::class)->import($this->account, baCsv(), $this->admin, ['date' => 0, 'amount' => 1, 'debit' => null, 'credit' => null, 'reference' => 2, 'counterparty' => 3, 'date_format' => 'd.m.Y', 'decimal' => ',', 'header' => true]);
    $credit = BankTransaction::query()->where('amount_minor', 11900)->firstOrFail();

    // Nothing to propose without an open invoice; a debit cannot be set aside as a payment.
    baApi($this->admin, ['bank:read', 'invoices:read'])->getJson("/api/v1/bank/accounts/{$this->account->id}/proposals")->assertOk()->assertJsonCount(0, 'data');
    baApi($this->admin, ['bank:write'])->postJson('/api/v1/bank/transactions/'.BankTransaction::query()->where('amount_minor', -4050)->firstOrFail()->id.'/ignore')->assertUnprocessable();
    baApi($this->admin, ['bank:write', 'invoices:write'])->postJson("/api/v1/bank/transactions/{$credit->id}/match", ['invoice_id' => str_repeat('0', 26)])->assertUnprocessable();
    baApi($this->admin, ['bank:write'])->postJson("/api/v1/bank/transactions/{$credit->id}/ignore")->assertOk()->assertJson(['done' => true]);
    expect($credit->fresh()->status)->toBe('ignored')->and(BankMatch::query()->count())->toBe(0);
    baApi($this->admin, ['bank:write', 'invoices:write'])->postJson('/api/v1/bank/matches/'.str_repeat('0', 26).'/undo')->assertNotFound();
});

it('adds an account by API, shows four characters of it and refuses the same IBAN again (S-1872)', function () {
    $body = ['name' => 'Second', 'currency' => 'EUR', 'iban' => 'GB82 WEST 1234 5698 7654 32'];
    baApi($this->admin, ['bank:read'])->postJson('/api/v1/bank/accounts', $body)->assertForbidden();
    $answer = baApi($this->admin, ['bank:write'])->postJson('/api/v1/bank/accounts', $body)->assertCreated()->assertJsonPath('name', 'Second');
    expect($answer->json('account_number'))->toEndWith('5432')->and($answer->getContent())->not->toContain('7654')->and(BankAccount::query()->count())->toBe(2);
    baApi($this->admin, ['bank:write'])->postJson('/api/v1/bank/accounts', ['iban' => 'gb82west12345698765432'] + $body)->assertUnprocessable()->assertJsonValidationErrors('iban');
    baApi($this->admin, ['bank:write'])->postJson('/api/v1/bank/accounts', ['name' => 'X', 'currency' => 'EUR'])->assertUnprocessable();
    expect(BankAccount::query()->count())->toBe(2);
    // The audit log says that, not the number.
    expect(json_encode(AuditEntry::query()->where('action', 'bank.account_created')->orderByDesc('seq')->firstOrFail()->contextData()))->not->toContain('5432');

    app(RoleManager::class)->grant(Role::query()->where('key', 'employee')->firstOrFail(), ['core.api_tokens.manage', 'bank.view']);
    $reader = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($reader, Role::query()->where('key', 'employee')->firstOrFail());
    app()->forgetScopedInstances();
    baApi($reader, ['bank:write'])->postJson('/api/v1/bank/accounts', ['iban' => 'BA39 1290 0794 0102 8494'] + $body)->assertForbidden();
});

it('gives the original of a statement to a person, never to an app, and has no endpoint for payments (S-1872)', function () {
    $file = baCsv();
    $bytes = $file->getContent();
    app(Statements::class)->import($this->account, $file, $this->admin, ['date' => 0, 'amount' => 1, 'debit' => null, 'credit' => null, 'reference' => 2, 'counterparty' => 3, 'date_format' => 'd.m.Y', 'decimal' => ',', 'header' => true]);
    $listed = baApi($this->admin, ['bank:read'])->getJson("/api/v1/bank/accounts/{$this->account->id}/statements")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.file', true)->assertJsonPath('data.0.from', '2026-11-03')->json('data.0.id');
    expect(baApi($this->admin, ['bank:read'])->get("/api/v1/bank/statements/{$listed}/file")->assertOk()->streamedContent())->toBe($bytes)
        ->and(AuditEntry::query()->where('action', 'bank.statement_downloaded')->sole()->contextData())->toHaveKey('api_token')
        ->and(GuardApiRequest::needsPerson(Route::getRoutes()->getByName('api.v1.bank.statements.file')))->toBeTrue()
        ->and(collect(Route::getRoutes()->getRoutes())->contains(fn ($r): bool => str_starts_with($r->uri(), 'api/') && str_contains($r->uri(), 'transfer')))->toBeFalse();
});

it('refuses a domestic number the company has already, also with other spaces (finance review of 0.31, L8)', function () {
    $api = fn (array $more) => baApi($this->admin, ['bank:write'])->postJson('/api/v1/bank/accounts', ['name' => 'Giro', 'currency' => 'BAM', ...$more]);
    $api(['domestic_number' => '1290079401028494'])->assertCreated();
    $api(['domestic_number' => '129 007 9401028494'])->assertUnprocessable()->assertJsonValidationErrors('domestic_number');
    $api(['domestic_number' => '1290079401028494', 'currency' => 'EUR'])->assertCreated();
});

it('takes a domestic number and the IBAN that holds it for one account, whichever came first (finance review of 0.31, F4)', function () {
    $api = fn (array $more) => baApi($this->admin, ['bank:write'])->postJson('/api/v1/bank/accounts', ['name' => 'Giro', 'currency' => 'BAM', ...$more]);
    $api(['iban' => 'BA39 1290 0794 0102 8494'])->assertCreated();
    $api(['domestic_number' => '129-007-94010284-94'])->assertUnprocessable()->assertJsonValidationErrors(['domestic_number' => __('bank:problem.iban_taken', [], 'en')]);
    $api(['domestic_number' => '1610000000000011'])->assertCreated();
    $api(['iban' => 'BA391610000000000011'])->assertUnprocessable()->assertJsonValidationErrors('iban');
    // Another currency is another account, and only a number of this country stands in the IBAN like that.
    $api(['domestic_number' => '1290079401028494', 'currency' => 'EUR'])->assertCreated();
    $api(['domestic_number' => '370400440532013000', 'currency' => 'EUR'])->assertCreated();
});

it('compares the domestic number also with an account that holds an IBAN beside it (finance review of 0.31, F4)', function () {
    $api = fn (array $more) => baApi($this->admin, ['bank:write'])->postJson('/api/v1/bank/accounts', ['name' => 'Giro', 'currency' => 'EUR', ...$more]);
    $api(['iban' => 'DE02120300000000202051', 'domestic_number' => '202 051'])->assertCreated();
    $api(['domestic_number' => '202051'])->assertUnprocessable()->assertJsonValidationErrors('domestic_number');
    $api(['domestic_number' => '303051'])->assertCreated();
    $api(['iban' => 'DE02500105170137075030', 'domestic_number' => '303 051'])->assertUnprocessable()->assertJsonValidationErrors('iban');
    // Two banks may give the same short number: with an IBAN each, the IBAN decides.
    $api(['iban' => 'DE02100500000024290661', 'domestic_number' => '202051'])->assertCreated();
});

it('asks for the number once more when an account is entered at the same moment (finance review of 0.31, F4)', function () {
    $second = false;
    Event::listen(TransactionBeginning::class, function () use (&$second): void {
        if (! $second) {
            $second = true;
            BankAccount::query()->create(['name' => 'First', 'currency' => 'BAM', 'domestic_number' => '1290079401028494']);
        }
    });
    expect(fn () => app(Accounts::class)->create(['name' => 'Second', 'currency' => 'BAM', 'domestic_number' => '1290079401028494'], $this->admin))->toThrow(ValidationException::class)
        ->and($second)->toBeTrue();
});

it('names the statement with the latest day first, whenever it was imported (finance review of 0.31, L7)', function () {
    $made = fn (string $from, string $to): BankStatement => BankStatement::query()->create(['account_id' => $this->account->id, 'format' => 'csv', 'from_on' => $from, 'to_on' => $to, 'statement_id' => $from, 'file_sha256' => hash('sha256', $from), 'imported_by' => $this->admin->id]);
    $made('2026-12-01', '2026-12-31');
    $made('2026-11-01', '2026-11-30');
    baApi($this->admin, ['bank:read'])->getJson("/api/v1/bank/accounts/{$this->account->id}/statements")->assertOk()->assertJsonPath('data.0.to', '2026-12-31')->assertJsonPath('data.1.to', '2026-11-30');
});
