<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\I18n\TenantLanguages;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Bank\Domain\Accounts;
use Modules\Bank\Domain\Transfers;
use Modules\Crm\Domain\Companies;
use Modules\Expenses\Domain\Expense;
use Modules\Expenses\Domain\ExpensePayment;
use Modules\Expenses\Domain\PayeeAccounts;
use Modules\Projects\Domain\Project;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
 * S-1730: the transfer file for expenses to pay back. The system sends nothing and marks nothing paid.
 * Synthetic names and public example IBANs only.
 */

beforeEach(function () {
    $this->travelTo('2026-11-20 09:00:00');
    Storage::fake('local');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    foreach (['bank', 'expenses'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    $this->controller = trUser('controller');
    $this->anna = trUser('employee', 'Anna Synthetic');
    $this->ben = trUser('employee', 'Ben Šimić-Test');
    $this->cem = trUser('employee', 'Cem Synthetic');
    $this->withSession(['auth.password_confirmed_at' => time()]);
    $company = app(Companies::class)->create([
        'company' => ['name' => 'Customer DE', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '1000', 'country_code' => 'DE'],
    ], $this->controller);
    $this->project = Project::query()->create(['number' => 'P-00001', 'name' => 'Project', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $this->account = app(Accounts::class)->create(['name' => 'Main', 'currency' => 'EUR', 'iban' => 'DE89 3704 0044 0532 0130 00'], $this->controller);
    app(PayeeAccounts::class)->set($this->anna, 'Anna Synthetic', 'GB82 WEST 1234 5698 7654 32', $this->anna);
    app(PayeeAccounts::class)->set($this->ben, 'Ben Šimić-Test', 'FR14 2004 1010 0505 0001 3M02 606', $this->ben);
});

function trUser(string $role, ?string $name = null): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en', ...($name === null ? [] : ['name' => $name])]);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

function trApproved(User $user, int $minor, string $currency = 'EUR'): Expense
{
    $expense = new Expense;
    $expense->forceFill(['user_id' => $user->id, 'project_id' => test()->project->id, 'type' => 'hotel', 'spent_on' => '2026-11-03', 'description' => 'Two nights', 'amount_minor' => $minor, 'tax_minor' => 0, 'currency' => $currency, 'rebillable' => false, 'status' => 'approved', 'decided_by' => test()->controller->id, 'decided_at' => now(), 'approved_at' => now()])->save();

    return $expense;
}

it('makes a SEPA file with the right count and total, from the amounts the server holds', function () {
    trApproved($this->anna, 10050);
    trApproved($this->anna, 2525);
    trApproved($this->ben, 3300);
    trApproved($this->cem, 999);

    $plan = app(Transfers::class)->plan($this->account, $this->controller);
    expect(array_column($plan['ready'], 'amount_minor'))->toBe([12575, 3300])->and(array_column($plan['missing'], 'name'))->toBe(['Cem Synthetic']);

    $file = app(Transfers::class)->make($this->account, [$this->anna->id, $this->ben->id, $this->cem->id], '2026-11-21', $this->controller);
    expect($file['count'])->toBe(2)->and($file['total_minor'])->toBe(15875)->and($file['mime'])->toBe('application/xml');
    $xml = simplexml_load_string($file['content']);
    expect($xml)->not->toBeFalse()
        ->and((string) $xml->CstmrCdtTrfInitn->GrpHdr->NbOfTxs)->toBe('2')
        ->and((string) $xml->CstmrCdtTrfInitn->GrpHdr->CtrlSum)->toBe('158.75')
        // Each transfer is booked on its own, so each debit can be matched to its person (S-1728).
        ->and((string) $xml->CstmrCdtTrfInitn->PmtInf->BtchBookg)->toBe('false')
        ->and((string) $xml->CstmrCdtTrfInitn->PmtInf->ReqdExctnDt)->toBe('2026-11-21')
        ->and((string) $xml->CstmrCdtTrfInitn->PmtInf->DbtrAcct->Id->IBAN)->toBe('DE89370400440532013000')
        ->and($file['content'])->toContain('GB82WEST12345698765432')->toContain('FR1420041010050500013M02606')->toContain('>125.75<')->toContain('>33.00<')->toContain('Ben Simic-Test')->not->toContain('Cem');
});

it('keeps the expenses open and says in the audit what was made, without an IBAN', function () {
    $expense = trApproved($this->anna, 10050);
    app(Transfers::class)->make($this->account, [$this->anna->id], '2026-11-21', $this->controller);

    expect(ExpensePayment::query()->count())->toBe(0)->and($expense->fresh()->status)->toBe('approved');
    $entry = AuditEntry::query()->where('action', 'bank.transfer_file_made')->firstOrFail();
    expect((string) $entry->context)->toContain('"count":1')->toContain('"total_minor":10050')->not->toContain('GB82')->not->toContain('DE89');
});

it('leaves out what is paid back already and what has another currency, and refuses an empty choice', function () {
    $paid = trApproved($this->anna, 5000);
    ExpensePayment::query()->create(['expense_id' => $paid->id, 'paid_back_on' => '2026-11-10', 'paid_by' => $this->controller->id]);
    trApproved($this->ben, 4000, 'USD');

    $transfers = app(Transfers::class);
    expect($transfers->plan($this->account, $this->controller))->toBe(['ready' => [], 'missing' => []]);
    expect(fn () => $transfers->make($this->account, [$this->anna->id, $this->ben->id], '2026-11-21', $this->controller))->toThrow(ValidationException::class);
});

it('writes a plain list for an account in another currency, and keeps names from acting as formulas', function () {
    $usd = app(Accounts::class)->create(['name' => 'Dollar', 'currency' => 'USD', 'iban' => 'GB82 WEST 1234 5698 7654 32'], $this->controller);
    app(PayeeAccounts::class)->set($this->cem, '=HYPERLINK("x")', 'DE89 3704 0044 0532 0130 00', $this->cem);
    trApproved($this->cem, 1234, 'USD');

    $file = app(Transfers::class)->make($usd, [$this->cem->id], '2026-11-21', $this->controller);
    expect($file['mime'])->toBe('text/csv')->and($file['content'])->toContain("'=HYPERLINK")->toContain(';12.34;USD;');
});

it('refuses a day in the past or too far ahead, and an account without an IBAN', function () {
    trApproved($this->anna, 1000);
    $transfers = app(Transfers::class);
    expect(fn () => $transfers->make($this->account, [$this->anna->id], '2026-11-19', $this->controller))->toThrow(ValidationException::class)
        ->and(fn () => $transfers->make($this->account, [$this->anna->id], '2027-02-01', $this->controller))->toThrow(ValidationException::class);
    $local = app(Accounts::class)->create(['name' => 'Local', 'currency' => 'EUR', 'domestic_number' => '1234567890'], $this->controller);
    expect(fn () => $transfers->make($local, [$this->anna->id], '2026-11-21', $this->controller))->toThrow(ValidationException::class);
});

it('downloads over the web only for who may pay back, and shows no IBAN on the screen', function () {
    trApproved($this->anna, 10050);
    $url = "/bank/accounts/{$this->account->id}/transfer?user_ids[]={$this->anna->id}&execution_date=2026-11-21";

    $this->actingAs($this->controller)->get($url)->assertOk()->assertHeader('Content-Disposition')->assertHeader('Cache-Control', 'no-store, private');
    $this->actingAs($this->controller)->get("/bank/accounts/{$this->account->id}")->assertInertia(fn ($page) => $page->has('transfer.ready', 1)->where('transfer.ready.0.amount_minor', 10050))->assertDontSee('GB82WEST')->assertDontSee('GB82 WEST');
    $this->actingAs($this->anna)->get($url)->assertForbidden();
    $this->actingAs($this->controller)->get("/bank/accounts/{$this->account->id}/transfer?execution_date=2026-11-21")->assertSessionHasErrors('user_ids');
});

it('lets a person set the own account and a payer set one for another, and refuses a wrong IBAN or a stranger', function () {
    $accounts = app(PayeeAccounts::class);
    expect(fn () => $accounts->set($this->cem, 'Cem', 'DE00 0000 0000 0000 0000 00', $this->cem))->toThrow(ValidationException::class);
    expect(fn () => $accounts->set($this->ben, 'Cem', 'DE89 3704 0044 0532 0130 00', $this->cem))->toThrow(HttpException::class);
    $accounts->set($this->cem, 'Cem Synthetic', 'DE89 3704 0044 0532 0130 00', $this->controller);
    expect($accounts->masked($this->cem))->toEndWith('3000')->not->toContain('DE89');

    $this->actingAs($this->cem)->put('/expenses/payee-account', ['holder' => 'Cem Synthetic', 'iban' => 'GB82 WEST 1234 5698 7654 32'])->assertSessionHasNoErrors()->assertRedirect('/expenses/payee-account');
    $this->actingAs($this->cem)->get('/expenses/payee-account')->assertOk()->assertDontSee('GB82WEST12345698765432');
    $this->actingAs($this->cem)->delete('/expenses/payee-account')->assertRedirect();
    expect($accounts->masked($this->cem))->toBeNull();
});

it('leaves a payee outside the SEPA area out of the XML file and marks an account changed this week', function () {
    app(PayeeAccounts::class)->set($this->cem, 'Cem Synthetic', 'BA39 1290 0794 0102 8494', $this->cem);
    trApproved($this->cem, 1000);
    trApproved($this->anna, 2000);

    $plan = app(Transfers::class)->plan($this->account, $this->controller);
    expect(array_column($plan['missing'], 'name'))->toBe(['Cem Synthetic'])->and($plan['ready'][0]['changed'])->toBeTrue();
    $file = app(Transfers::class)->make($this->account, [$this->cem->id, $this->anna->id], '2026-11-21', $this->controller);
    expect($file['count'])->toBe(1)->and($file['content'])->not->toContain('BA391290');

    $this->travelTo('2026-12-05 09:00:00');
    expect(app(Transfers::class)->plan($this->account, $this->controller)['ready'][0]['changed'])->toBeFalse();
});

it('puts the recipients, the end of their accounts and the hash of the file into the audit, and the change of an account with its old and new end', function () {
    trApproved($this->anna, 1000);
    app(PayeeAccounts::class)->set($this->anna, 'Anna Synthetic', 'DE89 3704 0044 0532 0130 00', $this->anna);
    expect((string) AuditEntry::query()->where('action', 'expenses.payee_account_set')->latest('seq')->firstOrFail()->context)->toContain('"before":"5432"')->toContain('"after":"3000"');

    app(Transfers::class)->make($this->account, [$this->anna->id], '2026-11-21', $this->controller);
    $context = (string) AuditEntry::query()->where('action', 'bank.transfer_file_made')->firstOrFail()->context;
    expect($context)->toContain('"account_end":"3000"')->toContain($this->anna->id)->toContain('"sha256"')->not->toContain('DE89');
});

it('asks for a recent password before the file or a changed account, and serves no file without the expenses module', function () {
    trApproved($this->anna, 1000);
    $url = "/bank/accounts/{$this->account->id}/transfer?user_ids[]={$this->anna->id}&execution_date=2026-11-21";
    $this->flushSession();
    $this->actingAs($this->controller)->get($url)->assertRedirect();
    $this->actingAs($this->anna)->put('/expenses/payee-account', ['holder' => 'Anna Synthetic', 'iban' => 'DE89 3704 0044 0532 0130 00'])->assertRedirect();
    expect(app(PayeeAccounts::class)->masked($this->anna))->toEndWith('5432');

    $this->withSession(['auth.password_confirmed_at' => time()]);
    app(TenantModules::class)->disable('expenses');
    $this->actingAs($this->controller)->get($url)->assertForbidden();
});

it('warns on the screen, without blocking, about people whose open expenses were in an earlier file (S-1730)', function () {
    $first = trApproved($this->anna, 1000);
    trApproved($this->ben, 2000);
    $filed = fn (): array => array_column(app(Transfers::class)->plan($this->account, $this->controller)['ready'], 'filed_on', 'name');
    expect($filed())->toBe(['Anna Synthetic' => null, 'Ben Šimić-Test' => null]);

    app(Transfers::class)->make($this->account, [$this->anna->id], '2026-11-21', $this->controller);
    expect($filed())->toBe(['Anna Synthetic' => '2026-11-20', 'Ben Šimić-Test' => null]);
    // Not a block: the file is made when the person has said that the warning was seen. A screen that
    // was opened before the first file shows no warning, so without that word none is made.
    expect(fn () => app(Transfers::class)->make($this->account, [$this->anna->id], '2026-11-21', $this->controller))->toThrow(ValidationException::class)
        ->and(app(Transfers::class)->make($this->account, [$this->anna->id], '2026-11-21', $this->controller, true)['count'])->toBe(1);

    // Seen as paid: what is approved afterwards was in no file.
    ExpensePayment::query()->create(['expense_id' => $first->id, 'paid_back_on' => '2026-11-21', 'paid_by' => $this->controller->id]);
    $this->travelTo('2026-11-25 09:00:00');
    trApproved($this->anna, 500);
    expect($filed()['Anna Synthetic'])->toBeNull();
});

it('names the payment in the language of the company, not of who makes the file (S-1773, review)', function () {
    trApproved($this->anna, 10050);
    app(TenantLanguages::class)->setActive('ar', true, $this->controller);
    app()->setLocale('ar');
    $reference = __('bank:transfer.reference', [], app(TenantLanguages::class)->official());
    expect(app(Transfers::class)->make($this->account, [$this->anna->id], '2026-11-21', $this->controller)['content'])->toContain('<Ustrd>'.Str::ascii($reference).'</Ustrd>');

    $usd = app(Accounts::class)->create(['name' => 'Dollar', 'currency' => 'USD', 'iban' => 'GB82 WEST 1234 5698 7654 32'], $this->controller);
    trApproved($this->anna, 1234, 'USD');
    expect(app(Transfers::class)->make($usd, [$this->anna->id], '2026-11-21', $this->controller)['content'])->toContain($reference);
});
