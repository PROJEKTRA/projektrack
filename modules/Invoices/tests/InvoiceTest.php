<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Audit\CanonicalJson;
use App\Auth\TwoFactor\RecoveryCodes;
use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Branding\Brand;
use App\Doctor\FindingSource;
use App\Documents\Numbers;
use App\Documents\NumberSequence;
use App\Documents\Pdf;
use App\Domain\Money\Amount;
use App\Domain\Tax\TaxCase;
use App\Files\FileStore;
use App\I18n\Formats;
use App\I18n\RegionalFormat;
use App\I18n\StringCatalog;
use App\I18n\StringEditor;
use App\I18n\TenantLanguages;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Setting;
use App\Models\StoredFile;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\PlanLimit;
use App\Tenancy\TenantContext;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\Contact;
use Modules\Invoices\Contracts\DocumentBasis;
use Modules\Invoices\Contracts\InvoicePaid;
use Modules\Invoices\Domain\EInvoice;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceDelivery;
use Modules\Invoices\Domain\InvoiceDesign;
use Modules\Invoices\Domain\InvoiceDoc;
use Modules\Invoices\Domain\InvoiceLine;
use Modules\Invoices\Domain\InvoiceOriginal;
use Modules\Invoices\Domain\InvoicePdf;
use Modules\Invoices\Domain\Invoices;
use Modules\Invoices\Domain\InvoiceTime;
use Modules\Invoices\Domain\NumberFindings;
use Modules\Invoices\Domain\Originals;
use Modules\Invoices\Domain\PaymentQr;
use Modules\Invoices\Domain\RecurringInvoice;
use Modules\Invoices\Domain\Seller;
use Modules\Invoices\Domain\SendInvoice;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\Projects;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackage;
use Modules\Rates\Domain\JobRole;
use Modules\Rates\Domain\Rates;
use Modules\Rates\Domain\UserJobRole;
use Modules\ServiceReports\Contracts\ApprovedReports;
use Modules\ServiceReports\Domain\ServiceReport;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timesheets;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\Console\Output\BufferedOutput;

/*
 * S-0961 drafts, S-0962 numbers, S-0963 finalization and cancellation, S-0964
 * PDF, S-0965 fiscal reference, S-0966 payments; S-0953, S-0954, S-0957 reports.
 */

beforeEach(function () {
    $this->travelTo('2026-11-05 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('service_reports');
    app(TenantModules::class)->enable('invoices');
    $this->controller = invUser('controller');
    $this->withSession(['auth.password_confirmed_at' => time()]);
    sellerData();
    $this->company = invCompany('domestic', 'DE', null);
});

function invUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

/** @param array<string, mixed> $changes */
function sellerData(array $changes = []): void
{
    app(Settings::class)->save('invoices', array_replace(['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], $changes), invUser('admin'));
    app()->forgetScopedInstances();
}

function invCompany(string $status, string $country, ?string $vatId): Company
{
    return app(Companies::class)->create([
        'company' => ['name' => "Customer {$country}", 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => $status, 'country_code' => $country, 'vat_id' => $vatId],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '1000', 'country_code' => $country],
    ], test()->controller);
}

/** @param array<string, mixed> $changes */
function freeLine(string $quantity, string $price, string $class = 'standard', array $changes = []): array
{
    return array_replace(['description' => 'Work', 'quantity' => $quantity, 'unit' => 'piece', 'unit_price' => $price, 'rate_class' => $class], $changes);
}

/** @param list<array<string, string>> $lines */
function draft(array $lines, ?Company $company = null): Invoice
{
    return app(Invoices::class)->draft(($company ?? test()->company)->id, '2026-10-01', '2026-10-31', $lines, test()->controller);
}

/** A seller in Bosnia and Herzegovina enters the fiscal receipt number before issuing. */
function issue(Invoice $invoice): Invoice
{
    if (app(TenantContext::class)->current()->refresh()->country_code === 'BA' && $invoice->kind !== 'cancellation' && $invoice->refresh()->fiscal_reference === null) {
        $invoice->update(['fiscal_reference' => 'BF-TEST']);
    }

    return app(Invoices::class)->finalizeUnseen($invoice, test()->controller);
}

/** @return array{0: Project, 1: User} */
/** A signed download link of a service report for the user (S-0954). */
function invReportUrl(ServiceReport $report, string $as, ?User $for = null): string
{
    return URL::temporarySignedRoute("service_reports.{$as}", now()->addMinutes(5), ['report' => $report->id, 'for' => ($for ?? test()->controller)->id]);
}

function billedProject(): array
{
    $project = Project::query()->create(['number' => 'P-00001', 'name' => 'GG', 'company_id' => test()->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $employee = invUser('employee');
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $employee->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'Consulting', 'billable' => true], null);
    app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', test()->controller);
    foreach (['2026-10-05' => 20, '2026-10-06' => 20, '2026-10-31' => 20] as $date => $minutes) {
        $entry = app(Timesheets::class)->book($employee, $package->id, $date, $minutes, 'Analysis');
        app(Timesheets::class)->submitWeek($employee, $date);
        app(Timesheets::class)->approve(test()->controller, [$entry->id]);
    }

    return [$project, $employee];
}

it('issues T1 with mixed rates', function () {
    $invoice = issue(draft([freeLine('10', '100'), freeLine('3', '33.33'), freeLine('1', '49.99', 'reduced')]));

    expect([$invoice->number, $invoice->net_minor, $invoice->tax_minor, $invoice->gross_minor])->toBe(['INV-2026-0001', 114998, 21250, 136248])
        ->and($invoice->due_date?->toDateString())->toBe('2026-11-19')
        ->and(array_column($invoice->content()['groups'], 'tax_minor'))->toBe([20900, 350])
        ->and(AuditEntry::query()->where('action', 'invoices.finalized')->sole()->contextData()['number'])->toBe('INV-2026-0001');
});

it('prints the notice and both VAT IDs on reverse charge', function () {
    $invoice = issue(draft([freeLine('40', '100', changes: ['unit' => 'hour'])], invCompany('eu_business', 'AT', 'ATU12345678')));
    $content = $invoice->content();
    expect([$invoice->net_minor, $invoice->tax_minor, $invoice->gross_minor])->toBe([400000, 0, 400000])
        ->and($content['groups'][0]['category'])->toBe('AE')
        ->and($content['notices'][0])->toStartWith('Reverse charge')
        ->and([$content['seller']['vat_id'], $content['buyer']['tax']['vat_id']])->toBe(['DE999999999', 'ATU12345678']);
});

it('issues for a seller in Bosnia and Herzegovina', function () {
    $this->tenant->update(['country_code' => 'BA']);
    $euro = draft([freeLine('1', '1500')], invCompany('domestic', 'BA', '123456789012'));
    expect(app(Invoices::class)->preview($euro)['problems'])->toBe(['fiscal_number_missing', 'tax_currency']);
    $customer = invCompany('domestic', 'BA', null);
    $customer->update(['currency' => 'BAM']);
    expect(app(Invoices::class)->preview(draft([freeLine('1', '1')], $customer))['problems'])->toBe(['customer_id_ba', 'fiscal_number_missing']);
    $customer->taxProfiles()->update(['tax_number' => '4200000000000']);
    $domestic = issue(draft([freeLine('1', '1500'), freeLine('1', '333.33')], $customer));
    $export = issue(draft([freeLine('40', '100')], invCompany('eu_business', 'DE', 'DE123456789')));
    expect([$domestic->tax_minor, $domestic->gross_minor])->toBe([31167, 214500])
        ->and($export->tax_minor)->toBe(0)->and($export->content()['lines'][0]['tax_case'])->toBe('BA_EXPORT_SERVICE_B2B')->and($export->content()['notices'][0])->toContain('not subject to VAT in Bosnia and Herzegovina')->and($export->content()['notices'][1])->toStartWith('Reverse charge: the recipient');
    sellerData(['vat_id' => null]);
    expect(app(Invoices::class)->preview(draft([freeLine('1', '1')], $customer))['problems'])->toBe(['seller_vat_id_ba', 'fiscal_number_missing']);
});

it('writes a document in the language of the organization where nobody has read the one of the customer (S-1773)', function (string $locale) {
    app(TenantLanguages::class)->setActive($locale, true, $this->controller);
    $invoice = draft([freeLine('1', '1')]);
    Company::query()->whereKey($invoice->company_id)->update(['document_locale' => $locale]);
    expect(app(Invoices::class)->preview($invoice)['problems'])->toBe([])
        ->and(issue($invoice)->locale)->toBe(app(TenantLanguages::class)->official())
        ->and(app(Pdf::class)->speaks(['quotes:document.'], $locale))->toBeFalse()
        // Not even as a text that is there: the words the tax law asks for are never a draft.
        ->and(array_filter(array_keys(app(StringCatalog::class)->messages($locale)), StringEditor::isProtected(...)))->toBe([]);
})->with(['fr', 'es', 'ar', 'fa']);

it('refuses to issue while something is missing and takes no number', function (Closure $make, string $problem) {
    $invoice = $make();
    $this->actingAs($this->controller)->post("/invoices/{$invoice->id}/finalize", ['seen' => str_repeat('0', 64)])->assertSessionHasErrors('invoice');
    expect($invoice->refresh()->number)->toBeNull()->and(app(Invoices::class)->preview($invoice)['problems'])->toContain($problem);
    expect(issue(draft([freeLine('1', '1')]))->number)->toBe('INV-2026-0001');
})->with([
    'no lines' => [fn () => draft([]), 'no_lines'],
    'no VAT ID' => [fn () => draft([freeLine('1', '1')], tap(invCompany('eu_business', 'AT', 'ATU12345678'), fn (Company $c) => $c->taxProfiles()->update(['vat_id' => null]))), 'tax_vat_id_missing'],
    'negative total' => [fn () => draft([freeLine('-1', '100')]), 'negative_total'],
    'service not over' => [fn () => tap(draft([freeLine('1', '1')]), fn (Invoice $i) => $i->update(['service_to' => '2026-12-31'])), 'future_service'],
    'language without texts' => [fn () => tap(draft([freeLine('1', '1')], invCompany('domestic', 'DE', null)), fn (Invoice $i) => Company::query()->whereKey($i->company_id)->update(['document_locale' => 'zz'])), 'language'],
    'private outside the EU' => [fn () => draft([freeLine('1', '1')], invCompany('private', 'CH', null)), 'tax_private_outside_eu'],
]);

it('refuses to issue without seller data or confirmed notices', function () {
    $domestic = draft([freeLine('1', '1')]);
    $abroad = draft([freeLine('1', '1')], invCompany('non_eu_business', 'CH', null));
    sellerData(['legal_texts_confirmed' => false]);
    expect(app(Invoices::class)->preview($abroad)['problems'])->toBe(['texts_not_confirmed'])->and(app(Invoices::class)->preview($domestic)['problems'])->toBe([]);
    sellerData(['legal_name' => null, 'tax_number' => null, 'vat_id' => null]);
    expect(app(Invoices::class)->preview($domestic)['problems'])->toBe(['seller_name', 'seller_tax']);
});

it('numbers without gaps and starts again each year', function () {
    $numbers = [issue(draft([freeLine('1', '1')]))->number];
    draft([freeLine('1', '1')]);
    try {
        DB::transaction(function () {
            app(Numbers::class)->next('invoice', 'INV');
            throw new RuntimeException('rendering failed');
        });
    } catch (RuntimeException) {
    }
    $numbers[] = issue(draft([freeLine('1', '1')]))->number;
    // New year in the time zone of the tenant, still the old one in UTC.
    $this->travelTo('2026-12-31 23:30:00');
    $numbers[] = issue(draft([freeLine('1', '1')]))->number;
    expect($numbers)->toBe(['INV-2026-0001', 'INV-2026-0002', 'INV-2027-0001']);
});

it('never takes a number outside a transaction', function () {
    $level = DB::transactionLevel();
    expect($level)->toBeGreaterThan(0);
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    expect(fn () => app(Numbers::class)->next('invoice', 'INV'))->toThrow(LogicException::class);
    DB::beginTransaction();
});

it('never changes or deletes an issued invoice', function () {
    $invoice = issue(draft([freeLine('1', '100')]));
    $line = InvoiceLine::query()->sole();

    $this->actingAs($this->controller)->put("/invoices/{$invoice->id}", ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [freeLine('2', '1')]])->assertSessionHasErrors('invoice');
    $this->delete("/invoices/{$invoice->id}")->assertSessionHasErrors('invoice');
    expect(fn () => $invoice->update(['gross_minor' => 1]))->toThrow(LogicException::class)
        ->and(fn () => $invoice->refresh()->update(['status' => 'draft']))->toThrow(LogicException::class)
        ->and(fn () => $invoice->refresh()->delete())->toThrow(LogicException::class)
        ->and(fn () => $line->update(['net_minor' => 1]))->toThrow(LogicException::class)
        ->and(fn () => $line->delete())->toThrow(LogicException::class);

    // Changed behind the application: noticed when read.
    DB::table('invoices')->update(['snapshot' => str_replace('11900', '11901', (string) $invoice->refresh()->snapshot)]);
    expect(fn () => Invoice::query()->sole()->content())->toThrow(LogicException::class);
});

it('keeps issued content when customer, seller or texts change', function () {
    $invoice = issue(draft([freeLine('1', '100')]));
    app(Companies::class)->update($this->company, ['company' => ['name' => 'Renamed']], $this->controller);
    sellerData(['legal_name' => 'Other']);
    expect($invoice->refresh()->content()['buyer']['name'])->toBe('Customer DE')->and($invoice->content()['seller']['name'])->toBe('Synthetic Seller GmbH');
});

it('cancels with a document of its own', function () {
    $invoice = issue(draft([freeLine('3', '33.33'), freeLine('1', '49.99', 'reduced')]));
    $this->actingAs($this->controller)->post("/invoices/{$invoice->id}/cancel")->assertSessionHasNoErrors();
    $cancellation = Invoice::query()->where('kind', 'cancellation')->sole();

    expect($cancellation->number)->toBe('CN-2026-0001')->and($cancellation->gross_minor)->toBe(-$invoice->gross_minor)->and($cancellation->tax_minor)->toBe(-$invoice->tax_minor)
        ->and($cancellation->content()['cancels'])->toBe('INV-2026-0001')->and($cancellation->content()['lines'][0]['quantity'])->toBe('-3.0000')
        ->and(array_sum(array_column($cancellation->content()['groups'], 'tax_minor')))->toBe($cancellation->tax_minor)
        ->and($invoice->refresh()->status)->toBe('cancelled')->and($invoice->content()['number'])->toBe('INV-2026-0001');
    $this->post("/invoices/{$invoice->id}/cancel")->assertSessionHasErrors('invoice');
    $this->post("/invoices/{$cancellation->id}/cancel")->assertSessionHasErrors('invoice');
    expect(issue(draft([freeLine('1', '1')]))->number)->toBe('INV-2026-0002');
});

it('bills approved time once, by package and rate', function () {
    [$project, $employee] = billedProject();
    $post = fn (string $from = '2026-10-01', string $to = '2026-10-31'): TestResponse => $this->actingAs($this->controller)->post('/invoices/from-time', ['project_id' => $project->id, 'period_from' => $from, 'period_to' => $to]);
    $post()->assertSessionHasNoErrors();
    $invoice = Invoice::query()->sole();
    $line = InvoiceLine::query()->sole();
    // One hour at 100.00, not three times 33.33.
    expect([$line->minutes, $line->net_minor, $line->description])->toBe([60, 10000, '1 Consulting']);
    $post()->assertSessionHasErrors('period_from');

    // A discarded draft and a cancelled invoice give the time back.
    $this->delete("/invoices/{$invoice->id}")->assertSessionHasNoErrors();
    $post()->assertSessionHasNoErrors();
    $invoice = issue(Invoice::query()->sole());
    $post()->assertSessionHasErrors('period_from');
    app(Invoices::class)->cancel($invoice, $this->controller);
    $post()->assertSessionHasNoErrors();
    expect(InvoiceTime::query()->count())->toBe(6)->and(InvoiceTime::query()->whereNotNull('active_key')->count())->toBe(3);

    // A correction after billing is billed next time.
    $entry = TimeEntry::query()->whereDate('work_date', '2026-10-05')->sole();
    app(Timesheets::class)->correct($this->controller, $entry, 80, 'forgot an hour');
    $post('2026-10-05', '2026-10-05')->assertSessionHasNoErrors();
    expect(InvoiceLine::query()->orderByDesc('created_at')->get()->contains(fn (InvoiceLine $l): bool => $l->minutes === 60 && $l->net_minor === 10000))->toBeTrue();
});

it('does not bill time without a rate, and values it once there is one', function () {
    [$project, $employee] = billedProject();
    DB::table('time_entry_valuations')->delete();
    DB::table('rate_rules')->delete();
    $this->actingAs($this->controller)->post('/invoices/from-time', ['project_id' => $project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31'])->assertSessionHasErrors('period_from');
    expect(Invoice::query()->count())->toBe(0)->and(InvoiceTime::query()->count())->toBe(0);

    app(Rates::class)->add('tenant', null, '120', 'EUR', '2026-01-01', $this->controller);
    $this->post('/invoices/from-time', ['project_id' => $project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31'])->assertSessionHasNoErrors();
    expect(InvoiceLine::query()->sole()->net_minor)->toBe(12000);
});

it('bills by time only where time is billed, in the period of the time', function () {
    [$project] = billedProject();
    $data = ['project_id' => $project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31'];
    $project->update(['billing_model' => 'fixed_price']);
    $this->actingAs($this->controller)->post('/invoices/from-time', $data)->assertSessionHasErrors('project_id');
    $project->update(['billing_model' => 'time_and_material']);
    $this->post('/invoices/from-time', $data)->assertSessionHasNoErrors();
    $this->put('/invoices/'.Invoice::query()->sole()->id, ['service_from' => '2026-11-01', 'service_to' => '2026-11-30'])->assertSessionHasErrors('service_from');
});

it('never issues what the person did not see', function () {
    $invoice = draft([freeLine('1', '100')]);
    $seen = app(Invoices::class)->preview($invoice)['seen'];
    app(Invoices::class)->change($invoice, '2026-10-01', '2026-10-31', [freeLine('1', '900')], $this->controller);
    $this->actingAs($this->controller)->post("/invoices/{$invoice->id}/finalize", ['seen' => $seen])->assertSessionHasErrors('invoice');
    $this->post("/invoices/{$invoice->id}/finalize", ['seen' => app(Invoices::class)->preview($invoice)['seen']])->assertSessionHasNoErrors();
    expect($invoice->refresh()->number)->toBe('INV-2026-0001');
});

it('asks for the password before issuing', function () {
    $invoice = draft([freeLine('1', '100')]);
    $this->actingAs($this->controller)->withSession(['auth.password_confirmed_at' => 0])->post("/invoices/{$invoice->id}/finalize", ['seen' => app(Invoices::class)->preview($invoice)['seen']])->assertRedirect('/user/confirm-password');
    expect($invoice->refresh()->number)->toBeNull();
});

it('asks again to issue although the person confirmed a minute ago, and again to cancel (S-1712)', function () {
    $this->answersConfirmations = false;
    $invoice = draft([freeLine('1', '100')]);
    $seen = app(Invoices::class)->preview($invoice)['seen'];
    $codes = app(RecoveryCodes::class)->issue($this->controller);
    $this->actingAs($this->controller)->withSession(['auth.password_confirmed_at' => now()->subMinute()->getTimestamp()]);

    $this->post("/invoices/{$invoice->id}/finalize", ['seen' => $seen])->assertRedirect('/user/confirm-password');
    expect($invoice->refresh()->number)->toBeNull();

    $this->post(route('password.confirm.store'), ['password' => $codes[0]])->assertSessionHasNoErrors();
    $this->get("/invoices/{$invoice->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('confirmed', true));
    $this->post("/invoices/{$invoice->id}/finalize", ['seen' => $seen])->assertSessionHasNoErrors();
    expect($invoice->refresh()->number)->not->toBeNull();

    $this->post("/invoices/{$invoice->id}/cancel")->assertRedirect('/user/confirm-password');
    $this->get("/invoices/{$invoice->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('confirmed', false));
});

it('refuses to issue, cancel or renumber without a confirmation given for it (S-1712)', function () {
    $this->answersConfirmations = false;
    $draft = draft([freeLine('1', '100')]);
    $issued = issue(draft([freeLine('1', '100')]));
    $issued->newQuery()->whereKey($issued->id)->update(['fiscal_reference' => 'FR-1']);
    $this->actingAs($this->controller)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    $edit = ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [freeLine('1', '100')], 'fiscal_reference' => 'FR-2'];

    $this->post("/invoices/{$draft->id}/finalize", ['seen' => app(Invoices::class)->preview($draft)['seen']])->assertRedirect('/user/confirm-password');
    $this->post("/invoices/{$issued->id}/cancel")->assertRedirect('/user/confirm-password');
    $this->put("/invoices/{$issued->id}/fiscal-reference", ['fiscal_reference' => 'FR-2', 'reason' => 'typing error'])->assertRedirect('/user/confirm-password');
    $this->put("/invoices/{$issued->id}", $edit)->assertSessionHasErrors('fiscal_reference');

    expect($draft->refresh()->number)->toBeNull()
        ->and($issued->refresh()->fiscal_reference)->toBe('FR-1')
        ->and(Invoice::query()->where('kind', 'cancellation')->count())->toBe(0);
});

it('takes a confirmation given for one invoice for no other (S-1712)', function () {
    $this->answersConfirmations = false;
    [$first, $second] = [draft([freeLine('1', '100')]), draft([freeLine('1', '200')])];
    $seen = fn (Invoice $invoice): array => ['seen' => app(Invoices::class)->preview($invoice)['seen']];
    $codes = app(RecoveryCodes::class)->issue($this->controller);
    $this->actingAs($this->controller)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);

    $this->post("/invoices/{$first->id}/finalize", $seen($first))->assertRedirect('/user/confirm-password');
    $this->post(route('password.confirm.store'), ['password' => $codes[0]])->assertSessionHasNoErrors();
    $this->post("/invoices/{$second->id}/finalize", $seen($second))->assertRedirect('/user/confirm-password');
    expect($second->refresh()->number)->toBeNull();

    $this->post("/invoices/{$first->id}/finalize", $seen($first))->assertSessionHasNoErrors();
    expect($first->refresh()->number)->not->toBeNull()->and($second->refresh()->number)->toBeNull();
});

it('issues the next invoice without another question for five minutes, and cancels none (S-2150)', function () {
    $this->answersConfirmations = false;
    [$first, $second, $third] = [draft([freeLine('1', '100')]), draft([freeLine('1', '200')]), draft([freeLine('1', '300')])];
    $issue = fn (Invoice $invoice) => $this->post("/invoices/{$invoice->id}/finalize", ['seen' => app(Invoices::class)->preview($invoice)['seen']]);
    $shown = fn (Invoice $invoice, bool $confirmed) => $this->get("/invoices/{$invoice->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('confirmed', $confirmed));
    $codes = app(RecoveryCodes::class)->issue($this->controller);
    $this->actingAs($this->controller)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    $issue($first)->assertRedirect('/user/confirm-password');
    $this->post(route('password.confirm.store'), ['password' => $codes[0]])->assertSessionHasNoErrors();
    $shown($second, false);
    $issue($first)->assertSessionHasNoErrors();

    // The page of the next draft opens its window at once; the issued one asks before it is cancelled.
    $shown($second, true);
    $shown($first, false);
    $issue($second)->assertSessionHasNoErrors();
    expect($second->refresh()->number)->not->toBeNull();
    foreach (['cancel', 'credit', 'correct'] as $action) {
        $this->post("/invoices/{$first->id}/{$action}")->assertRedirect('/user/confirm-password');
    }

    $this->travel(6)->minutes();
    $shown($third, false);
    $issue($third)->assertRedirect('/user/confirm-password');
    expect($third->refresh()->number)->toBeNull()->and(Invoice::query()->where('kind', 'cancellation')->count())->toBe(0);
});

it('does not cancel a paid invoice before its payment is reversed', function () {
    $invoice = issue(draft([freeLine('1', '1000')]));
    app(Invoices::class)->pay($invoice, '2026-11-05', 50000, null, $this->controller);
    $this->actingAs($this->controller)->post("/invoices/{$invoice->id}/cancel")->assertSessionHasErrors('invoice');
    app(Invoices::class)->pay($invoice, '2026-11-05', -50000, 'returned', $this->controller);
    $this->post("/invoices/{$invoice->id}/cancel")->assertSessionHasNoErrors();
    expect(fn () => app(Invoices::class)->pay(issue(draft([freeLine('1', '1')])), '2026-11-06', 100, null, $this->controller))->toThrow(ValidationException::class);
});

it('keeps the printed words of issued documents and protects legal notices', function () {
    $invoice = issue(draft([freeLine('1', '100')]));
    expect($invoice->content()['labels']['invoices:document.invoice'])->toBe('Invoice')
        ->and(StringEditor::isProtected('invoices:legal_notice.reverse_charge'))->toBeTrue()
        ->and((new RegionalFormat('en-GB', 'UTC'))->money(123450, 'RSD'))->toContain('1,234.50');
});

it('records payments up to the total', function () {
    Event::fake([InvoicePaid::class]);
    $invoice = issue(draft([freeLine('1', '1000')]));
    $pay = fn (string $amount): TestResponse => $this->actingAs($this->controller)->post("/invoices/{$invoice->id}/payments", ['amount' => $amount, 'paid_on' => '2026-11-05']);
    $status = fn (): mixed => $this->get("/invoices/{$invoice->id}")->inertiaProps('invoice.status');

    $pay('500')->assertSessionHasNoErrors();
    expect($status())->toBe('partially_paid');
    $pay('690,01')->assertSessionHasErrors('amount');
    $pay('0')->assertSessionHasErrors('amount');
    $pay('1,005')->assertSessionHasErrors('amount');
    $pay('-501')->assertSessionHasErrors('amount');
    Event::assertNotDispatched(InvoicePaid::class);
    $pay('690,00')->assertSessionHasNoErrors();
    expect($status())->toBe('paid');
    Event::assertDispatched(InvoicePaid::class, 1);

    $second = issue(draft([freeLine('1', '10')]));
    $this->get('/invoices?show=open')->assertInertia(fn (AssertableInertia $p) => $p->has('invoices.data', 1)->where('invoices.data.0.id', $second->id)->where('invoices.data.0.overdue_days', 0));
    $this->travelTo('2026-11-22 10:00:00');
    $this->flushSession();
    $this->withSession(['auth.password_confirmed_at' => time()]);
    expect($this->actingAs($this->controller)->get('/invoices?show=open')->inertiaProps('invoices.data.0.overdue_days'))->toBe(3);
});

it('keeps the fiscal reference with a logged reason', function () {
    $invoice = issue(draft([freeLine('1', '1')]));
    $put = fn (array $data): TestResponse => $this->actingAs($this->controller)->put("/invoices/{$invoice->id}/fiscal-reference", $data);
    $put(['fiscal_reference' => 'FR-TEST-0001'])->assertSessionHasNoErrors();
    $put(['fiscal_reference' => 'FR-TEST-0002'])->assertSessionHasErrors('reason');
    $put(['fiscal_reference' => 'FR-TEST-0002', 'reason' => 'typing error'])->assertSessionHasNoErrors();
    expect($invoice->refresh()->fiscal_reference)->toBe('FR-TEST-0002')->and(AuditEntry::query()->where('action', 'invoices.fiscal_reference')->count())->toBe(2);
});

it('renders the PDF of issued documents only', function () {
    $invoice = draft([freeLine('1.5', '33.3333'), freeLine('1', '49.99', 'reduced')]);
    $this->actingAs($this->controller)->get("/invoices/{$invoice->id}/pdf")->assertNotFound();
    issue($invoice);
    $pdf = $this->get("/invoices/{$invoice->id}/pdf")->assertOk();
    expect($pdf->headers->get('Content-Type'))->toBe('application/pdf')->and($pdf->getContent())->toStartWith('%PDF-')->not->toContain('mPDF')
        ->and($pdf->headers->get('X-Robots-Tag'))->toContain('noindex');
});

it('refuses wrong drafts', function (array $line, string $field) {
    $this->actingAs($this->controller)->post('/invoices', ['company_id' => $this->company->id, 'service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [freeLine('1', '1', changes: $line)]])->assertSessionHasErrors($field);
})->with([[['quantity' => '1e3'], 'lines.0.quantity'], [['unit_price' => 'NaN'], 'lines.0.unit_price'], [['rate_class' => 'zero'], 'lines.0.rate_class'], [['net_minor' => '1'], 'lines.0']]);

it('is for finance roles, in their tenant', function () {
    $invoice = issue(draft([freeLine('1', '1')]));
    foreach (['employee', 'project_lead'] as $role) {
        $this->actingAs(invUser($role))->get('/invoices')->assertForbidden();
        $this->get("/invoices/{$invoice->id}/pdf")->assertForbidden();
        $this->post("/invoices/{$invoice->id}/cancel")->assertForbidden();
    }
    $other = Tenant::factory()->create();
    app(TenantContext::class)->run($other, function () use ($invoice) {
        expect(Invoice::query()->find($invoice->id))->toBeNull()->and(fn () => app(Invoices::class)->finalizeUnseen($invoice, $this->controller))->toThrow(ModelNotFoundException::class);
        // Own numbers per tenant.
        expect(DB::transaction(fn () => app(Numbers::class)->next('invoice', 'INV')))->toBe('INV-2026-0001');
    });
});

it('generates a service report that never changes', function () {
    [$project, $employee] = billedProject();
    $post = fn (array $changes = []): TestResponse => $this->post('/service-reports', array_replace(['project_id' => $project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31', 'with_amounts' => true], $changes));
    $this->actingAs($this->controller);
    $post()->assertSessionHasNoErrors();
    $report = ServiceReport::query()->sole();
    $content = $report->content();

    expect($report->number)->toBe('SR-2026-0001')->and($content['minutes'])->toBe(60)->and($content['amounts'])->toBe(['EUR' => 10000])
        ->and(array_column($content['lines'], 'date'))->toBe(['2026-10-05', '2026-10-06', '2026-10-31'])
        ->and($content['totals'])->toEqual(['package' => ['1 Consulting' => 60], 'user' => [$employee->name => 60], 'role' => ['No job role' => 60], 'category' => ['No service category' => 60]])
        ->and(fn () => $report->update(['snapshot' => '{}']))->toThrow(LogicException::class)
        ->and(fn () => $report->refresh()->delete())->toThrow(LogicException::class);

    app(Timesheets::class)->correct($this->controller, TimeEntry::query()->firstOrFail(), 0, 'x');
    expect($report->refresh()->content()['minutes'])->toBe(60);
    $post(['period_from' => '2026-09-01', 'period_to' => '2026-09-30'])->assertSessionHasErrors('period_from');

    expect($this->get(invReportUrl($report, 'pdf'))->assertOk()->getContent())->toStartWith('%PDF-')
        ->and($this->get(invReportUrl($report, 'csv'))->assertOk()->getContent())->toContain('"33.33"');
});

it('lets project leads report hours of their project, never amounts', function () {
    [$project] = billedProject();
    $lead = invUser('project_lead');
    $this->actingAs($lead)->get('/service-reports')->assertForbidden();
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $lead->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id]);
    // As adding a member in the program does; the controller of the first call is still there.
    app(Permissions::class)->flush();
    app()->forgetScopedInstances();
    $data = ['project_id' => $project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31'];

    $this->post('/service-reports', [...$data, 'with_amounts' => true])->assertForbidden();
    $this->post('/service-reports', $data)->assertSessionHasNoErrors();
    $content = ServiceReport::query()->sole()->content();
    expect($content['amounts'])->toBe([])->and(array_keys($content['lines'][0]))->toEqualCanonicalizing(['date', 'user', 'package', 'role', 'category', 'minutes', 'description', 'correction']);
    $mine = ServiceReport::query()->sole();
    $this->get(invReportUrl($mine, 'csv', $lead))->assertOk();

    $this->actingAs($this->controller)->post('/service-reports', [...$data, 'with_amounts' => true])->assertSessionHasNoErrors();
    $priced = ServiceReport::query()->where('with_amounts', true)->sole();
    $this->actingAs($lead)->get(invReportUrl($priced, 'pdf', $lead))->assertNotFound();
    $this->get('/service-reports')->assertInertia(fn (AssertableInertia $p) => $p->has('reports', 1));
});

it('writes valid ZUGFeRD for the reference set', function (string $status, string $country, ?string $vatId, array $lines, string $category, string $seller) {
    if ($seller === 'BA') {
        $this->tenant->update(['country_code' => 'BA']);
        sellerData(['vat_id' => '123456789012', 'tax_number' => null]);
    } elseif ($seller === 'BA outside VAT') {
        $this->tenant->update(['country_code' => 'BA']);
        sellerData(['vat_id' => null, 'tax_number' => '4200000000000', 'vat_status' => 'not_registered']);
    } elseif ($seller === 'small') {
        sellerData(['vat_id' => null, 'vat_status' => 'small_business']);
    } elseif ($seller === 'no tax number') {
        sellerData(['tax_number' => null]);
    }
    $company = invCompany($status, $country, $vatId);
    $company->update(['einvoice_format' => 'zugferd']);
    $invoice = issue(draft($lines, $company));
    $xml = $invoice->content()['xml'];
    $doc = new DOMDocument;
    $doc->loadXML($xml);
    $x = new DOMXPath($doc);
    $x->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');
    $sum = fn (string $p): int => (int) array_sum(array_map(fn (DOMNode $n): int => (int) round(((float) $n->textContent) * 100), iterator_to_array($x->query($p))));

    expect(app(EInvoice::class)->validate($xml))->toBe([])
        ->and($x->evaluate('string(//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax/ram:CategoryCode)'))->toBe($category)
        // BR-CO-10, 13, 14, 15: the parts add up to the totals.
        ->and($sum('//ram:SpecifiedTradeSettlementLineMonetarySummation/ram:LineTotalAmount'))->toBe($invoice->net_minor)
        ->and($sum('//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax/ram:BasisAmount'))->toBe($invoice->net_minor)
        ->and($sum('//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax/ram:CalculatedAmount'))->toBe($invoice->tax_minor)
        ->and($sum('//ram:GrandTotalAmount'))->toBe($invoice->gross_minor)
        ->and($x->query('//ram:ChargeAmount[starts-with(., "-")]')->length)->toBe(0);
    // BR-CO-26 and BR-CO-09.
    expect($x->query('//ram:SellerTradeParty/ram:ID')->length)->toBe(1);
    foreach ($x->query('//ram:ID[@schemeID="VA"]') as $node) {
        expect($node->textContent)->toMatch('/^[A-Z]{2}/');
    }
    if ($category === 'O') {
        expect($x->query('//ram:ID[@schemeID="VA"]')->length)->toBe(0)->and($x->query('//ram:RateApplicablePercent')->length)->toBe(0);
    }
    $this->actingAs($this->controller)->get("/invoices/{$invoice->id}/xml")->assertOk()->assertHeader('Content-Type', 'application/xml');
    $pdf = $this->get("/invoices/{$invoice->id}/pdf")->assertOk()->getContent();
    expect($pdf)->toContain('factur-x.xml')->toContain('/AFRelationship');

    $cancellation = app(Invoices::class)->cancel($invoice, $this->controller);
    expect(app(EInvoice::class)->validate($cancellation->content()['xml']))->toBe([])->and($cancellation->content()['xml'])->toContain('>384<')->toContain("<ram:IssuerAssignedID>{$invoice->number}<");
})->with([
    'domestic' => ['domestic', 'DE', null, [freeLine('2', '100')], 'S', 'DE'],
    'mixed rates and a discount line' => ['domestic', 'DE', null, [freeLine('10', '100'), freeLine('1', '-50', changes: ['description' => 'Rabatt & <b>']), freeLine('1', '49.99', 'reduced')], 'S', 'DE'],
    'reverse charge' => ['eu_business', 'AT', 'ATU12345678', [freeLine('40', '100', changes: ['unit' => 'hour'])], 'AE', 'DE'],
    'outside the EU' => ['non_eu_business', 'CH', null, [freeLine('1', '2500')], 'O', 'DE'],
    'outside the EU, VAT ID only' => ['non_eu_business', 'CH', null, [freeLine('1', '2500')], 'O', 'no tax number'],
    'small business' => ['domestic', 'DE', null, [freeLine('1', '1000')], 'E', 'small'],
    'BA seller to DE' => ['eu_business', 'DE', 'DE123456789', [freeLine('40', '100')], 'AE', 'BA'],
    'BA seller outside the VAT system, two rate classes' => ['eu_business', 'DE', 'DE123456789', [freeLine('1', '100'), freeLine('1', '50', 'reduced')], 'AE', 'BA outside VAT'],
    'BA seller outside the VAT system to DE' => ['eu_business', 'DE', 'DE123456789', [freeLine('40', '100')], 'AE', 'BA outside VAT'],
]);

it('writes time lines without rounding twice', function () {
    $this->company->update(['einvoice_format' => 'zugferd']);
    [$project] = billedProject();
    $this->actingAs($this->controller)->post('/invoices/from-time', ['project_id' => $project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-06']);
    $xml = issue(Invoice::query()->sole())->content()['xml'];
    expect($xml)->toContain('<ram:BilledQuantity unitCode="MIN">40<')->toContain('<ram:BasisQuantity unitCode="MIN">60<')->toContain('<ram:LineTotalAmount>66.67<');
});

it('asks for everything an XRechnung needs', function () {
    $this->company->update(['einvoice_format' => 'xrechnung_cii']);
    sellerData(['iban' => null, 'contact_phone' => null]);
    $invoice = draft([freeLine('1', '100')]);
    expect(app(Invoices::class)->preview($invoice)['problems'])->toBe(['x_leitweg', 'x_contact', 'x_iban', 'x_email']);
    sellerData();
    app(Companies::class)->update($this->company, ['company' => ['leitweg_id' => '04011000-1234512345-06'], 'contacts' => [['last_name' => 'Amt', 'email' => 'rechnung@amt.test', 'invoice_recipient' => true]]], $this->controller);
    $xml = issue($invoice)->content()['xml'];
    expect(app(EInvoice::class)->validate($xml))->toBe([])->and($xml)->toContain('xrechnung_3.0')->toContain('<ram:BuyerReference>04011000-1234512345-06<')->toContain('schemeID="EM">rechnung@amt.test<');
});

it('fills an empty test installation with sample data, once and never in production', function () {
    Company::query()->toBase()->delete();
    $this->artisan('projektrack:demo', ['tenant' => $this->tenant->slug])->assertSuccessful();
    expect(Company::query()->count())->toBe(3)->and(Project::query()->count())->toBe(5)->and(TimeEntry::query()->where('status', '!=', 'approved')->count())->toBe(0)
        ->and(TimeEntry::query()->count())->toBeGreaterThan(200)->and(ServiceReport::query()->count())->toBe(5)->and(Invoice::query()->pluck('number')->all())->toBe([null, null]);
    app(TenantContext::class)->set($this->tenant);
    $this->artisan('projektrack:demo', ['tenant' => $this->tenant->slug])->assertFailed();
    $this->app['env'] = 'production';
    $this->artisan('projektrack:demo', ['tenant' => $this->tenant->slug])->assertFailed();
    $this->app['env'] = 'testing';
});

it('lets a person choose the tax case, with a reason and only of the country', function () {
    $invoice = draft([freeLine('1', '100')], invCompany('private', 'CH', null));
    expect(app(Invoices::class)->preview($invoice)['problems'])->toBe(['tax_private_outside_eu']);
    $put = fn (array $d): TestResponse => $this->put("/invoices/{$invoice->id}/tax-case", $d);
    $this->actingAs($this->controller);
    $put(['case' => 'DE_DOMESTIC_STANDARD', 'reason' => 'too short'])->assertSessionHasErrors('reason');
    $put(['case' => 'BA_DOMESTIC_STANDARD', 'reason' => 'Confirmed by the accountant on the phone'])->assertSessionHasErrors('case');
    $put(['case' => 'DE_DOMESTIC_STANDARD', 'reason' => 'Confirmed by the accountant on the phone'])->assertSessionHasNoErrors();
    $issued = issue($invoice->refresh());
    expect($issued->tax_minor)->toBe(1900)->and($issued->content()['override']['case'])->toBe('DE_DOMESTIC_STANDARD')->and($issued->content()['override']['original'])->toBe(['review:private_outside_eu'])
        ->and(AuditEntry::query()->where('action', 'invoices.tax_overridden')->sole()->contextData()['case'])->toBe('DE_DOMESTIC_STANDARD');
    $put(['case' => null, 'reason' => 'Confirmed by the accountant on the phone'])->assertSessionHasErrors('invoice');
    $this->actingAs(invUser('project_lead'));
    $put(['case' => null, 'reason' => 'Confirmed by the accountant on the phone'])->assertForbidden();
});

it('credits parts of lines with their tax, never more than is left', function () {
    $this->company->update(['einvoice_format' => 'zugferd']);
    $invoice = issue(draft([freeLine('3', '33.33'), freeLine('1', '49.99', 'reduced')]));
    $credit = fn (array $lines): TestResponse => $this->actingAs($this->controller)->post("/invoices/{$invoice->id}/credit", ['lines' => $lines, 'reason' => 'Discount agreed later']);
    $credit([])->assertSessionHasErrors('lines');
    $credit(['1' => '100'])->assertSessionHasErrors('lines.1');
    $credit(['9' => '1'])->assertSessionHasErrors('lines');
    $credit(['1' => '50', '2' => '10,00'])->assertSessionHasNoErrors();
    $note = Invoice::query()->where('kind', 'credit_note')->sole();
    expect([$note->number, $note->net_minor, $note->tax_minor, $note->gross_minor])->toBe(['CN-2026-0001', -6000, -1020, -7020])
        ->and($note->content()['cancels'])->toBe($invoice->number)
        ->and(app(EInvoice::class)->validate($note->content()['xml']))->toBe([])
        ->and($invoice->refresh()->openMinor())->toBe($invoice->gross_minor - 7020);
    $credit(['1' => '50'])->assertSessionHasErrors('lines.1');
    $credit(['1' => '49,99'])->assertSessionHasNoErrors();
    expect($invoice->refresh()->credited_minor)->toBe(-(9999 + 1900 + 1000 + 70));

    // The rest is paid; the invoice is settled and cannot be cancelled.
    $open = $invoice->refresh()->openMinor();
    expect(fn () => app(Invoices::class)->pay($invoice, '2026-11-05', $open + 1, null, $this->controller))->toThrow(ValidationException::class);
    app(Invoices::class)->pay($invoice, '2026-11-05', $open, null, $this->controller);
    expect($this->get("/invoices/{$invoice->id}")->inertiaProps('invoice.status'))->toBe('paid');
    $this->post("/invoices/{$invoice->id}/cancel")->assertSessionHasErrors('invoice');
    $this->get("/invoices/{$note->id}/pdf")->assertOk();
});

it('issues in German with the German notice once', function () {
    $company = invCompany('eu_business', 'AT', 'ATU12345678');
    $company->update(['document_locale' => 'de']);
    $content = issue(draft([freeLine('1', '100')], $company))->content();
    expect($content['notices'])->toBe(['Steuerschuldnerschaft des Leistungsempfängers.'])->and($content['labels']['invoices:document.invoice'])->toBe('Rechnung');
});

it('never credits more than a tax group holds, whatever was paid', function () {
    $invoice = issue(draft([freeLine('1', '1000'), freeLine('1', '-200', changes: ['description' => 'Rabatt'])]));
    app(Invoices::class)->pay($invoice, '2026-11-05', 1, null, $this->controller);
    expect(fn () => app(Invoices::class)->credit($invoice, [1 => 100000], 'x', $this->controller))->toThrow(ValidationException::class);
    app(Invoices::class)->credit($invoice, [1 => 80000], 'x', $this->controller);
    expect($invoice->refresh()->credited_minor)->toBe(-$invoice->gross_minor);
});

it('never credits more than the invoice when a tax group is negative', function () {
    $invoice = issue(draft([freeLine('1', '1000'), freeLine('1', '-200', 'reduced')]));
    expect($invoice->gross_minor)->toBe(97600)->and(fn () => app(Invoices::class)->credit($invoice, [1 => 100000], 'x', $this->controller))->toThrow(ValidationException::class);
});

it('returns exactly the tax that was charged over many small notes', function () {
    $invoice = issue(draft([freeLine('1', '0.50'), freeLine('1', '10', 'reduced')]));
    foreach (range(1, 16) as $i) {
        app(Invoices::class)->credit($invoice, [1 => 3], 'x', $this->controller);
    }
    app(Invoices::class)->credit($invoice, [1 => 2, 2 => 1000], 'x', $this->controller);
    expect($invoice->refresh()->credited_minor)->toBe(-$invoice->gross_minor)->and($invoice->openMinor())->toBe(0);
});

it('lets money be returned after a credit and tells payment once', function () {
    Event::fake([InvoicePaid::class]);
    $paid = issue(draft([freeLine('1', '100')]));
    app(Invoices::class)->pay($paid, '2026-11-05', 11900, null, $this->controller);
    app(Invoices::class)->credit($paid, [1 => 5000], 'x', $this->controller);
    app(Invoices::class)->pay($paid, '2026-11-05', -2000, 'first part', $this->controller);
    app(Invoices::class)->pay($paid, '2026-11-05', -3950, 'rest', $this->controller);
    expect($paid->refresh()->openMinor())->toBe(0);
    Event::assertDispatchedTimes(InvoicePaid::class, 1);

    // The rest is credited, not paid: paid as well.
    $second = issue(draft([freeLine('1', '100')]));
    app(Invoices::class)->pay($second, '2026-11-05', 10710, null, $this->controller);
    app(Invoices::class)->credit($second, [1 => 1000], 'x', $this->controller);
    expect($second->refresh()->openMinor())->toBe(0);
    Event::assertDispatchedTimes(InvoicePaid::class, 2);

    // Fully credited and never paid is not a payment.
    $third = issue(draft([freeLine('1', '100')]));
    app(Invoices::class)->credit($third, [1 => 10000], 'x', $this->controller);
    Event::assertDispatchedTimes(InvoicePaid::class, 2);
});

it('never lets a person choose VAT for a seller who may not charge it', function () {
    $invoice = draft([freeLine('1', '100')]);
    app(Invoices::class)->override($invoice, TaxCase::DeStandard, 'Confirmed by the accountant', $this->controller);
    sellerData(['vat_status' => 'small_business']);
    expect(app(Invoices::class)->preview($invoice->refresh())['problems'])->toContain('tax_seller_status');
    sellerData();
    app(Invoices::class)->override($invoice, TaxCase::EuB2bReverseCharge, 'Confirmed by the accountant', $this->controller);
    expect(app(Invoices::class)->preview($invoice->refresh())['problems'])->toContain('tax_vat_id_missing');
});

it('writes the same amounts as UBL', function () {
    $this->company->update(['einvoice_format' => 'xrechnung_ubl', 'leitweg_id' => '04011000-1234512345-06']);
    app(Companies::class)->update($this->company, ['company' => [], 'contacts' => [['last_name' => 'Amt', 'email' => 'rechnung@amt.test', 'invoice_recipient' => true]]], $this->controller);
    $invoice = issue(draft([freeLine('3', '33.33'), freeLine('1', '49.99', 'reduced')]));
    $doc = new DOMDocument;
    $doc->loadXML($invoice->content()['xml']);
    $x = new DOMXPath($doc);
    $x->registerNamespace('b', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
    $x->registerNamespace('a', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
    $text = fn (string $p): string => $x->evaluate("string({$p})");
    expect($doc->documentElement->localName)->toBe('Invoice')
        ->and($text('/*/b:ID'))->toBe($invoice->number)->and($text('/*/b:BuyerReference'))->toBe('04011000-1234512345-06')->and($text('/*/b:CustomizationID'))->toContain('xrechnung_3.0')
        ->and($text('/*/a:LegalMonetaryTotal/b:PayableAmount'))->toBe(Amount::decimal($invoice->gross_minor, 'EUR'))
        ->and($text('/*/a:TaxTotal/b:TaxAmount'))->toBe(Amount::decimal($invoice->tax_minor, 'EUR'))
        ->and($x->query('/*/a:InvoiceLine')->length)->toBe(2)->and($text('(/*/a:InvoiceLine)[1]/b:LineExtensionAmount'))->toBe('99.99');
});

it('writes the report as a Word document', function () {
    [$project] = billedProject();
    $this->actingAs($this->controller)->post('/service-reports', ['project_id' => $project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31', 'with_amounts' => true]);
    $file = tempnam(sys_get_temp_dir(), 'd');
    file_put_contents($file, $this->get(invReportUrl(ServiceReport::query()->sole(), 'docx'))->assertOk()->getContent());
    $zip = new ZipArchive;
    $zip->open($file);
    $xml = (string) $zip->getFromName('word/document.xml');
    $zip->close();
    unlink($file);
    expect(@simplexml_load_string($xml))->not->toBeFalse()->and($xml)->toContain('SR-2026-0001')->toContain('1 Consulting')->toContain('100.00')->not->toContain('PHPWord');
});

it('mails issued invoices to known contacts only', function () {
    $sent = [];
    Event::listen(MessageSending::class, function ($e) use (&$sent) {
        $sent[] = $e->message;
    });
    app(Companies::class)->update($this->company, ['company' => [], 'contacts' => [['last_name' => 'Billing', 'email' => 'billing@customer.test', 'invoice_recipient' => true], ['last_name' => 'Other', 'email' => 'other@customer.test', 'invoice_recipient' => false]]], $this->controller);
    // Contacts of some days ago: one of the last day asks for a second look (S-1845).
    Contact::query()->update(['email_since' => now()->subDays(2)]);
    $invoice = draft([freeLine('1', '100')]);
    $post = fn (array $to): TestResponse => $this->actingAs($this->controller)->post("/invoices/{$invoice->id}/send", ['recipients' => $to]);
    $post(['billing@customer.test'])->assertUnprocessable();
    issue($invoice);
    $post(['not-an-address'])->assertSessionHasErrors('recipients.0');
    expect(InvoiceDelivery::query()->count())->toBe(0);
    // Through the real queue: its worker starts without any tenant.
    config(['queue.default' => 'database']);
    $post(['billing@customer.test'])->assertSessionHasNoErrors();
    expect(InvoiceDelivery::query()->sole()->status)->toBe('queued');
    $this->artisan('queue:work', ['connection' => 'database', '--once' => true]);
    app(TenantContext::class)->set($this->tenant);
    expect(InvoiceDelivery::query()->sole()->status)->toBe('sent')->and($sent)->toHaveCount(1)->and($sent[0]->getSubject())->toBe('Invoice INV-2026-0001')->and($sent[0]->getAttachments()[0]->getFilename())->toBe('INV-2026-0001.pdf')->and($sent[0]->getTo()[0]->getAddress())->toBe('billing@customer.test')->and(AuditEntry::query()->where('action', 'invoices.sent')->count())->toBe(1);
});

it('exports the report as a workbook with formulas', function () {
    [$project, $employee] = billedProject();
    $entry = app(Timesheets::class)->book($employee, TimeEntry::query()->firstOrFail()->work_package_id, '2026-10-12', 30, '=1+1');
    app(Timesheets::class)->submitWeek($employee, '2026-10-12');
    app(Timesheets::class)->approve($this->controller, [$entry->id]);
    $this->actingAs($this->controller)->post('/service-reports', ['project_id' => $project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31', 'with_amounts' => true]);
    $file = tempnam(sys_get_temp_dir(), 'x');
    file_put_contents($file, $this->get(invReportUrl(ServiceReport::query()->sole(), 'xlsx'))->assertOk()->getContent());
    $sheet = IOFactory::load($file)->getActiveSheet();
    unlink($file);
    $texts = array_map(fn (int $r): mixed => $sheet->getCell("D{$r}")->getDataType().':'.$sheet->getCell("D{$r}")->getValue(), [2, 3, 4, 5]);
    expect($texts)->toContain('s:=1+1')
        ->and($sheet->getCell('E6')->getValue())->toBe('=SUM(E2:E5)')->and(round($sheet->getCell('E6')->getCalculatedValue() * 1440))->toBe(90.0)
        ->and((string) $sheet->getCell('G6')->getValue())->toStartWith('=SUM(G')->and($sheet->getCell('G6')->getCalculatedValue())->toEqual(150);
});

it('decides the tax again when the customer changes after drafting', function () {
    $invoice = draft([freeLine('1', '100')]);
    $before = app(Invoices::class)->preview($invoice)['seen'];
    app(Companies::class)->update($this->company, ['company' => [], 'tax' => ['tax_status' => 'eu_business', 'country_code' => 'AT', 'vat_id' => 'ATU12345678'], 'address' => ['line1' => 'Weg 2', 'city' => 'Wien', 'postal_code' => '1010', 'country_code' => 'AT']], $this->controller);

    $finalize = fn (string $seen): TestResponse => $this->actingAs($this->controller)->post("/invoices/{$invoice->id}/finalize", ['seen' => $seen]);
    $finalize($before)->assertSessionHasErrors('invoice');
    expect($invoice->refresh()->number)->toBeNull();
    $finalize(app(Invoices::class)->preview($invoice)['seen'])->assertSessionHasNoErrors();
    expect([$invoice->refresh()->number, $invoice->tax_minor, $invoice->content()['groups'][0]['category']])->toBe(['INV-2026-0001', 0, 'AE']);
});

it('takes the tax status of the last day of the service', function () {
    app(Companies::class)->update($this->company, ['company' => [], 'tax' => ['tax_status' => 'eu_business', 'country_code' => 'AT', 'vat_id' => 'ATU12345678', 'valid_from' => '2026-11-01']], $this->controller);
    $october = issue(draft([freeLine('1', '100')]));
    $november = issue(app(Invoices::class)->draft($this->company->id, '2026-10-15', '2026-11-01', [freeLine('1', '100')], $this->controller));
    expect([$october->tax_minor, $november->tax_minor])->toBe([1900, 0]);
});

it('bills and reports a rate change in the middle of the month', function () {
    $project = Project::query()->create(['number' => 'P-00001', 'name' => 'GG', 'company_id' => $this->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $employee = invUser('employee');
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $employee->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'Consulting', 'billable' => true], null);
    app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', $this->controller);
    app(Rates::class)->add('tenant', null, '110', 'EUR', '2026-10-16', $this->controller);
    foreach (['2026-10-14' => 20, '2026-10-15' => 20, '2026-10-16' => 20, '2026-10-30' => 5] as $date => $minutes) {
        $entry = app(Timesheets::class)->book($employee, $package->id, $date, $minutes, 'Analysis');
        app(Timesheets::class)->submitWeek($employee, $date);
        app(Timesheets::class)->approve($this->controller, [$entry->id]);
    }
    $period = ['project_id' => $project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31'];
    $this->actingAs($this->controller)->post('/service-reports', [...$period, 'with_amounts' => true])->assertSessionHasNoErrors();
    $this->post('/invoices/from-time', $period)->assertSessionHasNoErrors();

    // 40 minutes at 100 and 25 at 110, each rounded once.
    $invoice = Invoice::query()->sole();
    expect($invoice->lines()->get()->map(fn (InvoiceLine $l): array => [$l->minutes, $l->unit_price, $l->net_minor])->all())->toBe([[40, '100.0000', 6667], [25, '110.0000', 4583]])
        ->and($invoice->net_minor)->toBe(11250)
        ->and(ServiceReport::query()->sole()->content()['amounts'])->toBe(['EUR' => 11250])
        ->and(issue($invoice)->tax_minor)->toBe(2138);
});

it('counts people with the same name apart in a report', function () {
    [$project, $employee] = billedProject();
    $namesake = invUser('employee');
    $namesake->update(['name' => $employee->name]);
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $namesake->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    app()->forgetScopedInstances();
    $entry = app(Timesheets::class)->book($namesake, TimeEntry::query()->firstOrFail()->work_package_id, '2026-10-05', 45, 'Other work');
    app(Timesheets::class)->submitWeek($namesake, '2026-10-05');
    app(Timesheets::class)->approve($this->controller, [$entry->id]);

    $this->actingAs($this->controller)->post('/service-reports', ['project_id' => $project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31'])->assertSessionHasNoErrors();
    $content = ServiceReport::query()->sole()->content();
    expect($content['minutes'])->toBe(105)->and($content['totals']['user'])->toHaveCount(2);
});

it('credits reverse charge without tax and in its category', function () {
    $invoice = issue(draft([freeLine('1', '100')], invCompany('eu_business', 'AT', 'ATU12345678')));
    $note = app(Invoices::class)->credit($invoice, [1 => 3333], 'Discount', $this->controller);
    expect([$note->net_minor, $note->tax_minor, $note->gross_minor, $note->content()['groups'][0]['category']])->toBe([-3333, 0, -3333, 'AE'])
        ->and($note->content()['notices'])->toBe($invoice->content()['notices'])->and($invoice->refresh()->openMinor())->toBe(6667);
});

it('numbers cancellations and credit notes in one sequence without gaps', function () {
    $first = issue(draft([freeLine('1', '100')]));
    $second = issue(draft([freeLine('1', '100')]));
    $note = app(Invoices::class)->credit($first, [1 => 100], 'x', $this->controller);
    // Refused: no number is used.
    $this->actingAs($this->controller)->post("/invoices/{$first->id}/cancel")->assertSessionHasErrors('invoice');
    $this->post("/invoices/{$first->id}/credit", ['lines' => ['1' => '100'], 'reason' => 'x'])->assertSessionHasErrors('lines.1');
    $cancellation = app(Invoices::class)->cancel($second, $this->controller);
    expect([$note->number, $cancellation->number])->toBe(['CN-2026-0001', 'CN-2026-0002'])->and($second->refresh()->status)->toBe('cancelled');
    // A cancelled invoice takes neither money nor credit.
    $this->post("/invoices/{$second->id}/payments", ['amount' => '1', 'paid_on' => '2026-11-05'])->assertSessionHasErrors('amount');
    $this->post("/invoices/{$second->id}/credit", ['lines' => ['1' => '1'], 'reason' => 'x'])->assertSessionHasErrors('lines');
});

it('knows amounts without minor units', function () {
    $company = invCompany('eu_business', 'AT', 'ATU12345678');
    $company->update(['currency' => 'JPY']);
    $invoice = issue(draft([freeLine('1', '1000.5')], $company));
    expect($invoice->gross_minor)->toBe(1001);
    $pay = fn (string $amount): TestResponse => $this->actingAs($this->controller)->post("/invoices/{$invoice->id}/payments", ['amount' => $amount, 'paid_on' => '2026-11-05']);
    $pay('1000.5')->assertSessionHasErrors('amount');
    $pay('1001')->assertSessionHasNoErrors();
    expect($invoice->refresh()->paid_minor)->toBe(1001)->and($invoice->openMinor())->toBe(0);
});

it('is due after the leap day', function () {
    $this->travelTo('2028-02-20 09:00:00');
    expect(issue(draft([freeLine('1', '1')]))->due_date?->toDateString())->toBe('2028-03-05');
});

it('keeps an issued invoice in the database itself', function () {
    $invoice = issue(draft([freeLine('1', '100')]));
    expect(fn () => DB::transaction(fn () => DB::table('invoices')->where('id', $invoice->id)->delete()))->toThrow(QueryException::class)
        ->and(Invoice::query()->whereKey($invoice->id)->exists())->toBeTrue();
});

it('keeps formulas out of the CSV', function () {
    [$project, $employee] = billedProject();
    $entry = app(Timesheets::class)->book($employee, TimeEntry::query()->firstOrFail()->work_package_id, '2026-10-12', 30, '=HYPERLINK("x")');
    app(Timesheets::class)->submitWeek($employee, '2026-10-12');
    app(Timesheets::class)->approve($this->controller, [$entry->id]);
    $this->actingAs($this->controller)->post('/service-reports', ['project_id' => $project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31']);
    expect($this->get(invReportUrl(ServiceReport::query()->sole(), 'csv'))->getContent())->toContain('"\'=HYPERLINK(""x"")"');
});

/*
 * S-0961: a draft invoice from an approved service report.
 */

/** @return array{0: Project, 1: WorkPackage, 2: WorkPackage} */
function reportProject(): array
{
    app(TenantModules::class)->enable('rates');
    $project = Project::query()->create(['number' => 'P-00001', 'name' => 'GG', 'company_id' => test()->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $consulting = app(WorkBreakdown::class)->add($project, ['name' => 'Consulting', 'billable' => true], null);
    $support = app(WorkBreakdown::class)->add($project, ['name' => 'Support', 'billable' => true], null);

    return [$project, $consulting, $support];
}

/** A member of the project in a job role with a sales rate from 2026-01-01. */
function reportPerson(Project $project, string $role, string $rate): User
{
    $user = invUser('employee');
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    $jobRole = JobRole::query()->create(['name' => $role]);
    UserJobRole::query()->create(['user_id' => $user->id, 'job_role_id' => $jobRole->id, 'valid_from' => '2026-01-01']);
    app(Rates::class)->add('job_role', $jobRole->id, $rate, 'EUR', '2026-01-01', test()->controller);
    app()->forgetScopedInstances();

    return $user;
}

function reportBook(User $user, WorkPackage $package, string $date, int $minutes): TimeEntry
{
    $entry = app(Timesheets::class)->book($user, $package->id, $date, $minutes, 'Work');
    app(Timesheets::class)->submitWeek($user, $date);
    app(Timesheets::class)->approve(test()->controller, [(string) $entry?->id]);

    return $entry->refresh();
}

/** The October report with amounts, approved by the controller. */
function approvedReport(Project $project, bool $amounts = true): ServiceReport
{
    test()->actingAs(test()->controller)->post('/service-reports', ['project_id' => $project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31', 'with_amounts' => $amounts])->assertSessionHasNoErrors();
    $report = ServiceReport::query()->orderByDesc('number')->orderByDesc('version')->firstOrFail();
    test()->post("/service-reports/{$report->id}/approve")->assertSessionHasNoErrors();

    return $report->refresh();
}

/** @param array<string, string> $data */
function fromReport(ServiceReport $report, array $data = []): TestResponse
{
    return test()->actingAs(test()->controller)->post('/invoices/from-report', ['report_id' => $report->id, ...$data]);
}

/** @return list<array{0: string, 1: int|null, 2: int}> */
function invoiceLines(): array
{
    return InvoiceLine::query()->orderBy('position')->get()->map(fn (InvoiceLine $l): array => [$l->description, $l->minutes, $l->net_minor])->values()->all();
}

it('drafts an invoice from an approved service report of 42.5 h, per work package, in the currency of the project and the language of the client', function () {
    Storage::fake('local');
    $this->company->update(['document_locale' => 'de', 'currency' => 'CHF']);
    [$project, $consulting] = reportProject();
    $senior = reportPerson($project, 'Senior IT Project Lead', '100');
    foreach (['2026-10-05', '2026-10-06', '2026-10-07', '2026-10-08', '2026-10-09'] as $date) {
        reportBook($senior, $consulting, $date, 480);
    }
    reportBook($senior, $consulting, '2026-10-12', 150);
    $report = approvedReport($project);
    expect([$report->content()['minutes'], $report->content()['amounts']])->toBe([2550, ['EUR' => 425000]]);

    fromReport($report)->assertSessionHasNoErrors()->assertRedirect();
    $invoice = Invoice::query()->sole();
    expect([$invoice->status, $invoice->number, $invoice->currency, $invoice->locale, $invoice->service_report_id, $invoice->project_id, $invoice->service_from->toDateString(), $invoice->service_to->toDateString(), $invoice->net_minor])
        ->toBe(['draft', null, 'EUR', 'de', $report->id, $project->id, '2026-10-01', '2026-10-31', 425000])
        ->and(invoiceLines())->toBe([['1 Consulting', 2550, 425000]])
        ->and(InvoiceLine::query()->sole()->unit)->toBe('hour')
        ->and(Amount::line('42.5', (string) InvoiceLine::query()->sole()->unit_price, 'EUR'))->toBe(425000)
        ->and(InvoiceTime::query()->where('invoice_id', $invoice->id)->whereNotNull('active_key')->count())->toBe(6)
        ->and(AuditEntry::query()->where('action', 'invoices.drafted')->sole()->contextData())->toMatchArray(['service_report' => 'SR-2026-0001', 'group_by' => 'package']);
    // The report version links to its draft.
    $this->get('/service-reports')->assertInertia(fn (AssertableInertia $p) => $p->where('reports.0.invoice', "/invoices/{$invoice->id}")->where('reports.0.may_invoice', false));
});

it('drafts the same invoice from a report whatever its look (S-1840)', function () {
    Storage::fake('local');
    [$project, $consulting, $support] = reportProject();
    $senior = reportPerson($project, 'Senior', '91');
    foreach (['2026-10-05', '2026-10-06', '2026-10-07'] as $date) {
        reportBook($senior, $consulting, $date, 20);
        reportBook($senior, $support, $date, 40);
    }
    $drafted = [];
    foreach ([[], ['columns' => ['user', 'package'], 'group' => 'user', 'order' => 'date_desc']] as $look) {
        $this->actingAs($this->controller)->post('/service-reports', ['project_id' => $project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31', 'with_amounts' => true, ...($look === [] ? [] : ['look' => $look])])->assertSessionHasNoErrors();
        $report = ServiceReport::query()->orderByDesc('number')->firstOrFail();
        $this->post("/service-reports/{$report->id}/approve")->assertSessionHasNoErrors();
        fromReport($report)->assertSessionHasNoErrors()->assertRedirect();
        $draft = Invoice::query()->sole();
        $drafted[] = [$draft->net_minor, invoiceLines()];
        app(Invoices::class)->discard($draft, $this->controller);
    }
    expect($drafted[1])->toBe($drafted[0])->and($drafted[0][0])->toBe($report->content()['amounts']['EUR']);
});

it('groups per work package or per job role and rounds once per group and rate, to the total of the report', function () {
    Storage::fake('local');
    [$project, $consulting, $support] = reportProject();
    $junior = reportPerson($project, 'Junior Consultant', '1');
    $architect = reportPerson($project, 'Technical Architect', '0.3');
    foreach (['2026-10-05', '2026-10-06', '2026-10-07'] as $date) {
        reportBook($junior, $consulting, $date, 1);
    }
    reportBook($architect, $consulting, '2026-10-08', 1);
    reportBook($architect, $support, '2026-10-09', 60);
    $report = approvedReport($project);
    // 3 minutes at 1.00 are 0.05 (the rows alone 0.06), 1 minute at 0.30 is 0.01, an hour at 0.30 is 0.30.
    expect($report->content()['amounts'])->toBe(['EUR' => 36]);

    fromReport($report, ['group_by' => 'package'])->assertSessionHasNoErrors();
    expect(invoiceLines())->toBe([['1 Consulting', 1, 1], ['1 Consulting', 3, 5], ['2 Support', 60, 30]])->and(Invoice::query()->sole()->net_minor)->toBe(36);

    $this->delete('/invoices/'.Invoice::query()->sole()->id)->assertSessionHasNoErrors();
    fromReport($report, ['group_by' => 'role'])->assertSessionHasNoErrors();
    // 61 minutes at 0.30 are 0.305, rounded half up once.
    expect(invoiceLines())->toBe([['Junior Consultant', 3, 5], ['Technical Architect', 61, 31]])->and(Invoice::query()->sole()->net_minor)->toBe(36);
});

it('refuses lines per job role that would round to another total than the report', function () {
    Storage::fake('local');
    [$project, $consulting, $support] = reportProject();
    $person = reportPerson($project, 'Junior Consultant', '80');
    reportBook($person, $consulting, '2026-10-05', 7);
    reportBook($person, $support, '2026-10-06', 7);
    $report = approvedReport($project);
    // 7 minutes at 80.00 are 9.33 per package; 14 minutes in one line would be 18.67.
    expect($report->content()['amounts'])->toBe(['EUR' => 1866]);

    fromReport($report, ['group_by' => 'role'])->assertSessionHasErrors('group_by');
    fromReport($report, ['group_by' => 'hours'])->assertSessionHasErrors('group_by');
    expect(Invoice::query()->count())->toBe(0)->and(InvoiceTime::query()->count())->toBe(0);
    fromReport($report)->assertSessionHasNoErrors();
    expect(Invoice::query()->sole()->net_minor)->toBe(1866);
});

it('puts a report version into one invoice only and its time into one draft only', function () {
    Storage::fake('local');
    [$project, $consulting] = reportProject();
    $person = reportPerson($project, 'Junior Consultant', '80');
    reportBook($person, $consulting, '2026-10-05', 60);
    $report = approvedReport($project);
    $byTime = fn (): TestResponse => $this->post('/invoices/from-time', ['project_id' => $project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31']);

    fromReport($report)->assertSessionHasNoErrors();
    fromReport($report)->assertSessionHasErrors('report_id');
    $byTime()->assertSessionHasErrors('period_from');
    expect(Invoice::query()->count())->toBe(1);

    // Time already in another draft is not billed again through the report.
    $this->delete('/invoices/'.Invoice::query()->sole()->id)->assertSessionHasNoErrors();
    $byTime()->assertSessionHasNoErrors();
    fromReport($report)->assertSessionHasErrors('report_id');
    expect(Invoice::query()->count())->toBe(1)->and(Invoice::query()->sole()->service_report_id)->toBeNull();
});

it('releases the report and its time when the draft is discarded, without taking a number', function () {
    Storage::fake('local');
    [$project, $consulting] = reportProject();
    $person = reportPerson($project, 'Junior Consultant', '80');
    reportBook($person, $consulting, '2026-10-05', 60);
    $report = approvedReport($project);
    fromReport($report)->assertSessionHasNoErrors();

    $this->delete('/invoices/'.Invoice::query()->sole()->id)->assertSessionHasNoErrors();
    expect(Invoice::query()->count())->toBe(0)->and(InvoiceTime::query()->count())->toBe(0)
        ->and(NumberSequence::query()->where('document_type', 'invoice')->count())->toBe(0);
    $this->get('/service-reports')->assertInertia(fn (AssertableInertia $p) => $p->where('reports.0.invoice', null)->where('reports.0.may_invoice', true));

    fromReport($report)->assertSessionHasNoErrors();
    expect(issue(Invoice::query()->sole())->number)->toBe('INV-2026-0001');
});

it('drafts only from an approved, current report with amounts that the person may see, in the tenant', function () {
    Storage::fake('local');
    [$project, $consulting] = reportProject();
    $person = reportPerson($project, 'Junior Consultant', '80');
    $entry = reportBook($person, $consulting, '2026-10-05', 60);

    $this->actingAs($this->controller)->post('/service-reports', ['project_id' => $project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31', 'with_amounts' => true]);
    fromReport(ServiceReport::query()->sole())->assertSessionHasErrors('report_id');
    fromReport(approvedReport($project, false))->assertSessionHasErrors('report_id');
    $report = approvedReport($project);
    $this->actingAs(invUser('project_lead'))->post('/invoices/from-report', ['report_id' => $report->id])->assertForbidden();
    $own = url('/invoices/from-report');

    $other = Tenant::factory()->withDomain('other.test')->create();
    $foreign = app(TenantContext::class)->run($other, function (): User {
        app(TenantModules::class)->enable('invoices');
        app()->forgetScopedInstances();

        return invUser('controller');
    });
    app()->forgetScopedInstances();
    $this->actingAs($foreign)->withSession(['auth.password_confirmed_at' => time()])->post('http://other.test/invoices/from-report', ['report_id' => $report->id])->assertNotFound();
    app(TenantContext::class)->set($this->tenant);

    // On the own host, once the time of the approved report changed.
    app(Timesheets::class)->correct($this->controller, $entry, 90, 'later');
    $this->actingAs($this->controller)->post($own, ['report_id' => $report->id])->assertSessionHasErrors('report_id');
    expect(Invoice::query()->count())->toBe(0);
});

it('drafts an invoice from a service report through the API', function () {
    Storage::fake('local');
    [$project, $consulting] = reportProject();
    $person = reportPerson($project, 'Junior Consultant', '80');
    reportBook($person, $consulting, '2026-10-05', 90);
    $report = approvedReport($project);
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    app('auth')->forgetGuards();

    $secret = app(ApiTokens::class)->create($this->controller, 'w', ['invoices:write'], 30)['secret'];
    $this->withToken($secret)->postJson('/api/v1/invoices/from-report', ['report_id' => $report->id, 'group_by' => 'role'])->assertCreated()
        ->assertJsonPath('status', 'draft')->assertJsonPath('currency', 'EUR')->assertJsonPath('net_minor', 12000)->assertJsonPath('service_report_id', $report->id);
    $this->postJson('/api/v1/invoices/from-report', ['report_id' => $report->id])->assertUnprocessable();
});

/*
 * Review of S-0961: the issued invoice names the report, a cancellation frees
 * the version, drafts of outdated or superseded reports are not issued.
 */

/**
 * Time of October in a report, approved, with amounts.
 *
 * @return array{0: Project, 1: TimeEntry, 2: ServiceReport}
 */
function reportHour(int $minutes = 60): array
{
    [$project, $consulting] = reportProject();
    $person = reportPerson($project, 'Junior Consultant', '80');
    $entry = reportBook($person, $consulting, '2026-10-05', $minutes);

    return [$project, $entry, approvedReport($project)];
}

it('names the approved service report on the invoice, its cancellation, the PDF and the e-invoice', function () {
    Storage::fake('local');
    $this->company->update(['einvoice_format' => 'zugferd']);
    [, , $report] = reportHour();
    fromReport($report)->assertSessionHasNoErrors();
    $data = null;
    View::composer('invoices::invoice', function ($view) use (&$data): void {
        $data ??= $view->getData();
    });

    $invoice = issue(Invoice::query()->sole());
    $sealed = ['label' => 'SR-2026-0001', 'hash' => $report->content_hash];
    $xml = $invoice->content()['xml'];
    expect($invoice->content()['service_report'])->toEqual($sealed)
        ->and(app(EInvoice::class)->validate($xml))->toBe([])
        // BT-122, a supporting document.
        ->and($xml)->toContain('<ram:AdditionalReferencedDocument><ram:IssuerAssignedID>SR-2026-0001</ram:IssuerAssignedID><ram:TypeCode>916</ram:TypeCode></ram:AdditionalReferencedDocument>')
        ->and($data)->toBeArray()
        ->and(preg_replace('/\s+/', ' ', strip_tags(view('invoices::invoice', $data)->render())))->toContain('Based on service report SR-2026-0001');

    $cancellation = app(Invoices::class)->cancel($invoice, $this->controller);
    expect($cancellation->content()['service_report'])->toEqual($sealed)->and($cancellation->content()['xml'])->toContain('<ram:IssuerAssignedID>SR-2026-0001<');
});

it('names the project number on the invoice, its cancellation, the PDF and the e-invoice (BL-066)', function (string $format, string $expected) {
    Storage::fake('local');
    $this->company->update(['einvoice_format' => $format, 'leitweg_id' => '04011000-1234512345-06']);
    app(Companies::class)->update($this->company, ['company' => [], 'contacts' => [['last_name' => 'Amt', 'email' => 'rechnung@amt.test', 'invoice_recipient' => true]]], $this->controller);
    [$project, , $report] = reportHour();
    fromReport($report)->assertSessionHasNoErrors();
    $data = null;
    View::composer('invoices::invoice', function ($view) use (&$data): void {
        $data ??= $view->getData();
    });

    $invoice = issue(Invoice::query()->sole());
    $sealed = ['number' => $project->number, 'name' => $project->name];
    $xml = $invoice->content()['xml'];
    expect($invoice->content()['project'])->toEqual($sealed)
        // BT-11, the project reference.
        ->and(preg_replace('/>\s+</', '><', $xml))->toContain(str_replace(['{number}', '{name}'], [$project->number, $project->name], $expected));
    if ($format !== 'xrechnung_ubl') {
        expect(app(EInvoice::class)->validate($xml))->toBe([]);
    }
    $this->get("/invoices/{$invoice->id}/pdf")->assertOk();
    expect(docxText(app(InvoiceDoc::class)->render($invoice)))->toContain("Project: {$project->number} {$project->name}")
        ->and($data)->toBeArray()
        ->and(preg_replace('/\s+/', ' ', strip_tags(view('invoices::invoice', $data)->render())))->toContain("Project: {$project->number} {$project->name}");

    $cancellation = app(Invoices::class)->cancel($invoice, $this->controller);
    expect($cancellation->content()['project'])->toEqual($sealed)->and($cancellation->content()['xml'])->toContain($project->number);
})->with([
    'ZUGFeRD' => ['zugferd', '<ram:SpecifiedProcuringProject><ram:ID>{number}</ram:ID><ram:Name>{name}</ram:Name></ram:SpecifiedProcuringProject>'],
    'XRechnung UBL' => ['xrechnung_ubl', '<cac:ProjectReference><cbc:ID>{number}</cbc:ID></cac:ProjectReference>'],
]);

it('does not issue an invoice whose project was renamed after the preview (BL-066)', function () {
    Storage::fake('local');
    $this->company->update(['einvoice_format' => 'zugferd']);
    [$project, , $report] = reportHour();
    fromReport($report)->assertSessionHasNoErrors();
    $invoice = Invoice::query()->sole();
    $seen = app(Invoices::class)->preview($invoice)['seen'];
    $project->update(['name' => 'R&D <Phase 2> مشروع']);

    $this->actingAs($this->controller)->post("/invoices/{$invoice->id}/finalize", ['seen' => $seen])->assertSessionHasErrors('invoice');
    expect($invoice->refresh()->number)->toBeNull();
    $this->post("/invoices/{$invoice->id}/finalize", ['seen' => app(Invoices::class)->preview($invoice)['seen']])->assertSessionHasNoErrors();
    $content = $invoice->refresh()->content();
    expect($content['project']['name'])->toBe('R&D <Phase 2> مشروع')
        ->and(app(EInvoice::class)->validate($content['xml']))->toBe([])
        ->and($content['xml'])->toContain('<ram:Name>R&amp;D &lt;Phase 2&gt; مشروع</ram:Name>')
        ->and(docxText(app(InvoiceDoc::class)->render($invoice)))->toContain('R&D <Phase 2> مشروع');
});

/*
 * BL-067: designs of the invoice document. Only the look changes; the content
 * and its order are the same in every design.
 */

/** @return array{0: string, 1: array<string, mixed>} the rendered view and its data */
function designHtml(Invoice $invoice): array
{
    $data = null;
    View::composer('invoices::invoice', function ($view) use (&$data): void {
        $data ??= $view->getData();
    });
    app(InvoicePdf::class)->render($invoice);

    return [view('invoices::invoice', $data)->render(), $data];
}

it('issues in the classic design with the default color unless another is chosen (BL-067)', function () {
    $invoice = issue(draft([freeLine('1', '100')]));

    expect($invoice->content()['design'])->toEqual(['layout' => 'classic', 'accent' => '#0e285c']);
    [$html] = designHtml($invoice);
    expect($html)->toContain('design-classic')->not->toContain('<img');
});

it('seals the chosen design and the brand color with the invoice, so a later change leaves it as issued (BL-067)', function () {
    sellerData(['design' => 'business']);
    app(Brand::class)->save(['primary_color' => '#aa3300'], $this->controller);
    $invoice = issue(draft([freeLine('1', '100')]));
    sellerData(['design' => 'modern']);
    app(Brand::class)->save(['primary_color' => '#112233'], $this->controller);

    expect($invoice->refresh()->content()['design'])->toEqual(['layout' => 'business', 'accent' => '#aa3300']);
    [$html] = designHtml($invoice);
    expect($html)->toContain('design-business')->toContain('#aa3300')->not->toContain('#112233')
        // Text on the color is readable (white on a dark color).
        ->toContain('color: #ffffff');
});

it('prints every required item of the invoice in every design (BL-067)', function (?string $design) {
    Storage::fake('local');
    sellerData(['design' => $design]);
    [$project, , $report] = reportHour();
    fromReport($report)->assertSessionHasNoErrors();
    $invoice = issue(Invoice::query()->sole());
    $c = $invoice->content();
    [$html, $data] = designHtml($invoice);
    $text = preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(preg_replace('/<style>.*?<\/style>/s', '', $html))));
    $day = fn (string $date): string => $data['format']->day($date);

    foreach ([
        $c['number'], 'Invoice', 'Invoice date', $day($c['issue_date']), 'Service period', $day($c['service_from']).' - '.$day($c['service_to']), 'Customer number', $c['buyer']['number'], 'Please pay by '.$day($c['due_date']),
        $c['seller']['name'], $c['seller']['street'], 'Stuttgart', 'DE999999999', '99/999/99999', 'Test Bank', 'DE89 3704 0044 0532 0130 00', 'TESTDEXX', 'billing@example.test',
        $c['buyer']['name'], $c['buyer']['address']['line1'], "Project: {$project->number} {$project->name}", 'Based on service report SR-2026-0001',
        $c['lines'][0]['description'], 'Net total', 'Total',
    ] as $required) {
        expect($text)->toContain($required);
    }
    foreach ($c['notices'] as $notice) {
        expect($text)->toContain($notice);
    }
    expect(app(InvoicePdf::class)->render($invoice))->toStartWith('%PDF');
})->with(['classic' => [null], 'modern' => ['modern'], 'business' => ['business'], 'custom' => ['custom']]);

it('isolates numbers, codes, contacts and amounts in a right to left document, in every design (QA-37, QA-45)', function (?string $design) {
    sellerData(['design' => $design]);
    $html = function (string $locale): string {
        $data = null;
        View::composer('invoices::invoice', function ($view) use (&$data): void {
            $data ??= $view->getData();
        });
        app(InvoicePdf::class)->sample($locale);

        return view('invoices::invoice', $data)->render();
    };

    $rtl = $html('ar');
    foreach (['DE89 3704 0044 0532 0130 00', 'TESTDEXX', 'DE999999999', 'billing@example.test', 'K-00001'] as $value) {
        expect($rtl)->toContain("<bdi>{$value}</bdi>");
    }
    // Amounts, quantities and the seller name are isolated too.
    expect(substr_count($rtl, '<bdi>'))->toBeGreaterThanOrEqual(10)
        ->and($rtl)->toContain('<bdi>Synthetic Seller GmbH</bdi>')
        // Left to right documents stay as they were.
        ->and($html('en'))->not->toContain('<bdi>');
})->with(['classic' => [null], 'modern' => ['modern'], 'business' => ['business'], 'custom' => ['custom']]);

it('isolates numbers, codes and amounts in a right to left Word copy, and only there (QA-37, QA-45)', function () {
    $invoice = issue(draft([freeLine('1', '100')]));
    $bytes = (string) app(InvoiceDoc::class)->render($invoice);
    $ltr = docxPart($bytes, 'word/document.xml').docxPart($bytes, 'word/footer1.xml');
    // An invoice issued in a right to left language: the sealed content with locale ar, sealed again.
    $snapshot = json_encode([...$invoice->content(), 'locale' => 'ar'], JSON_THROW_ON_ERROR);
    DB::table('invoices')->where('id', $invoice->id)->update(['snapshot' => $snapshot, 'content_hash' => hash('sha256', $snapshot)]);
    $bytes = (string) app(InvoiceDoc::class)->render($invoice->refresh());
    $rtl = docxPart($bytes, 'word/document.xml').docxPart($bytes, 'word/footer1.xml');

    foreach (['DE89 3704 0044 0532 0130 00', 'TESTDEXX', 'DE999999999', 'billing@example.test', (string) $invoice->number] as $value) {
        expect($rtl)->toContain("\u{2068}{$value}\u{2069}")->and($ltr)->toContain($value);
    }
    expect($ltr)->not->toContain("\u{2068}");
});

it('puts the tenant logo on the invoice, embedded (BL-067, PRD-INV-18)', function () {
    Storage::fake('local');
    $logo = app(FileStore::class)->store(UploadedFile::fake()->image('logo.png', 120, 40), 'logos', $this->controller, 'logo');
    app(Brand::class)->save(['logo_file_id' => $logo->id], $this->controller);
    $invoice = issue(draft([freeLine('1', '100')]));
    [$html, $data] = designHtml($invoice);

    expect($data['logo'])->toStartWith('data:image/png;base64,')->and($html)->toContain('<img src="data:image/png;base64,')
        ->and(app(InvoicePdf::class)->render($invoice))->toContain('/Subtype /Image');
});

it('prints an invoice issued before the designs in the classic design (BL-067)', function () {
    $invoice = issue(draft([freeLine('1', '100')]));
    $content = $invoice->content();
    unset($content['design']);
    $snapshot = CanonicalJson::encode($content);
    Invoice::query()->whereKey($invoice->id)->toBase()->update(['snapshot' => $snapshot, 'content_hash' => hash('sha256', $snapshot)]);

    [$html] = designHtml($invoice->refresh());
    expect($html)->toContain('design-classic')->toContain('#0e285c');
});

/** The printed words of a document in its design, without markup. */
function designText(Invoice $invoice): string
{
    [$html] = designHtml($invoice);

    return (string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) preg_replace('/<style>.*?<\/style>/s', '', $html))));
}

it('prints credit notes, cancellations, take-backs, mixed rates and reverse charge completely in every design (BL-067, FIN-20, FIN-23)', function (?string $design) {
    sellerData(['design' => $design]);
    $invoice = issue(draft([freeLine('10', '100'), freeLine('1', '49.99', 'reduced')]));
    $text = designText($invoice);
    expect($text)->toContain('VAT 19 % on')->toContain('VAT 7 % on');

    $note = app(Invoices::class)->credit($invoice, [1 => 10000], 'Goodwill discount', $this->controller);
    $text = designText($note);
    expect($text)->toContain($note->number)->toContain($invoice->number)->toContain('Goodwill discount')
        ->not->toContain('Please pay by')->not->toContain('Due date')->not->toContain('Invoice details');
    if ($design === 'business') {
        expect($text)->toContain('Document details');
    }

    $takeBack = app(Invoices::class)->cancel($note, $this->controller, 'Credited by mistake');
    expect(designText($takeBack))->toContain($takeBack->number)->toContain($note->number)->toContain('Credited by mistake')->not->toContain('Please pay by');

    $cancellation = app(Invoices::class)->cancel($invoice, $this->controller, 'Wrong customer');
    expect(designText($cancellation))->toContain($cancellation->number)->toContain($invoice->number)->toContain('Cancelled total')->not->toContain('Please pay by')->not->toContain('Due date');

    $reverse = issue(draft([freeLine('1', '100')], invCompany('eu_business', 'AT', 'ATU12345678')));
    $text = designText($reverse);
    expect($text)->toContain('ATU12345678');
    foreach ($reverse->content()['notices'] as $notice) {
        expect($text)->toContain($notice);
    }
})->with(['classic' => [null], 'modern' => ['modern'], 'business' => ['business'], 'custom' => ['custom']]);

it('keeps the title and the total readable when the brand color is light (BL-067, FIN-19)', function () {
    sellerData(['design' => 'modern']);
    app(Brand::class)->save(['primary_color' => '#ffeb3b'], $this->controller);
    [$html] = designHtml(issue(draft([freeLine('1', '100')])));

    expect($html)->toContain('font-size: 16pt; color: #0e285c')->not->toContain('font-size: 16pt; color: #ffeb3b');
});

it('prints a document issued before the designs without the logo of today (BL-067, FIN-21)', function () {
    Storage::fake('local');
    $invoice = issue(draft([freeLine('1', '100')]));
    $content = $invoice->content();
    unset($content['design']);
    $snapshot = CanonicalJson::encode($content);
    Invoice::query()->whereKey($invoice->id)->toBase()->update(['snapshot' => $snapshot, 'content_hash' => hash('sha256', $snapshot)]);
    $logo = app(FileStore::class)->store(UploadedFile::fake()->image('logo.png', 120, 40), 'logos', $this->controller, 'logo');
    app(Brand::class)->save(['logo_file_id' => $logo->id], $this->controller);

    [$html] = designHtml($invoice->refresh());
    expect($html)->not->toContain('<img');
});

it('leaves out bank labels without a value (BL-067, FIN-24)', function (string $design) {
    sellerData(['design' => $design, 'bic' => null]);

    expect(designText(issue(draft([freeLine('1', '100')]))))->not->toContain('BIC:')->toContain('IBAN: DE89 3704 0044 0532 0130 00');
})->with(['modern', 'business']);

it('notices a change of the design between preview and issue (BL-067, FIN-25)', function () {
    $invoice = draft([freeLine('1', '100')]);
    $seen = app(Invoices::class)->preview($invoice)['seen'];
    sellerData(['design' => 'business']);

    expect(app(Invoices::class)->preview($invoice)['seen'])->not->toBe($seen);
});

/** @param  array<string, mixed>  $changes */
function resealed(Invoice $invoice, array $changes): Invoice
{
    $snapshot = CanonicalJson::encode([...$invoice->content(), ...$changes]);
    Invoice::query()->whereKey($invoice->id)->toBase()->update(['snapshot' => $snapshot, 'content_hash' => hash('sha256', $snapshot)]);

    return $invoice->refresh();
}

it('prints a changed sealed design as classic and never puts it into a path or the style (BL-067, QA-48)', function (mixed $design) {
    [$html] = designHtml(resealed(issue(draft([freeLine('1', '100')])), ['design' => $design]));

    expect($html)->toContain('design-classic')->toContain('#0e285c')->not->toContain('display:none')->not->toContain('#AA3300');
})->with([
    'a path' => [['layout' => '../invoice', 'accent' => '#0e285c']],
    'unknown' => [['layout' => 'fancy', 'accent' => '#0e285c']],
    'style injection' => [['layout' => 'classic', 'accent' => 'red; } body {display:none']],
    'upper case' => [['layout' => 'classic', 'accent' => '#AA3300']],
    'not a list' => ['modern'],
]);

it('prints a long second address line and a logo without its file in every design (BL-067, QA-46, QA-47)', function (?string $design) {
    Storage::fake('local');
    sellerData(['design' => $design]);
    $logo = app(FileStore::class)->store(UploadedFile::fake()->image('logo.png', 120, 40), 'logos', $this->controller, 'logo');
    app(Brand::class)->save(['logo_file_id' => $logo->id], $this->controller);
    Storage::disk($logo->disk)->delete($logo->storage_key);
    $invoice = issue(draft([freeLine('1', '100')]));
    $buyer = $invoice->content()['buyer'];
    $buyer['address']['line2'] = str_repeat('Hinterhaus', 20);
    $invoice = resealed($invoice, ['buyer' => $buyer]);

    [$html] = designHtml($invoice);
    expect($html)->toContain(str_repeat('Hinterhaus', 20))->not->toContain('<img')
        ->and(app(InvoicePdf::class)->render($invoice))->toStartWith('%PDF');
})->with(['classic' => [null], 'modern' => ['modern'], 'business' => ['business'], 'custom' => ['custom']]);

it('puts the gutter of the business columns at the end of the line, also from right to left (BL-067, QA-41)', function () {
    sellerData(['design' => 'business']);
    $invoice = issue(draft([freeLine('1', '100')]));
    expect(designHtml($invoice)[0])->toContain('padding-right: 3mm');

    Invoice::query()->whereKey($invoice->id)->toBase()->update(['locale' => 'ar']);
    [$html] = designHtml($invoice->refresh());
    expect($html)->toContain('padding-left: 3mm')->not->toContain('padding: 0 3mm 0 0')
        ->and(app(InvoicePdf::class)->render($invoice))->toStartWith('%PDF');
});

it('refuses a design that does not exist (BL-067)', function () {
    expect(fn () => sellerData(['design' => 'fancy']))->toThrow(ValidationException::class);
});

it('leaves the project out of an invoice without one (BL-066)', function () {
    Storage::fake('local');
    $this->company->update(['einvoice_format' => 'zugferd']);
    $today = now()->toDateString();
    $invoice = app(Invoices::class)->finalizeUnseen(app(Invoices::class)->draft($this->company->id, $today, $today, [['description' => 'Licence', 'quantity' => '1', 'unit' => 'flat', 'unit_price' => '100', 'rate_class' => 'standard']], $this->controller), $this->controller);

    expect($invoice->content())->not->toHaveKey('project')->and($invoice->content()['xml'])->not->toContain('ProcuringProject');
});

it('frees the report version when its invoice is cancelled, so it can be invoiced again', function () {
    Storage::fake('local');
    [, , $report] = reportHour();
    fromReport($report)->assertSessionHasNoErrors();
    $first = issue(Invoice::query()->sole());
    fromReport($report)->assertSessionHasErrors('report_id');

    app(Invoices::class)->cancel($first, $this->controller);
    fromReport($report)->assertSessionHasNoErrors();
    $again = Invoice::query()->where('kind', 'invoice')->where('status', 'draft')->sole();
    expect($again->service_report_id)->toBe($report->id)->and(Invoice::query()->where('service_report_id', $report->id)->count())->toBe(2);
    $this->get('/service-reports')->assertInertia(fn (AssertableInertia $p) => $p->where('reports.0.invoice', "/invoices/{$again->id}")->where('reports.0.may_invoice', false));
    expect(issue($again)->number)->toBe('INV-2026-0002');
});

it('does not issue a draft whose report is superseded or outdated and drafts only from the last version', function () {
    Storage::fake('local');
    [, $entry, $v1] = reportHour();
    fromReport($v1)->assertSessionHasNoErrors();
    $draft = Invoice::query()->sole();
    expect(app(Invoices::class)->preview($draft)['problems'])->toBe([]);

    // v2 supersedes v1, which is neither outdated nor changed.
    $this->post("/service-reports/{$v1->id}/versions")->assertSessionHasNoErrors();
    expect($v1->refresh()->outdated_at)->toBeNull()->and(app(Invoices::class)->preview($draft)['problems'])->toBe(['report_outdated'])
        ->and(fn () => issue($draft))->toThrow(ValidationException::class);
    $this->delete("/invoices/{$draft->id}")->assertSessionHasNoErrors();
    fromReport($v1)->assertSessionHasErrors('report_id');

    $v2 = ServiceReport::query()->where('version', 2)->sole();
    $this->post("/service-reports/{$v2->id}/approve")->assertSessionHasNoErrors();
    fromReport($v2)->assertSessionHasNoErrors();
    app(Timesheets::class)->correct($this->controller, $entry, 90, 'later');
    expect(app(Invoices::class)->preview(Invoice::query()->sole())['problems'])->toBe(['report_outdated']);
});

it('refuses a report whose billable entries are not those of its approval', function () {
    Storage::fake('local');
    [$project, $consulting] = reportProject();
    $person = reportPerson($project, 'Junior Consultant', '80');
    $kept = reportBook($person, $consulting, '2026-10-05', 60);
    reportBook($person, $consulting, '2026-10-06', 60);
    $report = approvedReport($project);
    DB::table('service_reports')->where('id', $report->id)->update(['entries' => json_encode([$kept->id])]);

    fromReport($report)->assertSessionHasErrors('report_id');
    expect(Invoice::query()->count())->toBe(0)->and(InvoiceTime::query()->count())->toBe(0);
});

it('shows a message, not an error page, when another draft takes the same time at the same moment', function () {
    Storage::fake('local');
    [, , $report] = reportHour();
    $other = draft([freeLine('1', '10')]);
    $taken = false;
    InvoiceTime::creating(function (InvoiceTime $time) use ($other, &$taken): void {
        if (! $taken) {
            $taken = true;
            InvoiceTime::query()->create(['invoice_id' => $other->id, 'time_entry_id' => $time->time_entry_id, 'active_key' => $time->active_key]);
        }
    });

    fromReport($report)->assertSessionHasErrors(['report_id' => __('invoices:errors.report_time_held')]);
    expect(Invoice::query()->count())->toBe(1);
});

it('refuses a report in another language than the client now gets documents in', function () {
    Storage::fake('local');
    [, , $report] = reportHour();
    $this->company->update(['document_locale' => 'de']);

    fromReport($report)->assertSessionHasErrors('report_id');
    expect(Invoice::query()->count())->toBe(0);
});

it('refuses a report whose lines are more than an invoice holds, never a server error (QA-07)', function (string $rate) {
    Storage::fake('local');
    [, , $report] = reportHour();
    // A sealed report as it could come from another source: one hour at the rate.
    $real = app(ApprovedReports::class);
    app()->instance(ApprovedReports::class, new class($real, $rate) implements ApprovedReports
    {
        public function __construct(private readonly ApprovedReports $real, private readonly string $rate) {}

        public function forInvoice(string $reportId, User $user): array
        {
            $source = $this->real->forInvoice($reportId, $user);
            $source['lines'] = [['package' => '1 Consulting', 'role' => 'Junior Consultant', 'rate' => $this->rate, 'currency' => 'EUR', 'minutes' => 60, 'surcharge' => null]];
            $source['amounts'] = ['EUR' => Amount::MAX_MINOR + 1];

            return $source;
        }

        public function isCurrent(string $reportId): bool
        {
            return $this->real->isCurrent($reportId);
        }

        public function reference(string $reportId): array
        {
            return $this->real->reference($reportId);
        }
    });

    fromReport($report)->assertSessionHasErrors(['report_id' => 'The amount is too large.']);
    expect(Invoice::query()->count())->toBe(0)->and(InvoiceTime::query()->count())->toBe(0);
})->with([
    'just above the bound' => ['10000000000.01'],
    'beyond any integer' => ['99999999999999999999'],
]);

it('changes no approved value and no sealed document when the project changes its currency (QA-07)', function () {
    [$project] = billedProject();
    $this->actingAs($this->controller)->post('/service-reports', ['project_id' => $project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31', 'with_amounts' => true])->assertSessionHasNoErrors();
    $this->post('/invoices/from-time', ['project_id' => $project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-06'])->assertSessionHasNoErrors();
    $invoice = issue(Invoice::query()->sole());
    $report = ServiceReport::query()->sole();
    $values = fn (): array => DB::table('time_entry_valuations')->orderBy('time_entry_id')->get(['currency', 'rate', 'amount_minor'])->map(fn (object $v): array => (array) $v)->all();
    $before = [$values(), $invoice->content_hash, $invoice->gross_minor, $report->content_hash];

    app(Projects::class)->update($project, ['currency' => 'USD'], $this->controller);

    $invoice->refresh();
    expect([$values(), $invoice->content_hash, $invoice->gross_minor, $report->refresh()->content_hash])->toBe($before)
        ->and([$invoice->currency, $invoice->content()['currency'], $report->content()['amounts']])->toBe(['EUR', 'EUR', ['EUR' => 10000]])
        ->and(array_unique(array_column($values(), 'currency')))->toBe(['EUR']);
    // Time valued in EUR is not billed as USD.
    $this->post('/invoices/from-time', ['project_id' => $project->id, 'period_from' => '2026-10-31', 'period_to' => '2026-10-31'])->assertSessionHasErrors('period_from');
    expect(Invoice::query()->count())->toBe(1);
});

it('bills quantities, prices and hours above 99999 exactly and refuses what no line can hold (QA-07)', function () {
    // 123456.5 x 54321.25 = 6706311400.625, billed as 6706311400.63.
    $invoice = issue(draft([freeLine('123456.5', '54321.25')]));
    // 19 percent of it is 127419916611.97, so 127419916612 minor units.
    expect([InvoiceLine::query()->sole()->net_minor, $invoice->net_minor, $invoice->tax_minor])->toBe([670631140063, 670631140063, 127419916612])
        ->and(Amount::decimal($invoice->gross_minor, 'EUR'))->toBe('7980510566.75');
    $this->actingAs($this->controller)->get("/invoices/{$invoice->id}/pdf")->assertOk();

    // The highest quantity and price the form takes: refused as too large, not a server error.
    $this->post('/invoices', ['company_id' => $this->company->id, 'service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [freeLine('9999999999.9999', '9999999999.9999')]])->assertSessionHasErrors('lines');
    $this->post('/invoices', ['company_id' => $this->company->id, 'service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [freeLine('99999999999', '1')]])->assertSessionHasErrors('lines.0.quantity');
    expect(Invoice::query()->count())->toBe(1);

    // A whole month of approved days at a rate of 123456.7891.
    [$project, $employee] = billedProject();
    app(Rates::class)->add('tenant', null, '123456.7891', 'EUR', '2026-09-01', $this->controller);
    $package = TimeEntry::query()->firstOrFail()->work_package_id;
    foreach (range(1, 30) as $day) {
        $date = sprintf('2026-09-%02d', $day);
        $entry = app(Timesheets::class)->book($employee, $package, $date, 1440, null);
        app(Timesheets::class)->submitWeek($employee, $date);
        app(Timesheets::class)->approve($this->controller, [(string) $entry?->id]);
    }
    $this->post('/invoices/from-time', ['project_id' => $project->id, 'period_from' => '2026-09-01', 'period_to' => '2026-09-30'])->assertSessionHasNoErrors();
    // 720 hours x 123456.7891 = 88888888.152, billed as 88888888.15.
    // The draft of the project; the free invoice above belongs to none.
    expect(Invoice::query()->where('project_id', $project->id)->sole()->lines()->sole()->only(['minutes', 'net_minor']))->toBe(['minutes' => 43200, 'net_minor' => 8888888815]);
});

/** Approve whole days of the first entry's person and package. */
function invDays(User $employee, string ...$dates): void
{
    $package = TimeEntry::query()->firstOrFail()->work_package_id;
    foreach ($dates as $date) {
        $entry = app(Timesheets::class)->book($employee, $package, $date, 1440, null);
        app(Timesheets::class)->submitWeek($employee, $date);
        app(Timesheets::class)->approve(test()->controller, [(string) $entry?->id]);
    }
}

it('refuses invoice amounts beyond what a line and a total hold, never a server error (QA-07)', function () {
    // Two lines that each fit, together more than an invoice holds.
    $big = freeLine('1', '9000000000');
    $this->actingAs($this->controller)->post('/invoices', ['company_id' => $this->company->id, 'service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [$big]])->assertSessionHasNoErrors();
    $this->post('/invoices', ['company_id' => $this->company->id, 'service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [$big, $big]])->assertSessionHasErrors(['lines' => 'The amount is too large.']);
    expect(Invoice::query()->count())->toBe(1)->and(Invoice::query()->sole()->net_minor)->toBe(Amount::MAX_MINOR - 100_000_000_000);

    // Two days of time that each fit, one line of both is too large.
    [$project, $employee] = billedProject();
    app(Rates::class)->add('tenant', null, '400000000', 'EUR', '2026-09-01', $this->controller);
    invDays($employee, '2026-09-01', '2026-09-02');
    $this->post('/invoices/from-time', ['project_id' => $project->id, 'period_from' => '2026-09-01', 'period_to' => '2026-09-02'])->assertSessionHasErrors(['period_from' => 'The amount is too large.']);
    $this->post('/invoices/from-time', ['project_id' => $project->id, 'period_from' => '2026-09-01', 'period_to' => '2026-09-01'])->assertSessionHasNoErrors();
    expect(Invoice::query()->count())->toBe(2)->and(InvoiceTime::query()->count())->toBe(1)
        ->and(Invoice::query()->where('project_id', $project->id)->sole()->net_minor)->toBe(960_000_000_000);
});

it('tells the biller that a value was too large rather than missing (QA-07)', function () {
    [$project, $employee] = billedProject();
    app(Rates::class)->add('tenant', null, '9999999999.9999', 'USD', '2026-09-01', $this->controller);
    $this->actingAs($this->controller)->post('/rates/exchange', ['from_currency' => 'USD', 'to_currency' => 'EUR', 'rate' => '1000000', 'rate_date' => '2026-08-31'])->assertSessionHasNoErrors();
    invDays($employee, '2026-09-01');

    $this->post('/invoices/from-time', ['project_id' => $project->id, 'period_from' => '2026-09-01', 'period_to' => '2026-09-30'])
        ->assertSessionHasErrors(['period_from' => "The value of the time of {$employee->name} on 2026-09-01 is too large to bill. Check the rate and the exchange rate."]);
    expect(Invoice::query()->count())->toBe(0);
});

it('writes numbers and dates of documents like the app does', function (string $value, string $locale, string $text) {
    expect(Pdf::decimal($value, 2, $locale))->toBe($text)->and(app(Pdf::class)->format('bs')->day('2026-12-08'))->toBe('08.12.2026');
})->with([['1234567.5000', 'bs-BA', '1.234.567,50'], ['-1234.5', 'de-DE', '-1.234,50'], ['1234.5', 'en-GB', '1,234.50'], ['999', 'bs-BA', '999,00'], ['0.125', 'de-DE', '0,125']]);

it('keeps the old and the new tax case in the audit (BL-035)', function () {
    $invoice = draft([freeLine('1', '100')]);
    $first = 'The customer confirmed the export of the service in writing.';
    app(Invoices::class)->override($invoice, TaxCase::DeReduced, $first, $this->controller);
    app(Invoices::class)->override($invoice, null, 'Back to the rules of the country pack again.', $this->controller);

    $context = AuditEntry::query()->where('action', 'invoices.tax_overridden')->orderByDesc('id')->firstOrFail()->contextData();
    expect($context['from'])->toBe(['case' => TaxCase::DeReduced->value, 'reason' => $first])
        ->and($context['to'])->toBe(['case' => null, 'reason' => null]);
});

it('writes a draft in the language the customer gets documents in at issue (BL-035)', function () {
    $invoice = draft([freeLine('1', '100')]);
    expect($invoice->locale)->toBe('en');
    $this->company->update(['document_locale' => 'de']);

    $issued = issue($invoice);
    expect([$issued->locale, $issued->content()['locale']])->toBe(['de', 'de']);
});

it('issues only what the person saw, not only the same total (BL-035)', function () {
    $invoice = draft([freeLine('1', '100')]);
    $seen = app(Invoices::class)->preview($invoice)['seen'];
    expect($seen)->toBeString()->toHaveLength(64);
    // Same total, other words: not what was looked at.
    app(Invoices::class)->change($invoice, '2026-10-01', '2026-10-31', [freeLine('1', '100', changes: ['description' => 'Other work'])], $this->controller);

    $this->actingAs($this->controller)->post("/invoices/{$invoice->id}/finalize", ['seen' => $seen])->assertSessionHasErrors('invoice');
    expect($invoice->refresh()->number)->toBeNull();
    $this->post("/invoices/{$invoice->id}/finalize", ['seen' => app(Invoices::class)->preview($invoice)['seen']])->assertSessionHasNoErrors();
    expect($invoice->refresh()->number)->toBe('INV-2026-0001');
});

it('warns when the tax country and the billing address differ (BL-031)', function () {
    // A PDF alone to a business in Germany has a warning of its own.
    $this->company->update(['einvoice_format' => 'zugferd']);
    $invoice = draft([freeLine('1', '100')]);
    expect(app(Invoices::class)->preview($invoice)['warnings'])->toBe([]);
    app(Companies::class)->update($this->company, ['company' => [], 'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null], 'address' => ['line1' => 'Weg 2', 'city' => 'Wien', 'postal_code' => '1010', 'country_code' => 'AT']], $this->controller);

    expect(app(Invoices::class)->preview($invoice)['warnings'])->toBe(['tax_country_differs'])
        ->and($this->actingAs($this->controller)->get("/invoices/{$invoice->id}")->inertiaProps('invoice.warnings'))->toBe([__('invoices:warning.tax_country_differs')]);
    // A warning, not a block.
    expect(issue($invoice)->number)->toBe('INV-2026-0001');
});

it('warns when time held by the draft was corrected after drafting (BL-031)', function () {
    // A PDF alone to a business in Germany has a warning of its own.
    $this->company->update(['einvoice_format' => 'zugferd']);
    [$project] = billedProject();
    $invoice = app(Invoices::class)->draftFromTime($project->id, '2026-10-01', '2026-10-31', $this->controller);
    expect(app(Invoices::class)->preview($invoice)['warnings'])->toBe([]);
    $held = TimeEntry::query()->whereKey(InvoiceTime::query()->where('invoice_id', $invoice->id)->value('time_entry_id'))->firstOrFail();
    app(Timesheets::class)->correct($this->controller, $held, 45, 'The person booked too little time.');

    expect(app(Invoices::class)->preview($invoice)['warnings'])->toBe(['time_corrected']);
});
it('issues only with the hash of what was seen, an internal caller without a preview says so by name (BL-035)', function () {
    $seen = new ReflectionParameter([Invoices::class, 'finalize'], 'seen');
    expect($seen->allowsNull())->toBeFalse()->and($seen->isOptional())->toBeFalse();

    $draft = draft([freeLine('1', '10')]);
    expect(fn () => app(Invoices::class)->finalize($draft, $this->controller, str_repeat('0', 64)))->toThrow(ValidationException::class)
        ->and($draft->refresh()->number)->toBeNull()
        ->and(app(Invoices::class)->finalizeUnseen($draft, $this->controller)->number)->not->toBeNull();
});

it('writes a credit note as e-invoice type 381 with positive amounts (BL-036)', function () {
    $this->company->update(['einvoice_format' => 'zugferd']);
    $invoice = issue(draft([freeLine('2', '100'), freeLine('1', '50')]));
    $note = app(Invoices::class)->credit($invoice, [1 => 5000], 'Discount agreed after the work.', $this->controller);
    $xml = $note->content()['xml'];
    $doc = new DOMDocument;
    $doc->loadXML($xml);
    $x = new DOMXPath($doc);
    $x->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');
    $x->registerNamespace('rsm', 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100');

    expect(app(EInvoice::class)->validate($xml))->toBe([])
        ->and($x->evaluate('string(//rsm:ExchangedDocument/ram:TypeCode)'))->toBe('381')
        ->and($x->evaluate('string(//ram:GrandTotalAmount)'))->toBe(Amount::decimal(-$note->gross_minor, 'EUR'))
        ->and($x->evaluate('string(//ram:BilledQuantity)'))->not->toStartWith('-')
        ->and($x->evaluate('string(//ram:InvoiceReferencedDocument/ram:IssuerAssignedID)'))->toBe($invoice->number);

    // Exact amounts of the credited line: positive, the sign is carried by the type code.
    $x->registerNamespace('qdt', 'urn:un:unece:uncefact:data:standard:QualifiedDataType:100');
    expect($x->evaluate('string(//ram:IncludedSupplyChainTradeLineItem/ram:SpecifiedLineTradeDelivery/ram:BilledQuantity)'))->toBe('1.0000')
        ->and($x->evaluate('string(//ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:LineTotalAmount)'))->toBe('50.00')
        ->and($x->evaluate('string(//ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:TaxBasisTotalAmount)'))->toBe('50.00')
        ->and($x->evaluate('string(//ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:TaxTotalAmount)'))->toBe('9.50')
        // BT-26, the issue date of the invoice the note refers to.
        ->and($x->evaluate('string(//ram:InvoiceReferencedDocument/ram:FormattedIssueDateTime/qdt:DateTimeString[@format="102"])'))->toBe($invoice->issue_date?->format('Ymd'));

    $back = app(Invoices::class)->cancel($note, $this->controller, 'The credit note named the wrong line.');
    $doc->loadXML($back->content()['xml']);
    $x = new DOMXPath($doc);
    $x->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');
    $x->registerNamespace('rsm', 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100');
    $x->registerNamespace('qdt', 'urn:un:unece:uncefact:data:standard:QualifiedDataType:100');
    // Taking the note back is a corrected invoice (384, ADR-0008 open question 2), positive, referring to the note and its date.
    expect(app(EInvoice::class)->validate($back->content()['xml']))->toBe([])
        ->and($x->evaluate('string(//rsm:ExchangedDocument/ram:TypeCode)'))->toBe('384')
        ->and($x->evaluate('string(//ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:GrandTotalAmount)'))->toBe('59.50')
        ->and($x->evaluate('string(//ram:InvoiceReferencedDocument/ram:IssuerAssignedID)'))->toBe($note->number)
        ->and($x->evaluate('string(//ram:InvoiceReferencedDocument/ram:FormattedIssueDateTime/qdt:DateTimeString)'))->toBe($note->issue_date?->format('Ymd'));
});

it('writes a partial credit note per tax rate with positive parts that add up (BL-036)', function (string $status, string $country, ?string $vatId, array $lines, array $credit, array $categories) {
    $company = invCompany($status, $country, $vatId);
    $company->update(['einvoice_format' => 'zugferd']);
    $invoice = issue(draft($lines, $company));
    $note = app(Invoices::class)->credit($invoice, $credit, 'Discount agreed after the work.', $this->controller);
    $xml = $note->content()['xml'];
    $doc = new DOMDocument;
    $doc->loadXML($xml);
    $x = new DOMXPath($doc);
    $x->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');
    $x->registerNamespace('rsm', 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100');
    $sum = fn (string $p): int => (int) array_sum(array_map(fn (DOMNode $n): int => (int) round(((float) $n->textContent) * 100), iterator_to_array($x->query($p))));
    $header = '//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax';

    expect(app(EInvoice::class)->validate($xml))->toBe([])
        ->and($x->evaluate('string(//rsm:ExchangedDocument/ram:TypeCode)'))->toBe('381')
        ->and(array_map(fn (DOMNode $n): string => $n->textContent, iterator_to_array($x->query("{$header}/ram:CategoryCode"))))->toBe($categories)
        // Every amount positive; the parts add up to the totals of the note.
        ->and($x->query('//*[contains(local-name(), "Amount") and starts-with(normalize-space(.), "-")]')->length)->toBe(0)
        ->and($x->query('//ram:BilledQuantity[starts-with(normalize-space(.), "-")]')->length)->toBe(0)
        ->and($sum('//ram:SpecifiedTradeSettlementLineMonetarySummation/ram:LineTotalAmount'))->toBe(-$note->net_minor)
        ->and($sum("{$header}/ram:BasisAmount"))->toBe(-$note->net_minor)
        ->and($sum("{$header}/ram:CalculatedAmount"))->toBe(-$note->tax_minor)
        ->and($sum('//ram:GrandTotalAmount'))->toBe(-$note->gross_minor);
})->with([
    'mixed 19 % and 7 %' => ['domestic', 'DE', null, [freeLine('2', '100'), freeLine('3', '40', 'reduced')], [1 => 5000, 2 => 4000], ['S', 'S']],
    'reverse charge' => ['eu_business', 'AT', 'ATU12345678', [freeLine('40', '100', changes: ['unit' => 'hour'])], [1 => 100000], ['AE']],
]);

it('takes a credit note back only with the right to cancel, a fresh password and in its own tenant (BL-036)', function () {
    $invoice = issue(draft([freeLine('2', '100')]));
    $note = app(Invoices::class)->credit($invoice, [1 => 5000], 'Discount agreed after the work.', $this->controller);
    $reason = ['reason' => 'The credit note named the wrong line.'];
    $taken = fn (): bool => Invoice::query()->where('cancels_id', $note->id)->exists();

    $other = Tenant::factory()->withDomain('other.test')->create();
    $foreign = app(TenantContext::class)->run($other, function (): User {
        app(TenantModules::class)->enable('invoices');
        app()->forgetScopedInstances();

        return invUser('controller');
    });
    app()->forgetScopedInstances();
    $this->actingAs($foreign)->withSession(['auth.password_confirmed_at' => time()])->post("http://other.test/invoices/{$note->id}/cancel", $reason)->assertNotFound();
    app(TenantContext::class)->set($this->tenant);
    app()->forgetScopedInstances();
    expect($taken())->toBeFalse();

    $this->actingAs($this->controller)->withSession(['auth.password_confirmed_at' => 0])->post("http://localhost/invoices/{$note->id}/cancel", $reason)->assertRedirect('/user/confirm-password');
    expect($taken())->toBeFalse();

    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['invoices.cancel']);
    $this->actingAs($this->controller)->withSession(['auth.password_confirmed_at' => time()])->post("http://localhost/invoices/{$note->id}/cancel", $reason)->assertForbidden();
    expect($taken())->toBeFalse();
});

it('names the project of a credit note in UBL as a document reference of type 50 (BL-066)', function () {
    Storage::fake('local');
    $this->company->update(['einvoice_format' => 'xrechnung_ubl', 'leitweg_id' => '04011000-1234512345-06']);
    app(Companies::class)->update($this->company, ['company' => [], 'contacts' => [['last_name' => 'Amt', 'email' => 'rechnung@amt.test', 'invoice_recipient' => true]]], $this->controller);
    [$project, , $report] = reportHour();
    fromReport($report)->assertSessionHasNoErrors();
    $invoice = issue(Invoice::query()->sole());
    $note = app(Invoices::class)->credit($invoice, [1 => 1000], 'Discount agreed after the work.', $this->controller);
    $doc = new DOMDocument;
    $doc->loadXML($note->content()['xml']);
    $x = new DOMXPath($doc);
    $x->registerNamespace('b', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
    $x->registerNamespace('a', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');

    expect($doc->documentElement->localName)->toBe('CreditNote')
        ->and($x->evaluate("string(/*/a:AdditionalDocumentReference[b:DocumentTypeCode='50']/b:ID)"))->toBe($project->number)
        // In the order of the schema: after the other references, before the parties.
        ->and($x->query("/*/a:AdditionalDocumentReference[b:DocumentTypeCode='50']/following-sibling::a:AccountingSupplierParty")->length)->toBe(1)
        ->and($x->query("/*/a:AdditionalDocumentReference[b:DocumentTypeCode='50']/preceding-sibling::a:AdditionalDocumentReference")->length)->toBe(1);
});

it('writes a credit note in UBL as a CreditNote document, not as an invoice (BL-036)', function () {
    $this->company->update(['einvoice_format' => 'xrechnung_ubl', 'leitweg_id' => '04011000-1234512345-06']);
    app(Companies::class)->update($this->company, ['company' => [], 'contacts' => [['last_name' => 'Amt', 'email' => 'rechnung@amt.test', 'invoice_recipient' => true]]], $this->controller);
    $invoice = issue(draft([freeLine('2', '100'), freeLine('1', '50')]));
    $note = app(Invoices::class)->credit($invoice, [1 => 5000], 'Discount agreed after the work.', $this->controller);
    $doc = new DOMDocument;
    $doc->loadXML($note->content()['xml']);
    $x = new DOMXPath($doc);
    $x->registerNamespace('b', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
    $x->registerNamespace('a', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');

    expect($doc->documentElement->localName)->toBe('CreditNote')
        ->and($doc->documentElement->namespaceURI)->toBe('urn:oasis:names:specification:ubl:schema:xsd:CreditNote-2')
        ->and($x->evaluate('string(/*/b:CreditNoteTypeCode)'))->toBe('381')
        ->and($x->query('/*/b:InvoiceTypeCode')->length)->toBe(0)
        ->and($x->query('/*/a:CreditNoteLine')->length)->toBe(1)
        ->and($x->evaluate('string(/*/a:LegalMonetaryTotal/b:PayableAmount)'))->toBe(Amount::decimal(-$note->gross_minor, 'EUR'));
    // The invoice itself stays an Invoice.
    $doc->loadXML($invoice->content()['xml']);
    expect($doc->documentElement->localName)->toBe('Invoice');
});

it('takes a wrong credit note back by a document of its own, never by deleting (BL-036)', function () {
    $invoice = issue(draft([freeLine('2', '100'), freeLine('1', '50')]));
    $note = app(Invoices::class)->credit($invoice, [1 => 20000], 'Wrong line chosen by mistake here.', $this->controller);
    expect($invoice->refresh()->credited_minor)->toBe(-23800);

    $this->actingAs($this->controller)->post("/invoices/{$note->id}/cancel", ['reason' => 'The credit note named the wrong line.'])->assertSessionHasNoErrors();
    $back = Invoice::query()->where('cancels_id', $note->id)->sole();
    expect([$back->kind, $back->status, $back->number, $back->gross_minor])->toBe(['cancellation', 'finalized', 'CN-2026-0002', 23800])
        ->and($back->content()['cancels'])->toBe($note->number)
        ->and($note->refresh()->status)->toBe('cancelled')
        ->and($invoice->refresh()->credited_minor)->toBe(0)
        ->and(Invoice::query()->count())->toBe(3)
        ->and(AuditEntry::query()->where('action', 'invoices.credit_note_cancelled')->sole()->contextData()['cancellation'])->toBe('CN-2026-0002');
    // The right line can now be credited in full; a note is taken back once.
    expect(app(Invoices::class)->credit($invoice, [2 => 5000], 'The right line this time, in full.', $this->controller)->gross_minor)->toBe(-5950);
    $this->post("/invoices/{$note->id}/cancel", ['reason' => 'The credit note named the wrong line.'])->assertSessionHasErrors('invoice');
});

/** One part of a Word file. */
it('keeps the company data in the page footer of the Word copy (S-1744)', function () {
    sellerData();
    $bytes = app(InvoiceDoc::class)->render(issue(draft([freeLine('1', '100')])));

    expect(docxPart($bytes, 'word/footer1.xml'))->toContain('Synthetic Seller GmbH')->toContain('99/999/99999')->toContain('DE89 3704 0044 0532 0130 00')->toContain('NUMPAGES')
        ->and(docxPart($bytes, 'word/document.xml'))->not->toContain('DE89 3704 0044 0532 0130 00');
});

function docxPart(string $bytes, string $part): string
{
    $file = (string) tempnam(sys_get_temp_dir(), 'docx');
    file_put_contents($file, $bytes);
    $zip = new ZipArchive;
    $zip->open($file);
    $xml = (string) $zip->getFromName($part);
    $zip->close();
    unlink($file);

    return $xml;
}

/** The words of a Word file, runs joined. */
function docxText(string $bytes): string
{
    return html_entity_decode(preg_replace('/\s+/', ' ', strip_tags(str_replace('</w:p>', "</w:p>\n", docxPart($bytes, 'word/document.xml').docxPart($bytes, 'word/footer1.xml')))) ?? '');
}

/** The words of the PDF template of an issued document, as the PDF gets them. */
function pdfText(Invoice $invoice): string
{
    $data = null;
    View::composer('invoices::invoice', function ($view) use (&$data): void {
        $data ??= $view->getData();
    });
    app(InvoicePdf::class)->render($invoice);

    return html_entity_decode(preg_replace('/\s+/', ' ', strip_tags(view('invoices::invoice', $data ?? [])->render())) ?? '');
}

it('takes a credit note back only with a reason of its own and names it as such on PDF and Word file (BL-036)', function () {
    $invoice = issue(draft([freeLine('2', '100'), freeLine('1', '50')]));
    $note = app(Invoices::class)->credit($invoice, [1 => 20000], 'Wrong line chosen by mistake here.', $this->controller);

    $this->actingAs($this->controller)->post("/invoices/{$note->id}/cancel")->assertSessionHasErrors('reason');
    expect(Invoice::query()->count())->toBe(2);
    $this->post("/invoices/{$note->id}/cancel", ['reason' => 'The credit note named the wrong line.'])->assertSessionHasNoErrors();
    $back = Invoice::query()->where('cancels_id', $note->id)->sole();
    expect($back->content())->toMatchArray(['reason' => 'The credit note named the wrong line.', 'cancels_kind' => 'credit_note', 'cancels' => 'CN-2026-0001', 'invoice' => 'INV-2026-0001']);

    foreach ([pdfText($back), docxText(app(InvoiceDoc::class)->render($back))] as $text) {
        expect($text)->toContain('Cancellation of credit note CN-2026-0002')
            ->toContain('Cancels credit note CN-2026-0001 to invoice INV-2026-0001')
            ->toContain('Total taken back')
            ->toContain('The credit note named the wrong line.')
            ->not->toContain('Cancels invoice')
            ->not->toContain('Wrong line chosen by mistake here.');
    }
});

it('opens an invoice again when the credit note that gave it back in full is taken back, also after a refund (BL-036)', function () {
    $invoice = issue(draft([freeLine('1', '100')]));
    $status = fn (): string => $this->actingAs($this->controller)->get("/invoices/{$invoice->id}")->inertiaProps('invoice.status');
    $note = app(Invoices::class)->credit($invoice, [1 => 10000], 'Everything given back to the customer.', $this->controller);
    expect($status())->toBe('credited');

    app(Invoices::class)->cancel($note, $this->controller, 'The work was done after all.');
    expect($status())->toBe('open')->and($invoice->refresh()->openMinor())->toBe(11900);

    // Paid, given back in full and refunded: taking the note back makes the money owed again, shown as open.
    $paid = issue(draft([freeLine('1', '100')]));
    app(Invoices::class)->pay($paid, '2026-11-05', 11900, null, $this->controller);
    $second = app(Invoices::class)->credit($paid->refresh(), [1 => 10000], 'Everything given back to the customer.', $this->controller);
    app(Invoices::class)->pay($paid->refresh(), '2026-11-05', -11900, 'Refund', $this->controller);
    app(Invoices::class)->cancel($second, $this->controller, 'The work was done after all.');
    expect($paid->refresh()->openMinor())->toBe(11900)
        ->and($this->get("/invoices/{$paid->id}")->inertiaProps('invoice.status'))->toBe('open');
});

it('does not show money owed back as credited: paid, then credited in full (BL-036)', function () {
    $invoice = issue(draft([freeLine('1', '100')]));
    app(Invoices::class)->pay($invoice, '2026-11-05', 11900, null, $this->controller);
    app(Invoices::class)->credit($invoice->refresh(), [1 => 10000], 'Everything given back to the customer.', $this->controller);

    $props = $this->actingAs($this->controller)->get("/invoices/{$invoice->id}")->inertiaProps('invoice');
    expect($props['open_minor'])->toBe(-11900)->and($props['status'])->not->toBe('credited');
});

it('shows an invoice that was credited in full with a status of its own (BL-036)', function () {
    $invoice = issue(draft([freeLine('1', '100')]));
    app(Invoices::class)->credit($invoice, [1 => 10000], 'Everything given back to the customer.', $this->controller);

    expect($this->actingAs($this->controller)->get("/invoices/{$invoice->id}")->inertiaProps('invoice.status'))->toBe('credited')
        ->and($invoice->refresh()->openMinor())->toBe(0);
});
it('numbers with the prefix and the first number the tenant chose, gapless per document type (BL-031)', function () {
    sellerData(['number_prefix' => 'RE', 'number_start' => 457, 'cancellation_prefix' => 'ST', 'cancellation_start' => 12]);
    $first = issue(draft([freeLine('1', '100')]));
    expect([$first->number, issue(draft([freeLine('1', '100')]))->number])->toBe(['RE-2026-0457', 'RE-2026-0458'])
        ->and(app(Invoices::class)->cancel($first, $this->controller)->number)->toBe('ST-2026-0012');
    // The first number counts only before the first document; after it, numbers go on without a gap
    // and a new first number without a year of its own is refused (S-1711).
    expect(fn () => sellerData(['number_prefix' => 'RE', 'number_start' => 900, 'cancellation_prefix' => 'ST']))->toThrow(ValidationException::class);
    expect(issue(draft([freeLine('1', '100')]))->number)->toBe('RE-2026-0459');
    $this->travelTo('2027-01-05 09:00:00');
    expect(app(Invoices::class)->finalizeUnseen(app(Invoices::class)->draft($this->company->id, '2026-12-01', '2026-12-31', [freeLine('1', '1')], $this->controller), $this->controller)->number)->toBe('RE-2027-0001');
});

it('refuses a prefix that two document types share or that breaks the number (BL-031)', function () {
    sellerData(['cancellation_prefix' => 'INV']);
    $invoice = draft([freeLine('1', '100')]);
    expect(app(Invoices::class)->preview($invoice)['problems'])->toContain('number_prefix')
        ->and(fn () => issue($invoice))->toThrow(ValidationException::class)
        ->and(fn () => sellerData(['number_prefix' => 'RE-X']))->toThrow(ValidationException::class);
    expect($invoice->refresh()->number)->toBeNull()->and(NumberSequence::query()->count())->toBe(0);
});
it('refuses a prefix the other series used this year, and a number that exists already (BL-031)', function () {
    sellerData(['cancellation_prefix' => 'ST']);
    $first = issue(draft([freeLine('1', '100')]));
    expect(app(Invoices::class)->cancel($first, $this->controller)->number)->toBe('ST-2026-0001');

    // Invoices with the prefix cancellations used this year would print ST-2026-0001 a second time.
    sellerData(['number_prefix' => 'ST', 'cancellation_prefix' => 'CN']);
    $invoice = draft([freeLine('1', '100')]);
    expect(app(Invoices::class)->preview($invoice)['problems'])->toContain('number_prefix')
        ->and(fn () => issue($invoice))->toThrow(ValidationException::class);

    // A number that exists already is never given again.
    sellerData(['number_prefix' => 'RE', 'cancellation_prefix' => 'CN']);
    DB::table('invoices')->where('id', $first->id)->update(['number' => 'RE-2026-0002']);
    expect(fn () => issue($invoice))->toThrow(ValidationException::class)
        ->and($invoice->refresh()->number)->toBeNull()
        ->and(NumberSequence::query()->where('document_type', 'invoice')->sole()->next_value)->toBe(2);
});

/** Runs the nightly check and gives its lines. */
function numberCheck(bool $ok): string
{
    $out = new BufferedOutput;
    expect(Artisan::call('projektrack:invoices:check', [], $out))->toBe($ok ? 0 : 1);

    return $out->fetch();
}

it('finds a missing first number of the first year (BL-031)', function () {
    foreach (range(1, 3) as $i) {
        issue(draft([freeLine('1', '100')]));
    }
    expect(NumberSequence::query()->where('document_type', 'invoice')->sole()->first_value)->toBe(1);
    numberCheck(true);

    $first = Invoice::query()->where('number', 'INV-2026-0001')->sole();
    DB::table('invoice_lines')->where('invoice_id', $first->id)->delete();
    DB::table('invoice_originals')->where('invoice_id', $first->id)->delete();
    DB::table('invoices')->where('id', $first->id)->delete();
    expect(numberCheck(false))->toContain(__('invoices:number_check.gap', ['tenant' => $this->tenant->slug, 'number' => 'invoice 2026 1']));
});

it('fills the first number of series from before it was kept with their lowest issued number (BL-031)', function () {
    sellerData(['number_prefix' => 'RE', 'number_start' => 900]);
    $first = issue(draft([freeLine('1', '100')]));
    issue(draft([freeLine('1', '100')]));
    app(Invoices::class)->cancel($first, $this->controller);
    DB::table('number_sequences')->update(['first_value' => null]);

    (require base_path('modules/Invoices/Database/Migrations/2026_12_08_140100_fill_first_value_of_invoice_numbers.php'))->up();
    expect(NumberSequence::query()->orderBy('document_type')->pluck('first_value', 'document_type')->all())->toBe(['cancellation' => 1, 'invoice' => 900]);
    numberCheck(true);
});

it('finds a document the audit names but that is gone or was sealed anew, a row that differs from its seal, and numbers beyond the series (BL-031)', function () {
    $one = issue(draft([freeLine('1', '100')]));
    $two = issue(draft([freeLine('1', '200')]));
    numberCheck(true);

    // Sealed anew with another total and a hash that fits: only the audit still knows the issued hash.
    $content = [...$two->content(), 'gross_minor' => 1];
    $snapshot = json_encode($content, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    DB::table('invoices')->where('id', $two->id)->update(['snapshot' => $snapshot, 'content_hash' => hash('sha256', $snapshot), 'gross_minor' => 1]);
    $out = numberCheck(false);
    expect($out)->toContain(__('invoices:number_check.audit', ['tenant' => $this->tenant->slug, 'number' => 'INV-2026-0002']))
        ->not->toContain(__('invoices:number_check.hash', ['tenant' => $this->tenant->slug, 'number' => 'INV-2026-0002']));

    // A column changed without the seal.
    DB::table('invoices')->where('id', $one->id)->update(['net_minor' => 1]);
    expect(numberCheck(false))->toContain(__('invoices:number_check.columns', ['tenant' => $this->tenant->slug, 'number' => 'INV-2026-0001']));

    // A number the series never gave, and the same number under another prefix.
    $three = issue(draft([freeLine('1', '300')]));
    DB::table('invoices')->where('id', $three->id)->update(['number' => 'RE-2026-0002']);
    $four = issue(draft([freeLine('1', '400')]));
    DB::table('invoices')->where('id', $four->id)->update(['number' => 'INV-2026-0009']);
    expect(numberCheck(false))->toContain(__('invoices:number_check.double', ['tenant' => $this->tenant->slug, 'number' => 'RE-2026-0002']))
        ->toContain(__('invoices:number_check.beyond', ['tenant' => $this->tenant->slug, 'number' => 'INV-2026-0009']));
});

it('checks every tenant on its own (BL-031)', function () {
    issue(draft([freeLine('1', '100')]));
    $other = Tenant::factory()->create();
    app(TenantContext::class)->run($other, fn () => NumberSequence::query()->create(['document_type' => 'invoice', 'period_key' => '2026', 'next_value' => 2, 'first_value' => 1]));

    $out = numberCheck(false);
    expect($out)->toContain(__('invoices:number_check.gap', ['tenant' => $other->slug, 'number' => 'invoice 2026 1']))
        ->toContain(__('invoices:number_check.done', ['tenant' => $this->tenant->slug, 'failed' => 0]))
        ->toContain(__('invoices:number_check.done', ['tenant' => $other->slug, 'failed' => 1]));
});

it('keeps the result of the nightly check beyond the cache and calls it stale after a day (BL-031)', function () {
    issue(draft([freeLine('1', '100')]));
    DB::table('number_sequences')->where('document_type', 'invoice')->update(['next_value' => 3]);
    numberCheck(false);
    Cache::flush();
    expect(app(NumberFindings::class)->findings()[0])->toMatchArray(['check' => 'invoice_numbers', 'ok' => false]);

    DB::table('number_sequences')->where('document_type', 'invoice')->update(['next_value' => 2]);
    numberCheck(true);
    $this->travel(27)->hours();
    $stale = collect(app(NumberFindings::class)->findings())->firstWhere('check', 'invoice_numbers_stale');
    expect($stale?->severity)->toBe('critical')->and($stale?->ok)->toBeFalse();
});

it('finds a gap and changed content of issued documents at night and tells the doctor (BL-031)', function () {
    $sources = iterator_to_array(app()->tagged(FindingSource::TAG));
    expect(array_map(fn (object $s): string => $s::class, $sources))->toContain(NumberFindings::class)
        ->and(app(NumberFindings::class)->findings())->toBe([]);
    $first = issue(draft([freeLine('1', '100')]));
    issue(draft([freeLine('1', '200')]));
    app(Invoices::class)->credit($first->refresh(), [1 => 1000], 'Discount agreed after the work.', $this->controller);

    $this->artisan('projektrack:invoices:check')->assertSuccessful();
    expect(app(NumberFindings::class)->findings()[0])->toMatchArray(['check' => 'invoice_numbers', 'ok' => true]);

    DB::table('invoices')->where('number', 'INV-2026-0002')->update(['number' => 'INV-2026-0003']);
    DB::table('invoices')->where('number', 'CN-2026-0001')->update(['snapshot' => '{}']);
    $this->artisan('projektrack:invoices:check')->assertFailed();
    $finding = app(NumberFindings::class)->findings()[0];
    // INV-2026-0002 renamed: gap, number beyond the series, row against seal, audit; CN-2026-0001 changed: hash, audit.
    expect([$finding->ok, $finding->severity, $finding->detail])->toBe([false, 'critical', '6']);
});
it('marks the Word file as a copy that names the document of record and its hash (BL-031)', function () {
    $invoice = issue(draft([freeLine('1', '100')]));
    $bytes = (string) $this->actingAs($this->controller)->get("/invoices/{$invoice->id}/docx")->assertOk()->getContent();

    expect(docxText($bytes))->toContain("Copy. Not an original invoice. The document of record is the issued PDF/e-invoice INV-2026-0001, SHA-256 {$invoice->content_hash}.")
        ->and(docxPart($bytes, 'docProps/core.xml'))->toContain('<dc:title>INV-2026-0001 (copy)</dc:title>');
});

it('writes the Word file only from the sealed content, refuses a changed one cleanly and keeps control characters out (BL-031)', function () {
    $invoice = issue(draft([freeLine('1', '100', changes: ['description' => "Line\x0Bwith a tab stop"])]));
    $bytes = (string) $this->actingAs($this->controller)->get("/invoices/{$invoice->id}/docx")->assertOk()->getContent();
    $document = new DOMDocument;
    expect($document->loadXML(docxPart($bytes, 'word/document.xml')))->toBeTrue()
        ->and(docxText($bytes))->toContain('Linewith a tab stop');

    // Changes to the rows after issue do not show: the sealed number, words and lines are written.
    DB::table('invoices')->where('id', $invoice->id)->update(['number' => 'INV-2026-9999', 'locale' => 'de', 'currency' => 'USD']);
    DB::table('invoice_lines')->where('invoice_id', $invoice->id)->update(['description' => 'Changed afterwards']);
    $text = docxText((string) $this->get("/invoices/{$invoice->id}/docx")->assertOk()->getContent());
    expect($text)->toContain('Invoice INV-2026-0001')->toContain('EUR')->not->toContain('INV-2026-9999')->not->toContain('Changed afterwards')->not->toContain('Rechnung');

    // A changed snapshot is refused as a conflict, not as a server error.
    DB::table('invoices')->where('id', $invoice->id)->update(['snapshot' => '{}']);
    $this->get("/invoices/{$invoice->id}/docx")->assertStatus(409);
});

it('writes a Word file in a right-to-left language from right to left (BL-031)', function () {
    $invoice = issue(draft([freeLine('1', '100')]));
    // The document language as sealed decides; the hash is sealed again to match.
    $content = [...$invoice->content(), 'locale' => 'ar'];
    $snapshot = json_encode($content, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    DB::table('invoices')->where('id', $invoice->id)->update(['snapshot' => $snapshot, 'content_hash' => hash('sha256', $snapshot)]);

    expect(docxPart((string) $this->actingAs($this->controller)->get("/invoices/{$invoice->id}/docx")->assertOk()->getContent(), 'word/document.xml'))->toContain('<w:bidi/>');
});

it('gives the Word file only with the right to see invoices, and drafts and other tenants not at all (BL-031)', function () {
    $draft = draft([freeLine('1', '100')]);
    $invoice = issue(draft([freeLine('1', '100')]));
    $this->actingAs(invUser('employee'))->get("/invoices/{$invoice->id}/docx")->assertForbidden();

    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    app('auth')->forgetGuards();
    $read = app(ApiTokens::class)->create($this->controller, 'r', ['invoices:read'], 30)['secret'];
    $this->withToken($read)->getJson("/api/v1/invoices/{$draft->id}/docx")->assertNotFound();
    app('auth')->forgetGuards();
    $this->withToken($read)->getJson('/api/v1/invoices/01JZZZZZZZZZZZZZZZZZZZZZZZ/docx')->assertNotFound();
});

it('gives an issued invoice as a Word file from its sealed content, in the web and the API (BL-031)', function () {
    $draft = draft([freeLine('2', '100', changes: ['description' => 'Consulting & <review>'])]);
    $this->actingAs($this->controller)->get("/invoices/{$draft->id}/docx")->assertNotFound();
    $invoice = issue($draft);

    $response = $this->get("/invoices/{$invoice->id}/docx")->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    $file = tempnam(sys_get_temp_dir(), 'docx');
    file_put_contents($file, (string) $response->getContent());
    $zip = new ZipArchive;
    $zip->open($file);
    $xml = (string) $zip->getFromName('word/document.xml');
    $zip->close();
    unlink($file);
    expect($xml)->toContain('INV-2026-0001')->toContain('Consulting &amp; &lt;review&gt;')->toContain(e(app(Pdf::class)->format('en')->money(23800, 'EUR')))
        ->and(AuditEntry::query()->where('action', 'invoices.downloaded')->sole()->contextData())->toMatchArray(['number' => 'INV-2026-0001', 'as' => 'docx']);

    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    app('auth')->forgetGuards();
    $read = app(ApiTokens::class)->create($this->controller, 'r', ['invoices:read'], 30)['secret'];
    $write = app(ApiTokens::class)->create($this->controller, 'w', ['invoices:write'], 30)['secret'];
    $this->withToken($read)->get("/api/v1/invoices/{$invoice->id}/docx")->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    app('auth')->forgetGuards();
    $this->withToken($write)->getJson("/api/v1/invoices/{$invoice->id}/docx")->assertForbidden();
});

// BL-071: the chosen design with the own seller data, before the first invoice is issued.
it('shows a sample of the chosen design with the seller data, without a number and without a document (BL-071)', function (?string $design) {
    sellerData(['design' => $design]);
    $data = null;
    View::composer('invoices::invoice', function ($view) use (&$data): void {
        $data ??= $view->getData();
    });

    $this->actingAs(invUser('admin'))->get('/invoices/design-sample')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $html = view('invoices::invoice', $data)->render();
    expect($data['layout'])->toBe($design ?? 'classic')
        ->and($html)->toContain('Synthetic Seller GmbH')->toContain('DE999999999')->toContain('SAMPLE')
        ->and(Invoice::query()->count())->toBe(0)
        ->and(AuditEntry::query()->where('action', 'like', 'invoices.%')->count())->toBe(0);
})->with([null, 'modern', 'business']);

it('shows the design sample only to who may see invoices (BL-071)', function () {
    $this->actingAs(invUser('employee'))->get('/invoices/design-sample')->assertForbidden();
});

it('charts the net invoiced per month of the last 12 months, without cancelled invoices (dashboard)', function () {
    $this->travelTo('2026-11-02 09:00:00');
    issue(draft([freeLine('1', '100.00')]));
    $this->travelTo('2026-12-03 09:00:00');
    issue(draft([freeLine('1', '50.00')]));
    app(Invoices::class)->cancel(issue(draft([freeLine('1', '30.00')])), $this->controller);

    $charts = fn (User $u) => collect($this->actingAs($u)->get('/dashboard')->assertOk()->inertiaProps('charts'));
    $chart = $charts($this->controller)->firstWhere('key', 'invoices.months');
    expect($chart['unit'])->toBe('money')
        ->and($chart['currency'])->toBe('EUR')
        ->and($chart['labels'])->toHaveCount(12)
        ->and($chart['labels'][0])->toBe('2026-01')
        ->and($chart['labels'][11])->toBe('2026-12')
        ->and($chart['series'][0]['values'][10])->toBe(10000)
        ->and($chart['series'][0]['values'][11])->toBe(5000)
        ->and(array_sum($chart['series'][0]['values']))->toBe(15000)
        ->and($charts(invUser('employee'))->firstWhere('key', 'invoices.months'))->toBeNull();
});

/*
 * BL-067, BL-068: the look of the document and the own fields are chosen by the
 * company; the required content stays, and an issued invoice never changes.
 */

/** @param array<string, mixed> $changes */
function designInput(array $changes = []): array
{
    return array_replace([
        'layout' => 'custom', 'color' => '#AA3300', 'font' => 'serif', 'size' => 'large', 'logo_position' => 'end', 'logo_size' => null, 'address_position' => 'end',
        'columns' => ['description', 'net', 'quantity', 'unit_price', 'tax_rate'], 'intro' => 'Thank you for the order.', 'outro' => "Kind regards\n<b>Test</b>",
        'fields' => [
            ['label' => 'Contract', 'type' => 'text', 'print' => true],
            ['label' => 'Signed', 'type' => 'date', 'print' => true],
            ['label' => 'Region', 'type' => 'select', 'options' => ['North', 'South'], 'print' => true],
            ['label' => 'Internal', 'type' => 'number', 'print' => false],
        ],
    ], $changes);
}

/** Saves the design as an administrator with a fresh password. */
function saveDesign(array $changes = []): void
{
    test()->actingAs(invUser('admin'))->withSession(['auth.password_confirmed_at' => time()])
        ->put('/invoices/design', designInput($changes))->assertSessionHasNoErrors()->assertRedirect('/invoices/design');
    app()->forgetScopedInstances();
}

/** @return array<string, string> label => field key */
function fieldKeys(): array
{
    return array_column(InvoiceDesign::current()->fieldList(), 'key', 'label');
}

it('prints the chosen color, columns, texts and own fields, and seals them (BL-067, BL-068)', function () {
    saveDesign();
    $keys = fieldKeys();
    $draft = draft([freeLine('1', '100')]);
    $seen = app(Invoices::class)->preview($draft)['seen'];
    app(Invoices::class)->setCustomValues($draft, [$keys['Contract'] => 'C-77', $keys['Signed'] => '2026-09-01', $keys['Region'] => 'South', $keys['Internal'] => '5'], $this->controller);
    // What was seen before the values were entered is not what gets issued.
    expect(app(Invoices::class)->preview($draft->refresh())['seen'])->not->toBe($seen);
    $invoice = issue($draft);

    expect($invoice->content()['design'])->toMatchArray(['layout' => 'custom', 'accent' => '#aa3300', 'font' => 'serif', 'size' => 'large', 'columns' => ['description', 'net', 'quantity', 'unit_price', 'tax_rate']]);
    [$html] = designHtml($invoice);
    $text = preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(preg_replace('/<style>.*?<\/style>/s', '', $html))));
    expect($html)->toContain('design-custom')->toContain('#aa3300')->toContain('font-size: 10pt')->toContain('&lt;b&gt;Test&lt;/b&gt;')
        ->and($text)->toContain('Thank you for the order.')->toContain('Contract: C-77')->toContain('Region: South')->not->toContain('Internal')
        // The columns in the chosen order, without the position number.
        ->toMatch('/Description\s*Net\s*Quantity/')->not->toMatch('/No\.\s*Description/')
        ->and(app(InvoicePdf::class)->render($invoice))->toStartWith('%PDF');
    $word = docxText(app(InvoiceDoc::class)->render($invoice));
    expect($word)->toContain('Contract: C-77')->toContain('Thank you for the order.')->not->toContain('Internal');

    // A later change of the design or the fields leaves the issued invoice as it was.
    saveDesign(['color' => '#112233', 'intro' => 'New words', 'fields' => []]);
    [$html] = designHtml($invoice->refresh());
    expect($html)->toContain('#aa3300')->toContain('C-77')->not->toContain('New words');
    expect(fn () => app(Invoices::class)->setCustomValues($invoice, [], $this->controller))->toThrow(ValidationException::class);
});

it('prints a header text at the top and a footer text in the foot of every page, sealed and escaped (S-1704)', function () {
    saveDesign(['header_line' => "  Family firm <b>since</b>\n1998 ", 'footer_line' => 'Member of the {DATE Y} chamber']);
    $this->company->update(['einvoice_format' => 'zugferd']);
    $invoice = issue(draft([freeLine('1', '100')]));

    // Lines stay lines, and no braces: the PDF library reads them as commands in a page footer.
    expect($invoice->content()['design'])->toMatchArray(['header_line' => "Family firm <b>since</b>\n1998", 'footer_line' => 'Member of the DATE Y chamber'])
        // The look only: the e-invoice says nothing of it.
        ->and($invoice->content()['xml'])->not->toContain('Family firm')->not->toContain('chamber');

    // A later change of the design leaves the issued invoice as it was.
    saveDesign(['header_line' => 'New header', 'footer_line' => 'New footer']);
    [$html] = designHtml($invoice->refresh());
    preg_match('/<htmlpagefooter name="company">(.*?)<\/htmlpagefooter>/s', $html, $footer);

    expect($html)->toContain('Family firm &lt;b&gt;since&lt;/b&gt;<br>1998')->not->toContain('<b>since')->not->toContain('New header')->not->toContain('New footer')
        ->and($footer[1])->toContain('Member of the DATE Y chamber')->not->toContain('Family firm')
        ->and(strpos($html, 'Family firm'))->toBeLessThan(strpos($html, '<h1'))
        ->and(app(InvoicePdf::class)->render($invoice))->toStartWith('%PDF')
        ->and(docxText(app(InvoiceDoc::class)->render($invoice)))->toContain('Family firm <b>since</b> 1998 ')->toContain('Member of the DATE Y chamber');

    // Part of the letterhead, unlike the texts of one invoice: the cancellation keeps both.
    expect(app(Invoices::class)->cancel($invoice, $this->controller)->content()['design'])->toHaveKeys(['header_line', 'footer_line']);

    // Kept in the history and restored like the other choices.
    $version = designVersions()[0];
    expect($version['options'])->toMatchArray(['header_line' => "Family firm <b>since</b>\n1998"]);
    $this->post("/invoices/design/versions/{$version['id']}/restore")->assertRedirect('/invoices/design');
    app()->forgetScopedInstances();
    expect(InvoiceDesign::current()->options)->toMatchArray(['header_line' => "Family firm <b>since</b>\n1998", 'footer_line' => 'Member of the DATE Y chamber']);

    $this->put('/invoices/design', designInput(['header_line' => str_repeat('a', 201), 'footer_line' => str_repeat('a', 201)]))
        ->assertSessionHasErrors(['header_line', 'footer_line']);
});

it('keeps the required columns and ignores unknown choices', function () {
    expect(InvoiceDesign::clean(['columns' => ['position', 'bogus'], 'font' => 'comic', 'color' => 'red', 'intro' => '   ']))->toBe([])
        ->and(InvoiceDesign::columns(['net']))->toBe(['net', 'description', 'quantity', 'unit_price', 'tax_rate']);
});

it('carries the own fields to a copy and into the e-invoice (BL-068)', function () {
    saveDesign();
    $keys = fieldKeys();
    $this->company->update(['einvoice_format' => 'zugferd']);
    $draft = draft([freeLine('1', '100')]);
    app(Invoices::class)->setCustomValues($draft, [$keys['Contract'] => 'C-77', $keys['Internal'] => '5'], $this->controller);
    $invoice = issue($draft);

    expect($invoice->content()['xml'])->toContain('Contract: C-77')->not->toContain('Internal')
        ->and(app(Invoices::class)->copy($invoice, $this->controller)->custom_values)->toBe([$keys['Contract'] => 'C-77', $keys['Internal'] => '5']);
});

it('puts every note of an XRechnung in UBL into one note (BL-068, PEPPOL-EN16931-R002)', function () {
    Storage::fake('local');
    saveDesign();
    $keys = fieldKeys();
    $this->company->update(['einvoice_format' => 'xrechnung_ubl', 'leitweg_id' => '04011000-1234512345-06']);
    app(Companies::class)->update($this->company, ['company' => [], 'contacts' => [['last_name' => 'Amt', 'email' => 'rechnung@amt.test', 'invoice_recipient' => true]]], $this->controller);
    $draft = draft([freeLine('1', '100')]);
    app(Invoices::class)->setCustomValues($draft, [$keys['Contract'] => 'C-77'], $this->controller);
    $doc = new DOMDocument;
    $doc->loadXML(issue($draft)->content()['xml']);
    $x = new DOMXPath($doc);
    $x->registerNamespace('b', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');

    expect($x->query('/*/b:Note')->length)->toBe(1)
        ->and($x->evaluate('string(/*/b:Note)'))->toContain('Contract: C-77')->toContain('Thank you for the order.')->toContain('Kind regards');
});

it('lets only an administrator with a fresh password change the design, and checks field values', function () {
    $this->actingAs($this->controller)->withSession(['auth.password_confirmed_at' => time()])->put('/invoices/design', designInput())->assertForbidden();
    $this->actingAs(invUser('admin'))->withSession(['auth.password_confirmed_at' => 0])->put('/invoices/design', designInput())->assertRedirect(route('password.confirm'));
    $this->withSession(['auth.password_confirmed_at' => time()])->put('/invoices/design', designInput(['color' => 'red', 'layout' => 'x', 'fields' => [['label' => 'A', 'type' => 'select', 'print' => true]]]))
        ->assertSessionHasErrors(['color', 'layout', 'fields.0.options']);
    expect(InvoiceDesign::query()->count())->toBe(0);

    saveDesign();
    $keys = fieldKeys();
    $draft = draft([freeLine('1', '100')]);
    $this->actingAs($this->controller)->put("/invoices/{$draft->id}/fields", ['values' => [$keys['Signed'] => 'soon', $keys['Region'] => 'West', $keys['Internal'] => 'x']])
        ->assertSessionHasErrors(["values.{$keys['Signed']}", "values.{$keys['Region']}", "values.{$keys['Internal']}"]);
    $this->put("/invoices/{$draft->id}/fields", ['values' => ['unknown' => 'x']])->assertSessionHasErrors('values');
    $this->put("/invoices/{$draft->id}/fields", ['values' => [$keys['Internal'] => '2,5', $keys['Contract'] => '']])->assertSessionHasNoErrors();
    expect($draft->refresh()->custom_values)->toBe([$keys['Internal'] => '2.5']);
});

it('serves the design and the field values over the API', function () {
    $admin = invUser('admin');
    app(RoleManager::class)->grant(Role::query()->where('key', 'admin')->firstOrFail(), ['core.api_tokens.manage']);
    $token = app(ApiTokens::class)->create($admin, 't', ['invoices:read', 'invoices:write', 'core:admin'], 30)['secret'];
    // Writing invoices alone does not change what every future invoice says.
    $writer = app(ApiTokens::class)->create($admin, 't', ['invoices:read', 'invoices:write'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($writer)->putJson('/api/v1/invoices/design', designInput())->assertForbidden();
    app('auth')->forgetGuards();

    $saved = $this->withToken($token)->putJson('/api/v1/invoices/design', designInput())->assertOk()->assertJsonPath('layout', 'custom')->assertJsonPath('color', '#aa3300')->json();
    $this->getJson('/api/v1/invoices/design')->assertOk()->assertJsonPath('fields.0.label', 'Contract');
    $draft = draft([freeLine('1', '100')]);
    $this->putJson("/api/v1/invoices/{$draft->id}/fields", ['values' => [$saved['fields'][0]['key'] => 'API']])->assertOk()->assertJsonPath("fields.{$saved['fields'][0]['key']}", 'API');
});

it('does not issue a value that no longer fits its field', function () {
    saveDesign();
    $keys = fieldKeys();
    $draft = draft([freeLine('1', '100')]);
    app(Invoices::class)->setCustomValues($draft, [$keys['Contract'] => 'abc', $keys['Region'] => 'South'], $this->controller);
    $fields = InvoiceDesign::current()->fieldList();
    $fields[0]['type'] = 'date';
    $fields[2]['options'] = ['West'];
    saveDesign(['fields' => $fields]);

    expect(app(Invoices::class)->preview($draft->refresh())['problems'])->toContain('field_values')
        ->and(InvoiceDesign::current()->filled($draft->custom_values))->toBe([])
        ->and(fn () => issue($draft))->toThrow(ValidationException::class);
});

it('previews unsaved choices only for who may save them', function () {
    $html = function (User $user): string {
        $data = null;
        View::composer('invoices::invoice', function ($view) use (&$data): void {
            $data = $view->getData();
        });
        $this->actingAs($user)->get('/invoices/design-sample?layout=custom&intro=Pay+elsewhere')->assertOk();

        return view('invoices::invoice', $data)->render();
    };

    expect($html($this->controller))->not->toContain('Pay elsewhere')
        ->and($html(invUser('admin')))->toContain('Pay elsewhere');
});

it('records old and new texts of the design in the audit trail, and refuses one field key twice', function () {
    saveDesign(['intro' => 'First words']);
    saveDesign(['intro' => 'Other words']);
    $entry = AuditEntry::query()->where('action', 'invoices.design_changed')->get()->last();
    expect(json_encode($entry->getAttributes()))->toContain('First words')->toContain('Other words');

    $key = strtolower((string) Str::ulid());
    $field = ['key' => $key, 'label' => 'A', 'type' => 'text', 'print' => true];
    $this->actingAs(invUser('admin'))->withSession(['auth.password_confirmed_at' => time()])
        ->put('/invoices/design', designInput(['fields' => [$field, [...$field, 'key' => strtoupper($key)]]]))
        ->assertSessionHasErrors('fields.0.key');
});
it('keeps the free texts off cancellations and credit notes, and in the e-invoice of the invoice', function () {
    saveDesign();
    $this->company->update(['einvoice_format' => 'zugferd']);
    $first = issue(draft([freeLine('1', '100')]));
    $second = issue(draft([freeLine('1', '100')]));
    expect($first->content()['xml'])->toContain('Thank you for the order.')->toContain('Kind regards');

    $cancellation = app(Invoices::class)->cancel($first, $this->controller);
    $note = app(Invoices::class)->credit($second, [1 => 5000], 'Too much', $this->controller);
    foreach ([$cancellation, $note] as $document) {
        expect($document->content()['design'])->not->toHaveKey('intro')->not->toHaveKey('outro')
            ->and($document->content()['xml'])->not->toContain('Kind regards');
    }
});

it('writes numbers and dates of own fields the same in PDF, Word and e-invoice, and refuses ambiguous numbers', function () {
    saveDesign();
    $keys = fieldKeys();
    $this->company->update(['einvoice_format' => 'zugferd']);
    $draft = draft([freeLine('1', '100')]);
    $this->actingAs($this->controller)->put("/invoices/{$draft->id}/fields", ['values' => [$keys['Internal'] => '1.000']])->assertSessionHasErrors("values.{$keys['Internal']}");
    app(Invoices::class)->setCustomValues($draft, [$keys['Signed'] => '2026-09-01'], $this->controller);
    $invoice = issue($draft);

    [$html] = designHtml($invoice);
    expect($html)->toContain('01/09/2026')
        ->and(docxText(app(InvoiceDoc::class)->render($invoice)))->toContain('Signed: 01/09/2026')
        ->and($invoice->content()['xml'])->toContain('Signed: 01/09/2026');
});

it('prints its own opening and closing text, else the one of the design, sealed on issue (GS-07)', function () {
    $this->actingAs($this->controller);
    InvoiceDesign::current()->forceFill(['options' => ['intro' => 'Dear customer', 'outro' => 'Kind regards']])->save();

    // Untouched: the texts of the design.
    expect(designHtml(issue(draft([freeLine('1', '100')])))[0])->toContain('Dear customer')->toContain('Kind regards');

    // The design text sent back unchanged stays the design text; an emptied one is gone.
    $invoice = draft([freeLine('1', '100')]);
    $this->put("/invoices/{$invoice->id}/texts", ['intro' => 'Dear customer', 'closing' => ''])->assertSessionHasNoErrors();
    expect($invoice->refresh()->intro)->toBeNull()->and($invoice->closing)->toBe('')
        ->and(designHtml(issue($invoice))[0])->toContain('Dear customer')->not->toContain('Kind regards');

    $invoice = draft([freeLine('1', '100')]);
    $this->put("/invoices/{$invoice->id}/texts", ['intro' => 'Offer of <b>March</b>', 'closing' => 'Thank you'])->assertSessionHasNoErrors();
    $copy = app(Invoices::class)->copy($invoice->refresh(), $this->controller);
    expect($copy->intro)->toBe('Offer of <b>March</b>')->and($copy->closing)->toBe('Thank you');

    $issued = issue($invoice)->refresh();
    expect(designHtml($issued)[0])->toContain('Offer of &lt;b&gt;March&lt;/b&gt;')->not->toContain('<b>March')
        ->and($issued->content()['design']['outro'])->toBe('Thank you');
    $this->put("/invoices/{$issued->id}/texts", ['intro' => 'Late', 'closing' => 'Late'])->assertSessionHasErrors();
    expect($issued->refresh()->intro)->toBe('Offer of <b>March</b>');
});

it('keeps an internal note off the document, also after issue, with an audit entry (GS-07)', function () {
    $this->actingAs($this->controller);
    $issued = issue(draft([freeLine('1', '100')]))->refresh();
    $hash = $issued->content_hash;

    $this->put("/invoices/{$issued->id}/note", ['internal_note' => 'Call before the reminder'])->assertSessionHasNoErrors();
    $issued->refresh();
    expect($issued->internal_note)->toBe('Call before the reminder')->and($issued->content_hash)->toBe($hash)
        ->and($issued->snapshot)->not->toContain('Call before')
        ->and(designHtml($issued)[0])->not->toContain('Call before')
        ->and(AuditEntry::query()->where('action', 'invoices.note_changed')->count())->toBe(1);
    $this->get("/invoices/{$issued->id}")->assertOk()->assertInertia(fn ($page) => $page->where('invoice.internal_note', 'Call before the reminder'));

    $this->put("/invoices/{$issued->id}/note", ['internal_note' => ''])->assertSessionHasNoErrors();
    expect($issued->refresh()->internal_note)->toBeNull();
});

/*
 * GS-09: send options.
 */

it('sends to typed addresses with copies, own words and an extra file, the sealed PDF unchanged (GS-09)', function () {
    config(['queue.default' => 'sync']);
    $this->actingAs($this->controller);
    $invoice = issue(draft([freeLine('1', '100')]));
    $sent = [];
    Event::listen(MessageSending::class, function (MessageSending $e) use (&$sent): void {
        $sent[] = $e->message;
    });

    $this->post("/invoices/{$invoice->id}/send", [
        'recipients' => ['AP@client.example'], 'cc' => ['boss@client.example'], 'confirmed_recipients' => ['ap@client.example', 'boss@client.example'], 'subject' => 'Ihre {number}', 'message' => "1.234,00 *due*\n<b>x</b>",
        'attachment' => UploadedFile::fake()->createWithContent('hours.csv', "day;hours\n2026-10-01;8\n"),
    ])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);

    expect(InvoiceDelivery::query()->orderBy('kind', 'desc')->pluck('recipient', 'kind')->all())->toBe(['to' => 'ap@client.example', 'cc' => 'boss@client.example'])
        ->and($sent)->toHaveCount(2)->and($sent[0]->getSubject())->toBe("Ihre {$invoice->number}")
        ->and(array_map(fn ($a) => $a->getFilename(), $sent[0]->getAttachments()))->toBe(["{$invoice->number}.pdf", 'hours.csv'])
        ->and($sent[0]->getAttachments()[0]->getBody())->toBe(app(Originals::class)->pdf($invoice))
        ->and($sent[0]->getHtmlBody())->toContain('*due*')->not->toContain('<b>x</b>')->not->toContain('<em>due');
});

it('never mails an extra file that the virus scan found infected (BL-010)', function () {
    config(['queue.default' => 'sync']);
    $this->actingAs($this->controller);
    $invoice = issue(draft([freeLine('1', '100')]));
    $sent = [];
    Event::listen(MessageSending::class, function (MessageSending $e) use (&$sent): void {
        $sent[] = $e->message;
    });
    Queue::fake();

    $this->post("/invoices/{$invoice->id}/send", ['recipients' => ['ap@client.example'], 'confirmed_recipients' => ['ap@client.example'], 'attachment' => UploadedFile::fake()->createWithContent('hours.csv', "day;hours\n2026-10-01;8\n")])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $delivery = InvoiceDelivery::query()->sole();
    StoredFile::query()->findOrFail($delivery->attachment_file_id)->update(['scan_status' => 'infected']);

    (new SendInvoice($this->tenant->id, $delivery->id))->handle(app(TenantContext::class));

    expect($sent)->toBe([])->and($delivery->refresh()->status)->toBe('failed');
});

it('says that a mail failed when the mails of the day were used up while it waited', function () {
    $this->actingAs($this->controller);
    $invoice = issue(draft([freeLine('1', '100')]));
    Queue::fake();
    $this->post("/invoices/{$invoice->id}/send", ['recipients' => ['ap@client.example'], 'confirmed_recipients' => ['ap@client.example']])->assertSessionHasNoErrors();
    config(['queue.default' => 'sync']);
    $this->tenant->update(['max_users' => 3]);
    app(TenantContext::class)->set($this->tenant);
    app(PlanLimit::class)->countMail(PlanLimit::MAILS_A_DAY);
    $delivery = InvoiceDelivery::query()->sole();
    (new SendInvoice($this->tenant->id, $delivery->id))->handle(app(TenantContext::class));
    expect($delivery->refresh()->status)->toBe('failed');
});

it('refuses a forbidden or large file, too many addresses and drafts, and offers to send again (GS-09)', function () {
    config(['queue.default' => 'sync']);
    $this->actingAs($this->controller);
    $invoice = issue(draft([freeLine('1', '100')]));
    $send = fn (array $data) => $this->post("/invoices/{$invoice->id}/send", $data + ['recipients' => ['a@client.example'], 'confirmed_recipients' => ['a@client.example']]);

    $send(['attachment' => UploadedFile::fake()->createWithContent('run.php', '<?php echo 1;')])->assertSessionHasErrors('attachment');
    $send(['attachment' => UploadedFile::fake()->create('big.pdf', 11 * 1024, 'application/pdf')])->assertSessionHasErrors('attachment');
    $send(['cc' => array_map(fn (int $i) => "c{$i}@client.example", range(1, 10))])->assertSessionHasErrors('recipients');
    $send(['subject' => "a\nBcc: x@y.example"])->assertSessionHasErrors('subject');
    $draft = draft([freeLine('1', '100')]);
    $this->post("/invoices/{$draft->id}/send", ['recipients' => ['a@client.example']])->assertStatus(422);
    expect(InvoiceDelivery::query()->count())->toBe(0);

    Event::listen(MessageSending::class, function (): void {
        throw new RuntimeException('mail server down');
    });
    $send([])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $delivery = InvoiceDelivery::query()->sole();
    expect($delivery->status)->toBe('failed');

    Event::forget(MessageSending::class);
    $this->post("/invoices/{$invoice->id}/deliveries/{$delivery->id}/retry")->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    expect($delivery->refresh()->status)->toBe('sent');
    $this->post("/invoices/{$invoice->id}/deliveries/{$delivery->id}/retry")->assertStatus(422);
});

/*
 * GS-08: discounts.
 */

it('rounds a line discount once and shows it on the document (GS-08)', function () {
    $this->actingAs($this->controller);
    $issued = issue(draft([freeLine('10', '19.99', changes: ['discount_ppm' => 100_000])]))->refresh();
    $content = $issued->content();

    expect($issued->net_minor)->toBe(17_991)->and($issued->tax_minor)->toBe(3_418)->and($issued->gross_minor)->toBe(21_409)
        ->and($content['lines'][0]['discount_ppm'])->toBe(100_000)->and($content['lines'][0]['allowance_minor'])->toBe(1_999)
        ->and(designHtml($issued)[0])->toContain('discount 10 %');
});

it('splits a discount on the whole over the tax rates and adds up to the cent (GS-08)', function () {
    $this->actingAs($this->controller);
    $invoice = draft([freeLine('1', '100.10'), freeLine('1', '33.33', 'reduced')]);
    $this->put("/invoices/{$invoice->id}/discount", ['discount' => '101'])->assertSessionHasErrors('discount');
    $this->put("/invoices/{$invoice->id}/discount", ['discount' => '-1'])->assertSessionHasErrors('discount');
    $this->put("/invoices/{$invoice->id}/discount", ['discount' => '5'])->assertSessionHasNoErrors();
    expect($invoice->refresh()->net_minor)->toBe(12_676);

    $issued = issue($invoice)->refresh();
    $content = $issued->content();
    expect(array_column($content['groups'], 'net_minor'))->toBe([9_510, 3_166])
        ->and(array_column($content['groups'], 'discount_minor'))->toBe([500, 167])
        ->and(array_column($content['groups'], 'tax_minor'))->toBe([1_807, 222])
        ->and([$content['subtotal_minor'], $content['discount_minor'], $issued->net_minor, $issued->tax_minor, $issued->gross_minor])->toBe([13_343, 667, 12_676, 2_029, 14_705])
        ->and(designHtml($issued)[0])->toContain('Discount 5 %');

    // What can be given back is what was charged, not the price before the discount.
    $invoices = app(Invoices::class);
    expect(fn () => $invoices->credit($issued, [2 => 3_167], 'x', $this->controller))->toThrow(ValidationException::class);
    $note = $invoices->credit($issued->refresh(), [1 => 9_510, 2 => 3_166], 'All back', $this->controller)->refresh();
    expect($note->gross_minor)->toBe(-14_705)->and($issued->refresh()->openMinor())->toBe(0)
        ->and($note->content())->not->toHaveKey('discount_minor');
});

it('turns every discount figure around on cancellation and keeps discounts on a copy (GS-08)', function () {
    $this->actingAs($this->controller);
    $invoice = draft([freeLine('10', '19.99', changes: ['discount_ppm' => 100_000]), freeLine('1', '33.33', 'reduced')]);
    app(Invoices::class)->setDiscount($invoice, 50_000, $this->controller);
    $issued = issue($invoice->refresh())->refresh();

    $copy = app(Invoices::class)->copy($issued, $this->controller);
    expect($copy->discount_ppm)->toBe(50_000)->and($copy->net_minor)->toBe($issued->net_minor);

    $back = app(Invoices::class)->cancel($issued, $this->controller)->refresh()->content();
    $was = $issued->content();
    expect([$back['net_minor'], $back['tax_minor'], $back['gross_minor'], $back['discount_minor'], $back['subtotal_minor']])
        ->toBe([-$was['net_minor'], -$was['tax_minor'], -$was['gross_minor'], -$was['discount_minor'], -$was['subtotal_minor']])
        ->and(array_column($back['groups'], 'discount_minor'))->toBe(array_map(fn (int $v): int => -$v, array_column($was['groups'], 'discount_minor')))
        ->and($back['lines'][0]['allowance_minor'])->toBe(-1_999);
});

it('writes discounts as allowances in the e-invoice, valid against the schema (GS-08)', function () {
    $this->actingAs($this->controller);
    $invoice = draft([freeLine('10', '19.99', changes: ['discount_ppm' => 100_000]), freeLine('1', '33.33', 'reduced')]);
    app(Invoices::class)->setDiscount($invoice, 50_000, $this->controller);
    $issued = issue($invoice->refresh())->refresh();
    $content = $issued->content();

    // A plain PDF customer: the writer is asked directly.
    $xml = app(EInvoice::class)->write($content);
    expect($xml)->toContain('<ram:AllowanceTotalAmount>')->toContain('<ram:ActualAmount>19.99</ram:ActualAmount>')
        ->toContain('<ram:TaxBasisTotalAmount>'.number_format($issued->net_minor / 100, 2, '.', '').'</ram:TaxBasisTotalAmount>')
        ->and(app(EInvoice::class)->validate($xml))->toBe([])
        ->and(substr_count($xml, '<ram:SpecifiedTradeAllowanceCharge>'))->toBe(3);
});

it('lowers the base and shows no tax where the recipient owes it (GS-08)', function () {
    $this->actingAs($this->controller);
    $invoice = draft([freeLine('10', '120')], invCompany('eu_business', 'AT', 'ATU12345678'));
    app(Invoices::class)->setDiscount($invoice, 100_000, $this->controller);
    $issued = issue($invoice->refresh())->refresh();

    expect([$issued->net_minor, $issued->tax_minor, $issued->gross_minor])->toBe([108_000, 0, 108_000]);
});

it('holds the daily mail limit against a parallel request and records which deliveries were queued (security review)', function () {
    config(['queue.default' => 'sync']);
    $this->actingAs($this->controller);
    $invoice = issue(draft([freeLine('1', '100')]));
    $this->post("/invoices/{$invoice->id}/send", ['recipients' => ['a@client.example'], 'confirmed_recipients' => ['a@client.example']])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $entry = AuditEntry::query()->where('action', 'invoices.sent')->sole();
    expect(json_encode($entry->getAttributes()))->toContain(InvoiceDelivery::query()->sole()->id);

    // Another request used up the day between the look and the count.
    $key = "invoice-mail:{$this->controller->tenant_id}:{$this->controller->id}";
    RateLimiter::increment($key, 86_400, 199);
    $stale = Mockery::mock(Illuminate\Cache\RateLimiter::class, [app('cache')->driver(config('cache.limiter'))])->makePartial();
    $stale->shouldReceive('remaining')->andReturn(200);
    RateLimiter::swap($stale);
    $this->post("/invoices/{$invoice->id}/send", ['recipients' => ['b@client.example'], 'confirmed_recipients' => ['b@client.example']])->assertSessionHasErrors('recipients');
    expect(RateLimiter::attempts($key))->toBe(200);
});

it('shows the discount of a cancellation from what is sealed, on screen and API (finance review)', function () {
    $this->actingAs($this->controller);
    $invoice = draft([freeLine('1', '100')]);
    $this->put("/invoices/{$invoice->id}/discount", ['discount' => '5'])->assertSessionHasNoErrors();
    $issued = issue($invoice->refresh());
    $cancellation = app(Invoices::class)->cancel($issued->refresh(), $this->controller);
    app(TenantContext::class)->set($this->tenant);
    $this->get("/invoices/{$cancellation->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('invoice.discount_ppm', 50_000));
});

it('mails an address once, and leaves a text that is not sent as it is (QA review)', function () {
    config(['queue.default' => 'sync']);
    $this->actingAs($this->controller);
    $invoice = draft([freeLine('1', '100')]);
    $this->put("/invoices/{$invoice->id}/texts", ['intro' => 'Hello', 'closing' => 'Bye'])->assertSessionHasNoErrors();
    $this->put("/invoices/{$invoice->id}/texts", ['intro' => 'Hi'])->assertSessionHasNoErrors();
    expect([$invoice->refresh()->intro, $invoice->closing])->toBe(['Hi', 'Bye']);

    $issued = issue($invoice);
    $this->post("/invoices/{$issued->id}/send", ['recipients' => ['a@client.example'], 'confirmed_recipients' => ['a@client.example'], 'cc' => ['A@client.example'], 'bcc' => ['a@client.example']])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    expect(InvoiceDelivery::query()->pluck('kind')->all())->toBe(['to']);
});

it('marks a delivery as failed when its file cannot be read (QA review)', function () {
    config(['queue.default' => 'sync']);
    $this->actingAs($this->controller);
    $invoice = issue(draft([freeLine('1', '100')]));
    Storage::disk('local')->delete(InvoiceOriginal::query()->where('invoice_id', $invoice->id)->where('kind', 'pdf')->sole()->path);
    $this->post("/invoices/{$invoice->id}/send", ['recipients' => ['a@client.example'], 'confirmed_recipients' => ['a@client.example']])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    expect(InvoiceDelivery::query()->sole()->status)->toBe('failed');
});

it('refuses an export that would be cut off and searches every matching customer (BL-089)', function () {
    $this->actingAs($this->controller);
    $invoice = draft([freeLine('1', '100')]);
    $row = (array) DB::table('invoices')->where('id', $invoice->id)->first();
    foreach (array_chunk(range(1, 5000), 200) as $chunk) {
        DB::table('invoices')->insert(array_map(fn (int $i): array => [...$row, 'id' => strtolower((string) Str::ulid())], $chunk));
    }
    $this->get('/invoices/export?status=draft')->assertRedirect('/invoices?status=draft');

    $company = (array) DB::table('companies')->where('id', $invoice->company_id)->first();
    foreach (array_chunk(range(1, 501), 100) as $chunk) {
        DB::table('companies')->insert(array_map(fn (int $i): array => [...$company, 'id' => strtolower((string) Str::ulid()), 'number' => "Z-{$i}", 'name' => "Many {$i}"], $chunk));
    }
    expect(app(CompanyDirectory::class)->search('Many'))->toHaveCount(501);
});

/*
 * BL-101: the policy for external sharing holds for the mails of invoices.
 */

/** Allows mails to people outside only for these domains, as Admin > Settings does. */
function invAllowDomains(?string $domains): void
{
    $settings = app(Settings::class);
    $settings->save('core', [...$settings->values('core'), 'external_share_domains' => $domains], invUser('admin'));
    app()->forgetScopedInstances();
}

it('refuses an invoice mail to an address outside the allowed domains, queues nothing and keeps the audit entry (BL-101)', function (array $with) {
    config(['queue.default' => 'sync']);
    $this->actingAs($this->controller);
    $invoice = issue(draft([freeLine('1', '100')]));
    invAllowDomains('customer.test');
    $sent = [];
    Event::listen(MessageSending::class, function (MessageSending $e) use (&$sent): void {
        $sent[] = $e->message;
    });

    $this->post("/invoices/{$invoice->id}/send", ['recipients' => ['buyer@customer.test'], ...$with])->assertSessionHasErrors('recipients');
    app(TenantContext::class)->set($this->tenant);

    expect(InvoiceDelivery::query()->count())->toBe(0)->and($sent)->toBe([])
        ->and(AuditEntry::query()->where('action', 'invoices.sent')->count())->toBe(0)
        // The entry stays although the request failed, and names the domain only.
        ->and(AuditEntry::query()->where('action', 'external_sharing.refused')->sole()->contextData())->toBe(['context' => 'invoice', 'count' => 1, 'domains' => ['evil.example']]);
})->with([
    'to' => [['recipients' => ['buyer@customer.test', 'spy@evil.example']]],
    'cc' => [['cc' => ['spy@evil.example']]],
    'bcc' => [['bcc' => ['SPY@Evil.example']]],
]);

it('mails an invoice to an allowed domain as before (BL-101)', function () {
    config(['queue.default' => 'sync']);
    $this->actingAs($this->controller);
    $invoice = issue(draft([freeLine('1', '100')]));
    invAllowDomains('customer.test');

    $this->post("/invoices/{$invoice->id}/send", ['recipients' => ['Buyer@Customer.test'], 'confirmed_recipients' => ['buyer@customer.test']])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);

    expect(InvoiceDelivery::query()->sole()->status)->toBe('sent')
        ->and(AuditEntry::query()->where('action', 'external_sharing.refused')->count())->toBe(0);
});

it('does not send an invoice mail that waited in the queue when the policy changed meanwhile (BL-101)', function () {
    config(['queue.default' => 'sync']);
    $this->actingAs($this->controller);
    $invoice = issue(draft([freeLine('1', '100')]));
    Bus::fake([SendInvoice::class]);
    $this->post("/invoices/{$invoice->id}/send", ['recipients' => ['spy@evil.example'], 'confirmed_recipients' => ['spy@evil.example']])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $delivery = InvoiceDelivery::query()->sole();
    $sent = [];
    Event::listen(MessageSending::class, function (MessageSending $e) use (&$sent): void {
        $sent[] = $e->message;
    });

    invAllowDomains('customer.test');
    (new SendInvoice($this->tenant->id, $delivery->id))->handle(app(TenantContext::class));
    app(TenantContext::class)->set($this->tenant);

    expect($delivery->refresh()->status)->toBe('failed')->and($sent)->toBe([])
        ->and(AuditEntry::query()->where('action', 'external_sharing.refused')->sole()->contextData())->toMatchArray(['context' => 'invoice_mail', 'domains' => ['evil.example']]);
});

it('refuses to send a failed invoice mail again to an address outside the allowed domains (BL-101)', function () {
    config(['queue.default' => 'sync']);
    $this->actingAs($this->controller);
    $invoice = issue(draft([freeLine('1', '100')]));
    Event::listen(MessageSending::class, function (): void {
        throw new RuntimeException('mail server down');
    });
    $this->post("/invoices/{$invoice->id}/send", ['recipients' => ['spy@evil.example'], 'confirmed_recipients' => ['spy@evil.example']])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $delivery = InvoiceDelivery::query()->sole();
    Event::forget(MessageSending::class);

    invAllowDomains('customer.test');
    $this->post("/invoices/{$invoice->id}/deliveries/{$delivery->id}/retry")->assertSessionHasErrors('recipients');
    app(TenantContext::class)->set($this->tenant);

    expect($delivery->refresh()->status)->toBe('failed')
        ->and(AuditEntry::query()->where('action', 'external_sharing.refused')->sole()->contextData())->toBe(['context' => 'invoice', 'count' => 1, 'domains' => ['evil.example']]);
});

it('numbers in the format the company chose and keeps the counter when the format changes (S-1711)', function () {
    sellerData(['number_prefix' => 'RE', 'number_pattern' => '{prefix}-{year}-{number:3}', 'number_start' => 3, 'number_start_year' => 2026]);
    $first = issue(draft([freeLine('1', '100')]));
    expect([$first->number, issue(draft([freeLine('1', '100')]))->number])->toBe(['RE-2026-003', 'RE-2026-004'])
        ->and([$first->series_period, $first->series_value])->toBe(['2026', 3]);

    sellerData(['number_prefix' => 'RE', 'number_pattern' => '{number}/{year}', 'cancellation_prefix' => 'ST']);
    $third = issue(draft([freeLine('1', '100')]));
    expect($third->number)->toBe('5/2026')->and($first->refresh()->number)->toBe('RE-2026-003');
    numberCheck(true);

    // A slash never reaches the name of a file.
    $disposition = $this->actingAs($this->controller)->get("/invoices/{$third->id}/pdf")->assertOk()->headers->get('Content-Disposition');
    expect($disposition)->toContain('filename="5-2026.pdf"');
});

it('takes the first number of a chosen year, and fixes it once a number of that year is issued (S-1711)', function () {
    issue(draft([freeLine('1', '100')]));
    sellerData(['number_prefix' => 'RE', 'number_start' => 41, 'number_start_year' => 2027]);
    // This year goes on as before.
    expect(issue(draft([freeLine('1', '100')]))->number)->toBe('RE-2026-0002');

    $this->travelTo('2027-01-05 09:00:00');
    $late = fn () => app(Invoices::class)->finalizeUnseen(app(Invoices::class)->draft($this->company->id, '2026-12-01', '2026-12-31', [freeLine('1', '1')], $this->controller), $this->controller);
    expect($late()->number)->toBe('RE-2027-0041')->and($late()->number)->toBe('RE-2027-0042');
    numberCheck(true);

    foreach ([['number_start' => 3, 'number_start_year' => 2027], ['number_start' => 99, 'number_start_year' => 2027], ['number_start' => 41, 'number_start_year' => 2026]] as $change) {
        expect(fn () => sellerData(['number_prefix' => 'RE', ...$change]))->toThrow(ValidationException::class, __('invoices:problem.number_start_taken', ['year' => $change['number_start_year']]));
    }
    // Saving the same values again is no change.
    sellerData(['number_prefix' => 'RE', 'number_start' => 41, 'number_start_year' => 2027]);
});

it('refuses a number format that could print one number twice or none at all (S-1711)', function (array $settings, bool $ownMessage) {
    $refused = null;
    try {
        sellerData($settings);
    } catch (ValidationException $e) {
        $refused = $e;
    }
    expect($refused)->not->toBeNull()->and($refused?->errors())->toHaveKey('number_pattern');
    // The rule about prefixes says what is wrong in words, with the braces printed.
    if ($ownMessage) {
        expect($refused?->errors()['number_pattern'][0])->toBe(__('invoices:problem.number_pattern'))->toContain('{prefix}');
    }
})->with([
    'no number' => [['number_pattern' => '{prefix}-{year}'], false],
    'a prefix right before the number' => [['number_pattern' => '{prefix}{number}/{year}'], false],
    'a prefix right after the number' => [['number_pattern' => '{year}/{number:3}{prefix}'], false],
    'a padding of zero' => [['number_pattern' => '{year}-{number:0}'], false],
    'a padding of ten' => [['number_pattern' => '{year}-{number:10}'], false],
    'a lower case token' => [['number_pattern' => '{prefix}-{Year}-{number}'], false],
    'a line break at the end' => [['number_pattern' => "{prefix}-{year}-{number}\n"], false],
    'longer than 30 characters' => [['number_pattern' => '{prefix}{prefix}{prefix}{year}{number}'], false],
    'two numbers' => [['number_pattern' => '{number}-{year}-{number}'], false],
    'no year' => [['number_pattern' => '{prefix}-{number}'], false],
    'a space' => [['number_pattern' => '{prefix} {year} {number}'], false],
    'a padding of seven' => [['number_pattern' => '{year}-{number:7}'], false],
    'no prefix in either series' => [['number_pattern' => '{number}/{year}', 'cancellation_pattern' => '{number}/{year}'], true],
    'no prefix, and the other prefix only digits' => [['number_pattern' => '{number}/{year}', 'cancellation_prefix' => '12'], true],
]);

it('numbers cancellations and credit notes in their own format and start, through 999 to 1000 and the turn of the year (S-1711)', function () {
    sellerData(['number_prefix' => 'RE', 'number_pattern' => '{prefix}{yy}/{number:3}', 'number_start' => 998, 'cancellation_prefix' => 'ST', 'cancellation_pattern' => '{prefix}-{year}-{number:2}', 'cancellation_start' => 7, 'number_start_year' => 2026]);
    $issued = array_map(fn () => issue(draft([freeLine('1', '100')])), [1, 2, 3]);
    expect(array_map(fn (Invoice $i): string => $i->number, $issued))->toBe(['RE26/998', 'RE26/999', 'RE26/1000']);

    $cancellation = app(Invoices::class)->cancel($issued[0], $this->controller);
    $note = app(Invoices::class)->credit($issued[1]->refresh(), [1 => 1000], 'Discount', $this->controller);
    expect([$cancellation->number, $note->number])->toBe(['ST-2026-07', 'ST-2026-08'])
        ->and([$note->series_period, $note->series_value])->toBe(['2026', 8]);
    numberCheck(true);

    // The first numbers are for 2026 only. In Sarajevo it is 2027 an hour before it is in UTC.
    $this->tenant->update(['timezone' => 'Europe/Sarajevo']);
    $this->travelTo('2026-12-31 22:59:59');
    expect(issue(draft([freeLine('1', '100')]))->number)->toBe('RE26/1001');
    $this->travelTo('2026-12-31 23:00:01');
    $next = issue(draft([freeLine('1', '100')]));
    expect($next->number)->toBe('RE27/001')
        ->and(app(Invoices::class)->cancel($next, $this->controller)->number)->toBe('ST-2027-01');
    numberCheck(true);
});

it('refuses a first number that would not be used, and a year that never comes (S-1711)', function () {
    sellerData(['number_prefix' => 'RE', 'number_start' => 41]);
    issue(draft([freeLine('1', '100')]));

    // Numbers are issued already: without a year of its own a new first number would do nothing.
    $refused = fn (array $settings): ?ValidationException => rescue(fn () => sellerData($settings) ?? null, fn ($e) => $e instanceof ValidationException ? $e : throw $e, false);
    expect($refused(['number_prefix' => 'RE', 'number_start' => 5]))->toBeInstanceOf(ValidationException::class)
        ->and($refused(['number_prefix' => 'RE', 'number_start' => 5])->errors()['number_start'][0] ?? '')->toBe(__('invoices:problem.number_start_issued'));
    // The same value again, or a start for the next year, is fine.
    expect($refused(['number_prefix' => 'RE', 'number_start' => 41]))->toBeNull()
        ->and($refused(['number_prefix' => 'RE', 'number_start' => 5, 'number_start_year' => 2027]))->toBeNull();

    // A year in the past or after next year can never be the first of a series.
    foreach ([2025, 2028] as $year) {
        expect($refused(['number_prefix' => 'RE', 'number_start' => 5, 'number_start_year' => $year])?->errors()['number_start_year'][0] ?? '')->toBe(__('invoices:problem.number_start_year'));
    }
});

it('finds a series value that was changed under a sealed number (S-1711)', function () {
    $one = issue(draft([freeLine('1', '100')]));
    issue(draft([freeLine('1', '100')]));
    numberCheck(true);

    DB::table('invoices')->where('id', $one->id)->update(['series_value' => 5]);
    expect(numberCheck(false))->toContain(__('invoices:number_check.beyond', ['tenant' => $this->tenant->slug, 'number' => 'INV-2026-0001']));
});

it('still finds a changed number of a document in another format (S-1711)', function () {
    sellerData(['number_prefix' => 'RE', 'number_pattern' => '{number}/{year}']);
    $one = issue(draft([freeLine('1', '100')]));
    issue(draft([freeLine('1', '100')]));
    numberCheck(true);

    DB::table('invoices')->where('id', $one->id)->update(['number' => '7/2026']);
    expect(numberCheck(false))->toContain(__('invoices:number_check.columns', ['tenant' => $this->tenant->slug, 'number' => '7/2026']));
});

it('checks the bank details of the seller when they are changed (S-1709)', function (array $settings, string $field) {
    $refused = null;
    try {
        sellerData($settings);
    } catch (ValidationException $e) {
        $refused = $e;
    }
    expect($refused?->errors())->toHaveKey($field);
})->with([
    'an IBAN with a wrong check digit' => [['iban' => 'DE89 3704 0044 0532 0130 01'], 'iban'],
    'a domestic account number as IBAN' => [['iban' => '1290-0794-0102'], 'iban'],
    'an IBAN of another length than its country' => [['iban' => 'DE89 3704 0044 0532 0130'], 'iban'],
    'a BIC of the wrong form' => [['bic' => 'TEST-DE'], 'bic'],
    'a mail address of the wrong form' => [['contact_email' => 'billing at example.test'], 'contact_email'],
]);

it('takes a good IBAN with spaces or without and leaves a stored value alone until it is changed (S-1709)', function () {
    sellerData(['iban' => 'de89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX']);
    sellerData(['iban' => 'DE89370400440532013000', 'bic' => 'TESTDEFFXXX']);

    // A value that was stored before the check existed does not block saving the rest of the profile.
    Setting::query()->where('key', 'invoices.iban')->firstOrFail()->update(['value' => '1290-0794-0102']);
    app()->forgetScopedInstances();
    sellerData(['iban' => '1290-0794-0102', 'bic' => 'TESTDEFFXXX', 'city' => 'Ulm']);
    expect(app(Seller::class)->data()['city'])->toBe('Ulm');
    expect(fn () => sellerData(['iban' => '1290-0794-0103', 'bic' => 'TESTDEFFXXX']))->toThrow(ValidationException::class);
});

it('prints the register data and the managing directors of the seller in every design, in Word and in the e-invoice, only when they are filled in (S-1709)', function () {
    $plain = issue(draft([freeLine('1', '100')]));
    expect($plain->content()['seller'])->not->toHaveKeys(['register_number', 'register_court', 'directors'])
        ->and(pdfText($plain))->not->toContain('Register number');

    sellerData(['register_number' => 'HRB 000000', 'register_court' => 'Synthetic District Court', 'directors' => 'Alex Example, Sam Sample']);
    $this->company->update(['einvoice_format' => 'zugferd']);
    $invoice = issue(draft([freeLine('1', '100')]));
    expect($invoice->content()['seller'])->toMatchArray(['register_number' => 'HRB 000000', 'register_court' => 'Synthetic District Court', 'directors' => 'Alex Example, Sam Sample']);

    foreach ([null, 'modern', 'business', 'custom'] as $design) {
        $this->actingAs($this->controller);
        sellerData(['register_number' => 'HRB 000000', 'register_court' => 'Synthetic District Court', 'directors' => 'Alex Example, Sam Sample', 'design' => $design]);
        $issued = issue(draft([freeLine('1', '100')]));
        expect(pdfText($issued))->toContain('Register number: HRB 000000')->toContain('Register court: Synthetic District Court')->toContain('Managing directors: Alex Example, Sam Sample');
    }

    expect(docxText(app(InvoiceDoc::class)->render($invoice)))->toContain('Register number: HRB 000000')->toContain('Managing directors: Alex Example, Sam Sample');
    // BT-30 and BT-33 stand after the name and before the contact, as the schema orders them.
    $xml = (string) $invoice->content()['xml'];
    $name = (int) strpos($xml, '<ram:Name>Synthetic Seller GmbH</ram:Name>');
    expect($xml)->toContain('<ram:SpecifiedLegalOrganization><ram:ID>HRB 000000</ram:ID></ram:SpecifiedLegalOrganization>')
        ->and(strpos($xml, '<ram:Description>'))->toBeGreaterThan($name)
        ->and(strpos($xml, '<ram:SpecifiedLegalOrganization>'))->toBeGreaterThan((int) strpos($xml, '<ram:Description>'))
        ->and(strpos($xml, '<ram:DefinedTradeContact>'))->toBeGreaterThan((int) strpos($xml, '<ram:SpecifiedLegalOrganization>'));
});

it('compares a changed IBAN without spaces and case, writes it normalised to the e-invoice, and takes a unicode mail address (S-1709)', function () {
    $this->company->update(['einvoice_format' => 'zugferd']);
    sellerData(['iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'testdexx', 'contact_email' => 'billing@example.test']);
    Setting::query()->where('key', 'invoices.iban')->firstOrFail()->update(['value' => '129007940102']);
    app()->forgetScopedInstances();
    // The same stored value, only spaced differently, is no change: the rest of the profile still saves.
    sellerData(['iban' => '1290 0794 0102', 'bic' => 'testdexx', 'city' => 'Ulm']);

    sellerData(['iban' => 'de89 3704 0044 0532 0130 00', 'bic' => 'testdexx', 'contact_email' => 'šime@example.test']);
    $xml = (string) issue(draft([freeLine('1', '100')]))->content()['xml'];
    expect($xml)->toContain('<ram:IBANID>DE89370400440532013000</ram:IBANID>')->toContain('<ram:BICID>TESTDEXX</ram:BICID>');
});

it('writes a register court of 0 to the e-invoice (S-1709)', function () {
    $this->company->update(['einvoice_format' => 'zugferd']);
    sellerData(['register_court' => '0']);
    expect((string) issue(draft([freeLine('1', '100')]))->content()['xml'])->toContain('<ram:Description>0</ram:Description>');
});

it('counts the invoices of each status for the tabs of the list and keeps the other filters (S-1742)', function () {
    issue(draft([freeLine('1', '100')]));
    $late = issue(draft([freeLine('1', '100')]));
    $paid = issue(draft([freeLine('1', '100')]));
    draft([freeLine('1', '100')]);
    Invoice::query()->whereKey($late->id)->update(['due_date' => '2026-11-01']);
    Invoice::query()->whereKey($paid->id)->update(['paid_minor' => $paid->gross_minor]);
    $other = invCompany('domestic', 'DE', null);
    draft([freeLine('1', '100')], $other);

    $counts = fn (string $query = ''): array => $this->actingAs($this->controller)->get("/invoices{$query}")->inertiaProps('counts');

    expect($counts())->toEqual(['all' => 5, 'draft' => 2, 'open' => 2, 'overdue' => 1, 'paid' => 1]);
    // The tab chosen does not change the numbers of the others; the other filters do.
    expect($counts('?status=paid'))->toEqual(['all' => 5, 'draft' => 2, 'open' => 2, 'overdue' => 1, 'paid' => 1]);
    expect($counts("?company_id={$other->id}"))->toEqual(['all' => 1, 'draft' => 1, 'open' => 0, 'overdue' => 0, 'paid' => 0]);
});

it('offers the dialog of a new invoice at once for who may write invoices (S-1742)', function () {
    $this->actingAs($this->controller)->get('/invoices?new=1')->assertInertia(fn (AssertableInertia $p) => $p->where('newDialog', true));
    $this->actingAs($this->controller)->get('/invoices')->assertInertia(fn (AssertableInertia $p) => $p->where('newDialog', false));
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['invoices.create']);
    app()->forgetScopedInstances();
    $this->actingAs($this->controller)->get('/invoices?new=1')->assertInertia(fn (AssertableInertia $p) => $p->where('newDialog', false));
});

it('says on a draft from time that its contract has a recurring invoice (S-1722)', function () {
    [$project, $employee] = billedProject();
    $contract = Contract::query()->create(['project_id' => $project->id, 'number' => 'R-9', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    TimeEntry::query()->where('project_id', $project->id)->update(['contract_id' => $contract->id]);
    RecurringInvoice::query()->create(['company_id' => $this->company->id, 'contract_id' => $contract->id, 'title' => 'R-9', 'starts_on' => '2026-10-01', 'months' => 1, 'in_advance' => false, 'currency' => 'EUR', 'lines' => [freeLine('1', '500')], 'periods_done' => 0, 'created_by' => $this->controller->id]);

    $this->actingAs($this->controller)->post('/invoices/from-time', ['project_id' => $project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31'])->assertSessionHasNoErrors();
    // The kind of the contract was corrected after the draft.
    $contract->update(['contract_type' => 'retainer']);
    $draft = Invoice::query()->where('status', 'draft')->sole();
    $warnings = $this->get("/invoices/{$draft->id}")->inertiaProps('invoice.warnings');

    expect($warnings)->toContain(__('invoices:warning.recurring_contract', ['number' => 'R-9'], 'en'));
    RecurringInvoice::query()->delete();
    expect($this->get("/invoices/{$draft->id}")->inertiaProps('invoice.warnings'))->not->toContain(__('invoices:warning.recurring_contract', ['number' => 'R-9'], 'en'));
});

it('leaves hours of an agreed price out of a draft from time and says how many (S-1920)', function () {
    [$project] = billedProject();
    $contract = Contract::query()->create(['project_id' => $project->id, 'number' => 'F-1', 'contract_type' => 'fixed_price', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    TimeEntry::query()->whereDate('work_date', '2026-10-05')->update(['contract_id' => $contract->id]);
    $draft = app(Invoices::class)->draftFromTime($project->id, '2026-10-01', '2026-10-31', $this->controller);
    $agreed = TimeEntry::query()->where('contract_id', $contract->id)->sole();
    expect($draft->lines()->sum('minutes'))->toEqual(40)->and(InvoiceTime::query()->where('time_entry_id', $agreed->id)->exists())->toBeFalse()
        ->and($this->actingAs($this->controller)->get("/invoices/{$draft->id}")->inertiaProps('invoice.warnings'))->toContain(__('invoices:warning.agreed_time', ['hours' => '0:20'], 'en'));
    // Nothing else is left: it says why instead of an empty draft.
    expect(fn () => app(Invoices::class)->draftFromTime($project->id, '2026-10-05', '2026-10-05', $this->controller))->toThrow(ValidationException::class, '0:20');
});

it('warns when a draft already holds hours of an agreed price (S-1920)', function () {
    [$project] = billedProject();
    $contract = Contract::query()->create(['project_id' => $project->id, 'number' => 'T-1', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    TimeEntry::query()->whereDate('work_date', '2026-10-05')->update(['contract_id' => $contract->id]);
    $draft = app(Invoices::class)->draftFromTime($project->id, '2026-10-01', '2026-10-31', $this->controller);
    $warnings = fn (): array => $this->actingAs($this->controller)->get("/invoices/{$draft->id}")->inertiaProps('invoice.warnings');
    $text = __('invoices:warning.agreed_time_held', ['hours' => '0:20'], 'en');
    expect($warnings())->not->toContain($text);

    // The contract is corrected after the draft, or the draft is from a version that did not ask.
    $contract->update(['contract_type' => 'fixed_price']);
    expect($warnings())->toContain($text)->not->toContain(__('invoices:warning.agreed_time', ['hours' => '0:20'], 'en'));
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    app('auth')->forgetGuards();
    $secret = app(ApiTokens::class)->create($this->controller, 'r', ['invoices:read'], 30)['secret'];
    expect($this->withToken($secret)->getJson("/api/v1/invoices/{$draft->id}/preview")->assertOk()->json('warnings'))->toContain('agreed_time_held');
});

it('refuses a draft from a report with hours of an agreed price, and drafts the one of the hourly contract (S-1920)', function () {
    Storage::fake('local');
    [$project, $fixed, $hourly] = reportProject();
    foreach ([['F-1', 'fixed_price', $fixed], ['T-1', 'time_and_material', $hourly]] as [$number, $type, $package]) {
        $package->update(['contract_id' => Contract::query()->create(['project_id' => $project->id, 'number' => $number, 'contract_type' => $type, 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0])->id]);
    }
    $person = reportPerson($project, 'Consultant', '100');
    foreach ([[$fixed, '2026-10-05'], [$fixed, '2026-10-06'], [$hourly, '2026-10-07']] as [$package, $date]) {
        reportBook($person, $package->refresh(), $date, 600);
    }
    $report = approvedReport($project);
    $reason = __('invoices:errors.report_agreed', ['hours' => '20:00', 'contracts' => 'F-1'], 'en');

    fromReport($report)->assertSessionHasErrors(['report_id' => $reason]);
    expect(Invoice::query()->exists())->toBeFalse()->and($reason)->toContain('F-1')->toContain('20:00');

    $this->actingAs($this->controller)->post('/service-reports', ['project_id' => $project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31', 'with_amounts' => true, 'scope' => 'contract', 'scope_id' => $hourly->contract_id])->assertSessionHasNoErrors();
    $only = ServiceReport::query()->where('scope', 'contract')->sole();
    $this->post("/service-reports/{$only->id}/approve")->assertSessionHasNoErrors();
    fromReport($only->refresh())->assertSessionHasNoErrors();
    expect(Invoice::query()->sole()->net_minor)->toBe(100_000);

    // The same reason over the API.
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    app('auth')->forgetGuards();
    $secret = app(ApiTokens::class)->create($this->controller, 'w', ['invoices:write'], 30)['secret'];
    $this->withToken($secret)->postJson('/api/v1/invoices/from-report', ['report_id' => $report->id])->assertUnprocessable()->assertJsonPath('errors.report_id.0', $reason);
});

it('warns when corrected hours are taken off an invoice that has a credit note already (S-1920)', function () {
    [$project] = billedProject();
    $entry = TimeEntry::query()->orderBy('work_date')->firstOrFail();
    $issued = app(Invoices::class)->draftFromTime($project->id, '2026-10-01', '2026-10-31', $this->controller);
    $issued = app(Invoices::class)->finalizeUnseen($issued, $this->controller);
    app(Timesheets::class)->correct($this->controller, $entry, 10, 'Too much');
    $next = fn (): array => app(Invoices::class)->preview(app(Invoices::class)->draftFromTime($project->id, '2026-10-01', '2026-10-31', $this->controller))['warnings'];
    expect($next())->not->toContain('correction_credited');
    app(Invoices::class)->discard(Invoice::query()->where('status', 'draft')->sole(), $this->controller);
    app(Invoices::class)->credit($issued->refresh(), [1 => 1_667], 'Ten minutes less', $this->controller);
    expect($next())->toContain('correction_credited');
});

it('issues nothing for a seller in Bosnia and Herzegovina without the fiscal receipt number (accountant, 22.12.2026)', function () {
    $this->tenant->update(['country_code' => 'BA']);
    sellerData(['vat_id' => '123456789012', 'tax_number' => null]);
    $draft = draft([freeLine('40', '100')], invCompany('eu_business', 'DE', 'DE123456789'));
    $preview = app(Invoices::class)->preview($draft);

    expect($preview['problems'])->toBe(['fiscal_number_missing'])->and($preview['warnings'])->not->toContain('fiscal_number_missing');
    $this->actingAs($this->controller)->post("/invoices/{$draft->id}/finalize", ['seen' => (string) $preview['seen']])->assertSessionHasErrors('invoice');
    expect($draft->refresh()->number)->toBeNull();

    $this->put("/invoices/{$draft->id}/fiscal-reference", ['fiscal_reference' => 'BF-TEST-1'])->assertSessionHasNoErrors();
    $issued = issue($draft->refresh());
    expect($issued->number)->toBe('INV-2026-0001')->and($issued->content()['fiscal_reference'])->toBe('BF-TEST-1');

    // In English and Bosnian; the German wording belongs on a German document only.
    $notices = implode("\n", $issued->content()['notices']);
    expect($notices)->toContain('Reverse charge')->toContain('Prijenos porezne obaveze')->not->toContain('Steuerschuldnerschaft');
});

it('prints the legal note as the company worded it for its tax case and language, and leaves issued invoices alone (S-1715)', function () {
    $this->tenant->update(['country_code' => 'BA']);
    sellerData(['vat_id' => '123456789012', 'tax_number' => null]);
    $customer = fn (): Company => invCompany('eu_business', 'AT', 'ATU12345678');
    $before = issue(draft([freeLine('1', '100')], $customer()));

    app(StringEditor::class)->save('en', 'invoices:legal_notice.reverse_charge', 'Reverse charge, worded by the company.', $this->controller);
    app()->forgetScopedInstances();
    $after = issue(draft([freeLine('1', '100')], $customer()));

    expect($after->content()['notices'])->toContain('Reverse charge, worded by the company.')
        ->and($before->refresh()->content()['notices'])->not->toContain('Reverse charge, worded by the company.')
        ->and(AuditEntry::query()->where('action', 'strings.overridden')->count())->toBe(1);
});

it('says on the dashboard how much is open and how much of it is overdue, per currency (S-1742)', function () {
    $late = issue(draft([freeLine('1', '100')]));
    issue(draft([freeLine('1', '50')]));
    Invoice::query()->whereKey($late->id)->update(['due_date' => '2026-11-01', 'paid_minor' => 1900]);
    $cards = collect($this->actingAs($this->controller)->get('/dashboard')->inertiaProps('cards'))->keyBy('label');
    $money = fn (int $minor): string => app(Formats::class)->for($this->controller)->money($minor, 'EUR');

    expect($cards['invoices:dashboard.open']['value'])->toBe('2')->and($cards['invoices:dashboard.open']['detail'])->toBe($money(15950))
        ->and($cards['invoices:dashboard.overdue']['value'])->toBe('1')->and($cards['invoices:dashboard.overdue']['detail'])->toBe($money(10000));
});

it('offers to send from the list: the page of an issued invoice opens its mail dialog at once (S-1742)', function () {
    $issued = issue(draft([freeLine('1', '1')]));
    $draft = draft([freeLine('1', '1')]);
    $this->actingAs($this->controller)->get('/invoices')->assertInertia(fn (AssertableInertia $p) => $p->where('canSend', true));
    $this->get("/invoices/{$issued->id}?send=1")->assertInertia(fn (AssertableInertia $p) => $p->where('sendDialog', true));
    $this->get("/invoices/{$issued->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('sendDialog', false));
    $this->get("/invoices/{$draft->id}?send=1")->assertInertia(fn (AssertableInertia $p) => $p->where('sendDialog', false));
    // A cancelled invoice is sent from its page, so the list may ask for it too.
    $cancelled = issue(draft([freeLine('1', '1')]));
    app(Invoices::class)->cancel($cancelled, $this->controller);
    $this->get("/invoices/{$cancelled->id}?send=1")->assertInertia(fn (AssertableInertia $p) => $p->where('sendDialog', true));

    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['invoices.finalize']);
    app()->forgetScopedInstances();
    $this->get('/invoices')->assertInertia(fn (AssertableInertia $p) => $p->where('canSend', false));
    $this->get("/invoices/{$issued->id}?send=1")->assertInertia(fn (AssertableInertia $p) => $p->where('sendDialog', false));
});

it('prints the company data in a fixed footer of every page, in every design', function (?string $design) {
    sellerData(['design' => $design]);
    [$html] = designHtml(issue(draft([freeLine('1', '100')])));

    expect(preg_match('/<htmlpagefooter name="company">(.*?)<\/htmlpagefooter>/s', $html, $found))->toBe(1);
    $footer = preg_replace('/\s+/', ' ', strip_tags($found[1]));
    expect($footer)->toContain('Synthetic Seller GmbH')->toContain('99/999/99999')->toContain('DE999999999')->toContain('Test Bank')->toContain('DE89 3704 0044 0532 0130 00')->toContain('{PAGENO} / {nbpg}');
    // Set for every page, and once: not repeated in the text that flows.
    expect($html)->toContain('<sethtmlpagefooter name="company" value="on" show-this-page="1" />')
        ->and(substr_count($html, 'DE89 3704 0044 0532 0130 00'))->toBe(1);
})->with(['classic' => [null], 'modern' => ['modern'], 'business' => ['business'], 'custom' => ['custom']]);

function chooseQr(string $choice): void
{
    $design = InvoiceDesign::current();
    $design->options = [...$design->options, 'payment_qr' => $choice];
    $design->save();
}

it('builds the payment code of an invoice in euros for an account in the euro payment area (S-1745)', function () {
    $content = ['kind' => 'invoice', 'currency' => 'EUR', 'gross_minor' => 123405, 'number' => 'INV-2026-0007', 'seller' => ['name' => 'Synthetic Seller GmbH', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX']];

    expect(PaymentQr::payload($content))->toBe("BCD\n002\n1\nSCT\nTESTDEXX\nSynthetic Seller GmbH\nDE89370400440532013000\nEUR1234.05\n\n\nINV-2026-0007");
});

it('builds no payment code where it would not work (S-1745)', function (array $change) {
    $content = array_replace_recursive(['kind' => 'invoice', 'currency' => 'EUR', 'gross_minor' => 100, 'number' => 'INV-1', 'seller' => ['name' => 'Synthetic Seller GmbH', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => '']], $change);

    expect(PaymentQr::payload($content))->toBeNull();
})->with([
    'another currency' => [['currency' => 'BAM']],
    'a credit note' => [['kind' => 'credit_note']],
    'a cancellation' => [['kind' => 'cancellation']],
    'nothing to pay' => [['gross_minor' => 0]],
    'no account' => [['seller' => ['iban' => '']]],
    'a wrong account number' => [['seller' => ['iban' => 'DE00 3704 0044 0532 0130 00']]],
    'an account outside the euro payment area' => [['seller' => ['iban' => 'BA39 1290 0794 0102 8494']]],
    'no bank code outside the European Economic Area' => [['seller' => ['iban' => 'GB82 WEST 1234 5698 7654 32', 'bic' => '']]],
]);

it('prints a payment code only when the company chose one (S-1745)', function () {
    sellerData();
    expect(designHtml(issue(draft([freeLine('1', '100')])))[0])->not->toContain('class="payment-qr"');

    chooseQr('generated');
    $invoice = issue(draft([freeLine('1', '100')]));
    expect($invoice->content()['design']['payment_qr'])->toBe('generated')
        ->and(designHtml($invoice)[0])->toContain('class="payment-qr"')->toContain('data:image/svg+xml;base64,');
});

it('writes the payment code without the character set mark that some banking apps cannot read (S-1745)', function () {
    $content = ['kind' => 'invoice', 'currency' => 'EUR', 'gross_minor' => 100, 'number' => 'INV-1', 'seller' => ['name' => 'Synthetic Seller GmbH', 'iban' => 'DE89 3704 0044 0532 0130 00']];
    $plain = (new ImageRenderer(new RendererStyle(300, 4), new SvgImageBackEnd))->render(Encoder::encode((string) PaymentQr::payload($content), ErrorCorrectionLevel::M(), 'UTF-8', null, false));

    expect(PaymentQr::image($content, ['payment_qr' => 'generated']))->toBe('data:image/svg+xml;base64,'.base64_encode($plain));
});

it('prints no payable code on a sample or a draft (S-1745)', function () {
    sellerData();
    chooseQr('generated');
    $content = issue(draft([freeLine('1', '100')]))->content();

    expect(PaymentQr::image($content, ['payment_qr' => 'generated'], payable: false))->not->toBe(PaymentQr::image($content, ['payment_qr' => 'generated']))->toStartWith('data:image/svg+xml;base64,');
});

it('shows in the sample only the saved payment code, never one named in the address (S-1745)', function () {
    Storage::fake('local');
    sellerData();
    $foreign = app(FileStore::class)->store(UploadedFile::fake()->image('foreign.png', 100, 100), 'payment_qr', invUser('admin'));
    $data = null;
    View::composer('invoices::invoice', function ($view) use (&$data): void {
        $data = $view->getData();
    });
    app(InvoicePdf::class)->sample('en', ['payment_qr' => 'own', 'payment_qr_file' => $foreign->id]);

    expect($data['qr'])->toBeNull();
});

it('warns before the issue when the own payment code has no picture (S-1745)', function () {
    sellerData();
    chooseQr('own');

    expect(app(Invoices::class)->preview(draft([freeLine('1', '100')]))['warnings'])->toContain('payment_qr_missing');
});

it('prints the uploaded payment code and keeps it with issued invoices (S-1745)', function () {
    Storage::fake('local');
    sellerData();
    $admin = invUser('admin');
    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);

    $this->post('/invoices/design/qr', ['image' => UploadedFile::fake()->image('qr.png', 200, 200)])->assertRedirect()->assertSessionHasNoErrors();
    chooseQr('own');
    $invoice = issue(draft([freeLine('1', '100')]));
    $printed = designHtml($invoice)[0];
    expect($printed)->toContain('class="payment-qr"')->toContain('data:image/png;base64,');

    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
        ->post('/invoices/design/qr', ['image' => UploadedFile::fake()->image('new.png', 300, 300)])->assertRedirect();
    expect(designHtml($invoice->refresh())[0])->toBe($printed)
        ->and(AuditEntry::query()->where('action', 'invoices.payment_qr_changed')->count())->toBe(2);

    // Removed: new invoices have no code, the issued one keeps it.
    $this->delete('/invoices/design/qr')->assertRedirect();
    expect(designHtml(issue(draft([freeLine('1', '100')])))[0])->not->toContain('class="payment-qr"')
        ->and(designHtml($invoice->refresh())[0])->toBe($printed);
});

it('uses the own payment code as soon as its picture is uploaded (S-1745)', function () {
    Storage::fake('local');
    sellerData();
    $this->actingAs(invUser('admin'))->withSession(['auth.password_confirmed_at' => time()])
        ->post('/invoices/design/qr', ['image' => UploadedFile::fake()->image('qr.png', 200, 200)])->assertRedirect();

    expect(InvoiceDesign::current()->options['payment_qr'] ?? null)->toBe('own');
});

it('takes no payment code from a user without the settings right, and nothing that is no picture (S-1745)', function () {
    Storage::fake('local');
    sellerData();
    $this->actingAs(invUser('employee'))->withSession(['auth.password_confirmed_at' => time()])
        ->post('/invoices/design/qr', ['image' => UploadedFile::fake()->image('qr.png')])->assertForbidden();
    $this->actingAs(invUser('admin'))->withSession(['auth.password_confirmed_at' => time()])
        ->post('/invoices/design/qr', ['image' => UploadedFile::fake()->createWithContent('qr.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>')])
        ->assertSessionHasErrors('image');
    expect(StoredFile::query()->where('context', 'payment_qr')->count())->toBe(0);
});

/*
 * S-1704: the history of the design. Every save that changes the look keeps the
 * one before; the own fields and the uploaded payment code are not part of it.
 */

/** @return array<int, array<string, mixed>> the history as the page lists it, newest first */
function designVersions(): array
{
    return test()->actingAs(invUser('admin'))->withSession(['auth.password_confirmed_at' => time()])
        ->get('/invoices/design')->assertOk()->inertiaProps('design.versions');
}

it('keeps the design before each save that changes the look, with who and when (S-1704)', function () {
    $this->travelTo('2026-11-02 09:00:00');
    saveDesign(['intro' => 'First words']);
    saveDesign(['intro' => 'Second words']);
    // Only the own fields: the look stays, so no version.
    saveDesign(['intro' => 'Second words', 'fields' => []]);

    $versions = designVersions();
    expect($versions)->toHaveCount(2)
        ->and($versions[0]['options'])->toMatchArray(['layout' => 'custom', 'color' => '#aa3300', 'intro' => 'First words'])
        ->and($versions[0]['options'])->not->toHaveKeys(['fields', 'payment_qr_file'])
        ->and($versions[0]['by'])->not->toBeEmpty()
        ->and($versions[0]['replaced_at'])->toStartWith('2026-11-02T09:00:00')
        // Before the first save it was the delivered design.
        ->and($versions[1]['options'])->toBe(['layout' => 'classic']);
});

it('restores the default and a version, keeping the own fields, the payment code and issued invoices (S-1704)', function () {
    Storage::fake('local');
    $admin = invUser('admin');
    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
        ->post('/invoices/design/qr', ['image' => UploadedFile::fake()->image('code.png', 64, 64)])->assertSessionHasNoErrors();
    $file = InvoiceDesign::current()->options['payment_qr_file'];
    // The upload chose the own code: a change of the look like any other.
    expect(designVersions()[0]['options'])->toBe(['layout' => 'classic']);

    saveDesign(['payment_qr' => 'own']);
    $invoice = issue(draft([freeLine('1', '100')]));
    $sealed = $invoice->content();
    $fields = InvoiceDesign::current()->fieldList();

    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
        ->post('/invoices/design/default')->assertRedirect('/invoices/design');
    app()->forgetScopedInstances();
    expect(InvoiceDesign::current()->options)->toBe(['payment_qr_file' => $file])
        ->and(app(Settings::class)->get('invoices.design'))->toBeNull()
        ->and(InvoiceDesign::current()->fieldList())->toBe($fields)
        ->and(PaymentQr::own($file))->not->toBeNull();

    // The design of before the default is in the history and comes back.
    $version = designVersions()[0];
    expect($version['options'])->toMatchArray(['layout' => 'custom', 'intro' => 'Thank you for the order.', 'payment_qr' => 'own']);
    $this->post("/invoices/design/versions/{$version['id']}/restore")->assertRedirect('/invoices/design');
    app()->forgetScopedInstances();
    expect(InvoiceDesign::current()->options)->toMatchArray(['intro' => 'Thank you for the order.', 'payment_qr' => 'own', 'payment_qr_file' => $file, 'color' => '#aa3300'])
        ->and(app(Settings::class)->get('invoices.design'))->toBe('custom')
        ->and(InvoiceDesign::current()->fieldList())->toBe($fields)
        ->and(designVersions()[0]['options'])->toBe(['layout' => 'classic'])
        ->and($invoice->refresh()->content())->toBe($sealed)
        ->and(AuditEntry::query()->where('action', 'invoices.design_changed')->get()->last()->getAttributes())->toBeArray()
        ->and(json_encode(AuditEntry::query()->where('action', 'invoices.design_changed')->get()->last()->getAttributes()))->toContain('restored')->toContain($version['id']);
});

it('lets only an administrator with a fresh password restore a design (S-1704)', function () {
    saveDesign();
    $version = designVersions()[0]['id'];
    $options = InvoiceDesign::current()->options;

    foreach (['/invoices/design/default', "/invoices/design/versions/{$version}/restore"] as $address) {
        $this->actingAs($this->controller)->withSession(['auth.password_confirmed_at' => time()])->post($address)->assertForbidden();
        $this->actingAs(invUser('admin'))->withSession(['auth.password_confirmed_at' => 0])->post($address)->assertRedirect(route('password.confirm'));
    }
    $this->withSession(['auth.password_confirmed_at' => time()])->post('/invoices/design/versions/'.strtolower((string) Str::ulid()).'/restore')->assertNotFound();
    expect(InvoiceDesign::current()->options)->toBe($options);
});

it('serves the history and restores over the API (S-1704)', function () {
    $admin = invUser('admin');
    app(RoleManager::class)->grant(Role::query()->where('key', 'admin')->firstOrFail(), ['core.api_tokens.manage']);
    $token = app(ApiTokens::class)->create($admin, 't', ['invoices:read', 'invoices:write', 'core:admin'], 30)['secret'];
    $writer = app(ApiTokens::class)->create($admin, 't', ['invoices:read', 'invoices:write'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($writer)->postJson('/api/v1/invoices/design/default')->assertForbidden();
    app('auth')->forgetGuards();

    $this->withToken($token)->putJson('/api/v1/invoices/design', designInput())->assertOk()->assertJsonCount(1, 'versions');
    $version = $this->postJson('/api/v1/invoices/design/default')->assertOk()->assertJsonPath('layout', 'classic')->assertJsonPath('intro', null)->assertJsonCount(2, 'versions')->json('versions.0.id');
    $this->postJson("/api/v1/invoices/design/versions/{$version}/restore")->assertOk()->assertJsonPath('layout', 'custom')->assertJsonPath('intro', 'Thank you for the order.');
    $this->post('/api/v1/invoices/design/sample', ['layout' => 'modern', 'columns' => ['description']])->assertOk()->assertHeader('Content-Type', 'application/pdf');
});

it('gives quotes and service reports the look of invoices until they are given their own (S-1704)', function () {
    saveDesign(['layout' => 'classic', 'logo_size' => 'small', 'header_line' => 'Family firm']);
    $basis = fn (): DocumentBasis => app(DocumentBasis::class);
    expect($basis()->design('quotes'))->toEqual($basis()->design())->and($basis()->colors('reports'))->toEqual($basis()->colors());

    $invoices = InvoiceDesign::current()->options;
    saveDesign(['document' => 'quotes', 'same' => false, 'color' => '#112233', 'font' => 'condensed', 'size' => 'small', 'logo_position' => 'center', 'logo_size' => null]);
    // The own look replaces the five choices; the header line stays the one of invoices. The logo position needs no layout.
    expect($basis()->design('quotes'))->toEqual(['font' => 'dejavusanscondensed', 'size' => 8, 'logo_position' => 'center', 'header_line' => 'Family firm'])
        ->and($basis()->colors('quotes')['accent'])->toBe('#112233')
        ->and($basis()->design('reports'))->toEqual($basis()->design())
        ->and($basis()->colors()['accent'])->toBe('#aa3300')
        ->and(InvoiceDesign::current()->options)->toEqual($invoices);
    $props = $this->get('/invoices/design')->assertOk()->inertiaProps('design');
    expect($props['documents']['quotes'])->toMatchArray(['same' => false, 'color' => '#112233', 'logo_size' => null])
        ->and($props['documents']['reports']['same'])->toBeTrue()
        ->and($props['versions'][0]['document'])->toBe('quotes')
        ->and($props['versions'][0]['options'])->toBe(['same' => true])
        ->and($props['versions'][1]['document'])->toBe('invoices');
    $audit = AuditEntry::query()->where('action', 'invoices.design_changed')->get()->last();
    expect(json_encode($audit->getAttributes()))->toContain('quotes')->toContain('#112233');

    // Saving invoices leaves the own look; the same save twice makes no version.
    saveDesign(['intro' => 'Other words']);
    saveDesign(['document' => 'quotes', 'same' => false, 'color' => '#112233', 'font' => 'condensed', 'size' => 'small', 'logo_position' => 'center', 'logo_size' => null]);
    expect($basis()->colors('quotes')['accent'])->toBe('#112233')->and(designVersions())->toHaveCount(3);

    // An own look of nothing but defaults is still an own look.
    saveDesign(['document' => 'reports', 'same' => false, 'color' => null, 'font' => null, 'size' => null, 'logo_position' => null, 'logo_size' => null]);
    expect($basis()->design('reports'))->not->toHaveKeys(['font', 'size', 'logo_position']);
});

it('restores the look of one document type and leaves the others (S-1704)', function () {
    saveDesign();
    saveDesign(['document' => 'quotes', 'same' => false, 'font' => 'condensed']);
    saveDesign(['document' => 'quotes', 'same' => true]);
    $invoices = InvoiceDesign::current()->options;
    $version = designVersions()[0];
    expect($version['document'])->toBe('quotes')->and($version['options'])->toMatchArray(['same' => false, 'font' => 'condensed']);

    $this->post("/invoices/design/versions/{$version['id']}/restore")->assertRedirect('/invoices/design');
    app()->forgetScopedInstances();
    expect(app(DocumentBasis::class)->design('quotes')['font'])->toBe('dejavusanscondensed')
        ->and(InvoiceDesign::current()->options)->toEqual($invoices);

    // The default of quotes is the look of invoices; the design of invoices stays.
    $this->post('/invoices/design/default', ['document' => 'quotes'])->assertRedirect('/invoices/design');
    app()->forgetScopedInstances();
    expect(app(DocumentBasis::class)->design('quotes'))->toEqual(app(DocumentBasis::class)->design())
        ->and(InvoiceDesign::current()->options)->toEqual($invoices)
        ->and(app(Settings::class)->get('invoices.design'))->toBe('custom')
        ->and(designVersions()[0]['document'])->toBe('quotes');
});

it('checks the own look of a document like the design of invoices (S-1704)', function () {
    $this->actingAs($this->controller)->withSession(['auth.password_confirmed_at' => time()])
        ->put('/invoices/design', ['document' => 'quotes', 'same' => true])->assertForbidden();
    $this->actingAs(invUser('admin'))->withSession(['auth.password_confirmed_at' => time()])
        ->put('/invoices/design', ['document' => 'letters', 'same' => true])->assertSessionHasErrors('document');
    $this->put('/invoices/design', ['document' => 'quotes', 'same' => false, 'color' => 'red', 'font' => 'comic'])->assertSessionHasErrors(['color', 'font']);
    $this->put('/invoices/design', ['document' => 'quotes'])->assertSessionHasErrors('same');
});

it('shows the sample of posted choices, stores nothing and puts nothing to pay into its code (S-1704)', function () {
    $data = null;
    View::composer('invoices::invoice', function ($view) use (&$data): void {
        $data = $view->getData();
    });

    $this->actingAs(invUser('admin'))->postJson('/invoices/design-sample', ['layout' => 'custom', 'color' => null, 'intro' => 'Pay elsewhere', 'payment_qr' => 'generated', 'columns' => ['net']])
        ->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $sample = view('invoices::invoice', $data)->render();
    expect($data['layout'])->toBe('custom')->and($sample)->toContain('Pay elsewhere')
        ->and($data['qr'])->toBe(PaymentQr::image($data['i'], $data['design'], payable: false))
        ->and(InvoiceDesign::query()->count())->toBe(0)
        ->and(Invoice::query()->count())->toBe(0)
        ->and(AuditEntry::query()->where('action', 'like', 'invoices.%')->count())->toBe(0);

    $this->actingAs($this->controller)->postJson('/invoices/design-sample', ['layout' => 'custom'])->assertForbidden();
});

// The PDF library fills words in braces inside a page footer, so none of the company data may bring its own.
it('keeps braces of the company data out of the page footer (S-1744)', function () {
    sellerData(['legal_name' => 'Synthetic {DATE j} GmbH']);
    [$html] = designHtml(issue(draft([freeLine('1', '100')])));
    preg_match('/<htmlpagefooter name="company">(.*?)<\/htmlpagefooter>/s', $html, $found);

    expect($found[1])->not->toContain('{DATE')->toContain('Synthetic DATE j GmbH');
});

// The picture decides where customers send money, as the bank details do (S-1712, S-1745).
it('asks again before the own payment code is replaced, even inside the open period', function () {
    Storage::fake('local');
    sellerData();
    $this->answersConfirmations = false;
    $this->actingAs(invUser('admin'))->withSession(['auth.password_confirmed_at' => time()])
        ->post('/invoices/design/qr', ['image' => UploadedFile::fake()->image('qr.png', 200, 200)]);

    expect(StoredFile::query()->where('context', 'payment_qr')->count())->toBe(0);
});

// A preview runs beside a save: it must not use up the message the save left for the next page (S-1703).
it('keeps the messages of a save for the page while a preview runs in between', function () {
    sellerData();
    $this->actingAs(invUser('admin'))->withSession([
        'auth.password_confirmed_at' => time(),
        'kept' => 'the refusal', '_flash' => ['old' => ['kept'], 'new' => []],
    ])->post('/invoices/design-sample', ['layout' => 'classic'])->assertOk();

    expect(session('kept'))->toBe('the refusal');
});

it('offers the numbering formats and the design of a draft only to who may change them (S-1742)', function () {
    $invoice = draft([freeLine('1', '100')]);

    $may = fn (User $user): mixed => $this->actingAs($user)->get("/invoices/{$invoice->id}")->assertOk()->inertiaProps()['can']['design'];

    expect($may(invUser('admin')))->toBeTrue()->and($may($this->controller))->toBeFalse();
});

/* S-1742 item 9: the term of payment of a draft, in days from the day of issue. */

it('takes the payment term of the draft, else the one of the client', function (?int $days, string $due, int $printed) {
    $this->company->update(['payment_days' => 30]);
    // The days are printed with the way to pay, where the seller says one.
    sellerData(['remittance' => 'Name the number of the invoice.']);
    $draft = draft([freeLine('1', '1')]);
    expect($draft->payment_days)->toBeNull();
    $draft->update(['payment_days' => $days]);

    $invoice = issue($draft);
    expect([$invoice->issue_date?->toDateString(), $invoice->due_date?->toDateString()])->toBe(['2026-11-05', $due])
        ->and($invoice->content()['payment']['days'])->toBe($printed);
})->with([
    'of the client' => [null, '2026-12-05', 30],
    'of the draft' => [7, '2026-11-12', 7],
    'due on the day of issue' => [0, '2026-11-05', 0],
]);

it('counts the term in calendar days from the day of issue in the time zone of the company', function (string $zone, string $previewed, string $issued, string $due) {
    $this->tenant->update(['timezone' => $zone]);
    $this->company->update(['payment_days' => 30]);
    $this->travelTo($previewed);
    $draft = draft([freeLine('1', '1')]);
    $draft->update(['payment_days' => 14]);
    $seen = (string) app(Invoices::class)->preview($draft)['seen'];
    $this->travelTo($issued);

    expect(app(Invoices::class)->finalize($draft, $this->controller, $seen)->due_date?->toDateString())->toBe($due);
})->with([
    'issued days after the preview' => ['Europe/Berlin', '2026-12-23 10:00', '2026-12-28 10:00', '2027-01-11'],
    'over a leap day' => ['Europe/Berlin', '2028-02-20 10:00', '2028-02-20 10:00', '2028-03-05'],
    'already the next day there' => ['Europe/Sarajevo', '2026-12-23 23:30', '2026-12-23 23:30', '2027-01-07'],
]);

it('saves the payment term of a draft, shows it to the editor and copies it', function () {
    $draft = draft([freeLine('1', '1')]);
    $this->actingAs($this->controller)->put("/invoices/{$draft->id}/references", ['payment_days' => 7])->assertSessionHasNoErrors();
    $this->put("/invoices/{$draft->id}/references", ['po_number' => 'PO-1'])->assertSessionHasNoErrors();
    expect($draft->refresh()->payment_days)->toBe(7);
    $this->get("/invoices/{$draft->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('invoice.payment_days', 7)->where('invoice.client_payment_days', 14));
    expect(app(Invoices::class)->copy($draft, $this->controller)->payment_days)->toBe(7);

    $this->put("/invoices/{$draft->id}/references", ['payment_days' => null])->assertSessionHasNoErrors();
    expect($draft->refresh()->payment_days)->toBeNull();
});

it('refuses a payment term outside 0 to 365 days', function (int|string $days) {
    $draft = draft([freeLine('1', '1')]);
    $this->actingAs($this->controller)->put("/invoices/{$draft->id}/references", ['payment_days' => $days])->assertSessionHasErrors('payment_days');
    expect($draft->refresh()->payment_days)->toBeNull();
})->with([-1, 366, '7.5']);

it('refuses to issue after the term changed and never changes an issued invoice', function () {
    $draft = draft([freeLine('1', '1')]);
    $seen = (string) app(Invoices::class)->preview($draft)['seen'];
    $this->actingAs($this->controller)->put("/invoices/{$draft->id}/references", ['payment_days' => 7])->assertSessionHasNoErrors();
    expect(fn () => app(Invoices::class)->finalize($draft, $this->controller, $seen))->toThrow(ValidationException::class);

    $invoice = issue($draft->refresh());
    $this->put("/invoices/{$invoice->id}/references", ['payment_days' => 60])->assertSessionHasErrors();
    $this->company->update(['payment_days' => 60]);
    expect([$invoice->refresh()->payment_days, $invoice->due_date?->toDateString()])->toBe([7, '2026-11-12'])
        ->and(fn () => $invoice->update(['payment_days' => 60]))->toThrow(LogicException::class);

    $cancellation = app(Invoices::class)->cancel($invoice, $this->controller);
    expect($cancellation->due_date?->toDateString())->toBe($cancellation->issue_date?->toDateString());
});

it('takes a footer of up to four lines without empty ones, keeps each on every page and refuses a fifth (S-1704)', function () {
    saveDesign(['footer_line' => "One\r\n\r\n  Two \nThree\nFour\n", 'header_line' => null]);
    $invoice = issue(draft([freeLine('1', '100')]));
    expect($invoice->content()['design']['footer_line'])->toBe("One\nTwo\nThree\nFour");

    [$html] = designHtml($invoice);
    preg_match('/<htmlpagefooter name="company">(.*?)<\/htmlpagefooter>/s', $html, $footer);
    // Below the company data, which stay as they are.
    expect($footer[1])->toContain('One<br>Two<br>Three<br>Four')->toContain('DE999999999')
        ->and(strpos($footer[1], 'DE999999999'))->toBeLessThan(strpos($footer[1], 'One<br>'))
        ->and(docxPart(app(InvoiceDoc::class)->render($invoice), 'word/footer1.xml'))->not->toContain("One\nTwo")->toContain('>Four<');

    $this->put('/invoices/design', designInput(['footer_line' => "1\n2\n3\n4\n5", 'header_line' => "1\n2\n3\n4\n5"]))
        ->assertSessionHasErrors(['header_line', 'footer_line']);
});

it('gives quotes and reports their own header and footer text, and those of invoices while left empty (S-1704)', function () {
    saveDesign(['header_line' => 'Invoice head', 'footer_line' => 'Invoice foot']);
    $this->put('/invoices/design', ['document' => 'quotes', 'same' => false, 'header_line' => "Quote head\nsecond"])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    $basis = app(DocumentBasis::class);

    expect($basis->design('quotes'))->toMatchArray(['header_line' => "Quote head\nsecond", 'footer_line' => 'Invoice foot'])
        ->and($basis->design('reports'))->toMatchArray(['header_line' => 'Invoice head', 'footer_line' => 'Invoice foot'])
        ->and($basis->design())->toMatchArray(['header_line' => 'Invoice head', 'footer_line' => 'Invoice foot'])
        ->and(designVersions()[0])->toMatchArray(['document' => 'quotes', 'options' => ['same' => true]]);

    // Back to the look of invoices, and the own texts are in the history.
    $this->put('/invoices/design', ['document' => 'quotes', 'same' => true])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    expect(app(DocumentBasis::class)->design('quotes'))->toMatchArray(['header_line' => 'Invoice head'])
        ->and(designVersions()[0]['options'])->toMatchArray(['same' => false, 'header_line' => "Quote head\nsecond"]);

    $this->put('/invoices/design', ['document' => 'reports', 'same' => false, 'footer_line' => "1\n2\n3\n4\n5"])->assertSessionHasErrors(['footer_line']);
});

it('keeps a version of the look when the layout changes on the general settings page, once (S-1704)', function () {
    $values = app(Settings::class)->values('invoices');
    $this->actingAs(invUser('admin'))->withSession(['auth.password_confirmed_at' => time()])
        ->put('/admin/settings/invoices', [...$values, 'design' => 'modern'])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();

    $versions = designVersions();
    expect($versions)->toHaveCount(1)->and($versions[0]['options'])->toBe(['layout' => 'classic']);

    // Nothing to keep while the layout stays, and the design page keeps its own version only.
    $this->put('/admin/settings/invoices', [...app(Settings::class)->values('invoices')])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    expect(designVersions())->toHaveCount(1);
    saveDesign(['layout' => 'custom']);
    expect(designVersions())->toHaveCount(2);
});
