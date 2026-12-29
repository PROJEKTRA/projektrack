<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Invoices\Contracts\InvoiceDrafts;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceDoc;
use Modules\Invoices\Domain\InvoiceLine;
use Modules\Invoices\Domain\InvoicePdf;
use Modules\Invoices\Domain\Invoices;
use Modules\Invoices\Domain\InvoiceTime;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Rates\Domain\ExchangeRate;
use Modules\Rates\Domain\Rates;
use Modules\Timesheets\Domain\Timesheets;

/*
 * Copy an invoice as a template, correct an issued one by its cancellation and
 * a new draft, and change the currency of a draft at the exchange rate of the
 * day. Helpers carry their own names, so this file runs next to the others.
 */

beforeEach(function () {
    $this->travelTo('2026-11-05 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('service_reports');
    app(TenantModules::class)->enable('invoices');
    $this->controller = cpUser('controller');
    $this->withSession(['auth.password_confirmed_at' => time()]);
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], cpUser('admin'));
    app()->forgetScopedInstances();
    $this->company = cpCompany();
});

function cpUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

function cpCompany(string $currency = 'EUR'): Company
{
    return app(Companies::class)->create([
        'company' => ['name' => 'Customer DE', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => $currency, 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '1000', 'country_code' => 'DE'],
    ], test()->controller);
}

/** @param array<string, string> $changes */
function cpLine(string $quantity, string $price, string $class = 'standard', array $changes = []): array
{
    return array_replace(['description' => 'Work', 'quantity' => $quantity, 'unit' => 'piece', 'unit_price' => $price, 'rate_class' => $class], $changes);
}

/** @param list<array<string, string>> $lines */
function cpDraft(array $lines, ?Company $company = null): Invoice
{
    return app(Invoices::class)->draft(($company ?? test()->company)->id, '2026-10-01', '2026-10-31', $lines, test()->controller);
}

function cpIssue(Invoice $invoice): Invoice
{
    return app(Invoices::class)->finalizeUnseen($invoice, test()->controller);
}

/** @return list<array<string, mixed>> */
function cpLines(Invoice $invoice): array
{
    return InvoiceLine::query()->where('invoice_id', $invoice->id)->orderBy('position')->get()
        ->map(fn (InvoiceLine $l): array => $l->only(['position', 'description', 'minutes', 'quantity', 'unit', 'unit_price', 'rate_class', 'net_minor']))->all();
}

/** One hour of approved time at 100.00 EUR, in three entries of 20 minutes. */
function cpBilledProject(): Project
{
    $project = Project::query()->create(['number' => 'P-00001', 'name' => 'GG', 'company_id' => test()->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $employee = cpUser('employee');
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $employee->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'Consulting', 'billable' => true], null);
    app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', test()->controller);
    foreach (['2026-10-05', '2026-10-06', '2026-10-31'] as $date) {
        $entry = app(Timesheets::class)->book($employee, $package->id, $date, 20, 'Analysis');
        app(Timesheets::class)->submitWeek($employee, $date);
        app(Timesheets::class)->approve(test()->controller, [$entry->id]);
    }

    return $project;
}

function cpPdfText(Invoice $invoice): string
{
    $data = null;
    View::composer('invoices::invoice', function ($view) use (&$data): void {
        $data ??= $view->getData();
    });
    app(InvoicePdf::class)->render($invoice);

    return html_entity_decode(preg_replace('/\s+/', ' ', strip_tags(view('invoices::invoice', $data ?? [])->render())) ?? '');
}

function cpDocxText(string $bytes): string
{
    $file = (string) tempnam(sys_get_temp_dir(), 'docx');
    file_put_contents($file, $bytes);
    $zip = new ZipArchive;
    $zip->open($file);
    $xml = (string) $zip->getFromName('word/document.xml');
    $zip->close();
    unlink($file);

    return html_entity_decode(preg_replace('/\s+/', ' ', strip_tags(str_replace('</w:p>', "</w:p>\n", $xml))) ?? '');
}

it('copies an issued invoice of time as a new draft with plain lines, never with its time', function () {
    $project = cpBilledProject();
    $billed = cpIssue(app(Invoices::class)->draftFromTime($project->id, '2026-10-01', '2026-10-31', $this->controller));

    $response = $this->actingAs($this->controller)->post("/invoices/{$billed->id}/copy")->assertSessionHasNoErrors();
    $copy = Invoice::query()->where('status', 'draft')->sole();
    $response->assertRedirect("/invoices/{$copy->id}");

    expect([$copy->kind, $copy->number, $copy->issue_date, $copy->company_id, $copy->project_id, $copy->currency, $copy->service_from->toDateString(), $copy->service_to->toDateString(), $copy->service_report_id, $copy->net_minor])
        ->toBe(['invoice', null, null, $billed->company_id, $project->id, 'EUR', '2026-10-01', '2026-10-31', null, 10000])
        // One hour at 100.00 as a plain line: hours as quantity, the rate as unit price.
        ->and(cpLines($copy))->toBe([['position' => 1, 'description' => '1 Consulting', 'minutes' => null, 'quantity' => '1.0000', 'unit' => 'hour', 'unit_price' => '100.0000', 'rate_class' => 'standard', 'net_minor' => 10000]])
        ->and(InvoiceTime::query()->where('invoice_id', $copy->id)->exists())->toBeFalse()
        // The time stays held by the issued invoice.
        ->and(InvoiceTime::query()->where('invoice_id', $billed->id)->whereNotNull('active_key')->count())->toBe(3)
        ->and(AuditEntry::query()->where('action', 'invoices.drafted')->get()->map(fn (AuditEntry $e): mixed => $e->contextData()['copy_of'] ?? null)->filter()->values()->all())->toBe(['INV-2026-0001']);
});

it('warns on a copy of an invoice that still stands, and not after it is cancelled (QA-67 review)', function () {
    // A PDF alone to a business in Germany has a warning of its own.
    $this->company->update(['einvoice_format' => 'zugferd']);
    $issued = cpIssue(cpDraft([cpLine('1', '100')]));
    $copy = app(Invoices::class)->copy($issued, $this->controller);
    expect($copy->copied_from_id)->toBe($issued->id)
        ->and(app(Invoices::class)->preview($copy)['warnings'])->toBe(['copy_of_issued'])
        ->and($this->actingAs($this->controller)->get("/invoices/{$copy->id}")->inertiaProps('invoice.warnings'))->toBe([__('invoices:warning.copy_of_issued')]);

    app(Invoices::class)->cancel($issued, $this->controller);
    expect(app(Invoices::class)->preview($copy)['warnings'])->toBe([])
        // A correction replaces a cancelled invoice: nothing to warn.
        ->and(app(Invoices::class)->preview(app(Invoices::class)->correct(cpIssue(cpDraft([cpLine('1', '5')])), $this->controller))['warnings'])->toBe([]);
});

/** A draft of 1000 minutes at 150.00: 2500.00, but 16.6667 hours at 150.00 are 2500.01. */
function cpTimed(int $minutes = 1000, string $rate = '150.0000', int $net = 250000): Invoice
{
    // A PDF alone to a business in Germany has a warning of its own.
    test()->company->update(['einvoice_format' => 'zugferd']);
    $timed = app(Invoices::class)->draftFromTime(cpBilledProject()->id, '2026-10-01', '2026-10-31', test()->controller);
    InvoiceLine::query()->where('invoice_id', $timed->id)->update(['minutes' => $minutes, 'unit_price' => $rate, 'net_minor' => $net]);
    $timed->refresh()->update(['net_minor' => $net]);

    return $timed->refresh();
}

/** @return list<array<string, mixed>> the lines of a draft as the page sends them back */
function cpSent(Invoice $draft, array $changes = []): array
{
    return $draft->lines()->get()->map(fn (InvoiceLine $l): array => [...cpLine((string) $l->quantity, $l->unit_price, $l->rate_class, ['description' => $l->description, 'unit' => $l->unit]), ...$changes])->all();
}

it('copies a time line to the cent, and says nothing about it (S-1857)', function (int $minutes, string $rate, int $net) {
    $timed = cpTimed($minutes, $rate, $net);
    $copy = app(Invoices::class)->copy($timed, $this->controller);
    expect([$copy->net_minor, cpLines($copy)[0]['minutes'], app(Invoices::class)->preview($copy)['warnings']])->toBe([$net, null, []]);
    // Of the copy again, and saved with another text.
    $again = app(Invoices::class)->copy($copy, $this->controller);
    $this->actingAs($this->controller)->put("/invoices/{$again->id}", ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => cpSent($again, ['description' => 'Another text'])])->assertSessionHasNoErrors();
    expect([$again->refresh()->net_minor, cpLines($again)[0]['description']])->toBe([$net, 'Another text']);
})->with([[2, '80.0000', 267], [1000, '150.0000', 250000], [-2, '80.0000', -267], [7, '999.9900', 11667]]);

it('counts a copied line anew by what a person enters (S-1857)', function (array $changes, int $net) {
    $copy = app(Invoices::class)->copy(cpTimed(), $this->controller);
    $this->actingAs($this->controller)->put("/invoices/{$copy->id}", ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => cpSent($copy, $changes)])->assertSessionHasNoErrors();
    expect($copy->refresh()->net_minor)->toBe($net)
        ->and(InvoiceLine::query()->where('invoice_id', $copy->id)->sole()->billed_minutes)->toBeNull()
        ->and(app(Invoices::class)->preview($copy)['warnings'])->toBe([]);
})->with([
    'hours' => [['quantity' => '16.5'], 247500],
    'price' => [['unit_price' => '151'], 251667],
    'another unit' => [['unit' => 'piece'], 250001],
    'a discount' => [['discount' => '10'], 225000],
]);

it('gives the minutes to one line only, when a line was doubled by hand (S-1857)', function () {
    $copy = app(Invoices::class)->copy(cpTimed(), $this->controller);
    $lines = cpSent($copy);
    $this->actingAs($this->controller)->put("/invoices/{$copy->id}", ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [[...$lines[0], 'description' => 'New'], $lines[0]]])->assertSessionHasNoErrors();
    expect(array_column(cpLines($copy->refresh()), 'net_minor'))->toBe([250001, 250000]);
});

it('prints a copied time line and writes it into the e-invoice as the first invoice has it (S-1857)', function () {
    $issued = cpIssue(cpTimed(2, '80.0000', 267));
    $corrected = cpIssue(app(Invoices::class)->correct($issued, $this->controller));
    [$first, $second] = [$issued->refresh()->content(), $corrected->refresh()->content()];
    expect([$second['net_minor'], $second['tax_minor'], $second['gross_minor']])->toBe([$first['net_minor'], $first['tax_minor'], $first['gross_minor']])
        ->and($second['lines'])->toEqual($first['lines'])
        ->and($second['xml'])->toContain('<ram:BilledQuantity unitCode="MIN">2</ram:BilledQuantity>')->toContain('<ram:LineTotalAmount>2.67</ram:LineTotalAmount>')
        ->and($corrected->official_check)->toBe($issued->official_check);
});

it('corrects time beside other taxes, a surcharge and a discount of the whole invoice without a cent of difference (S-1857)', function () {
    $invoices = app(Invoices::class);
    $timed = cpTimed();
    $line = InvoiceLine::query()->where('invoice_id', $timed->id)->sole();
    $more = fn (array $of): InvoiceLine => tap($line->replicate()->forceFill($of))->save();
    $more(['position' => 2, 'description' => 'Night 25 %', 'minutes' => 7, 'unit_price' => '37.5000', 'net_minor' => 438]);
    $more(['position' => 3, 'description' => 'Book', 'minutes' => null, 'quantity' => '3', 'unit' => 'piece', 'unit_price' => '19.9900', 'rate_class' => 'reduced', 'net_minor' => 5997]);
    $timed->update(['net_minor' => 256435]);
    $invoices->setDiscount($timed->refresh(), 33_333, $this->controller);
    $issued = cpIssue($timed->refresh());
    $figures = fn (Invoice $i): array => array_intersect_key($i->refresh()->content(), array_flip(['net_minor', 'tax_minor', 'gross_minor', 'groups', 'lines', 'discount_minor']));

    $corrected = cpIssue($invoices->correct($issued, $this->controller));
    expect($figures($issued))->toHaveCount(6)->and($figures($corrected))->toEqual($figures($issued))->and($corrected->net_minor)->toBeLessThan(256435);
    // A copy of the correction, issued as well, and part of its time credited.
    $again = cpIssue($invoices->copy($corrected, $this->controller));
    expect($figures($again))->toEqual($figures($issued));
    $credit = $invoices->credit($again, [1 => 10_001, 3 => 100], 'Agreed after the work.', $this->controller);
    expect($credit->refresh()->net_minor)->toBe(-10_101);
});

it('still warns about a draft that was copied with rounded hours before (S-1857)', function () {
    $copy = app(Invoices::class)->copy(cpTimed(), $this->controller);
    InvoiceLine::query()->where('invoice_id', $copy->id)->update(['billed_minutes' => null, 'net_minor' => 250001]);
    $copy->update(['net_minor' => 250001]);
    expect(app(Invoices::class)->preview($copy->refresh())['warnings'])->toBe(['copy_rounded']);
});

it('warns about rounded hours also on the copy of a copy (retest of 0.29, F1)', function () {
    $first = app(Invoices::class)->copy(cpTimed(), $this->controller);
    $second = app(Invoices::class)->copy($first, $this->controller);
    // Other hours and back: the minutes are gone, and 16.6667 hours at 150.00 are a cent more than 1000 minutes.
    foreach (['16.5', '16.6667'] as $hours) {
        $this->actingAs($this->controller)->put("/invoices/{$second->id}", ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => cpSent($second, ['quantity' => $hours])])->assertSessionHasNoErrors();
    }
    expect($first->refresh()->net_minor)->toBe(250000)->and($second->refresh()->net_minor)->toBe(250001)
        ->and(InvoiceLine::query()->where('invoice_id', $second->id)->sole()->billed_minutes)->toBeNull()
        ->and(app(Invoices::class)->preview($second)['warnings'])->toBe(['copy_rounded']);
});

it('does not blame rounding for hours that a person added to the copy (review of 0.30)', function () {
    $copy = app(Invoices::class)->copy(cpTimed(480, '100.0000', 80_000), $this->controller);
    $line = InvoiceLine::query()->where('invoice_id', $copy->id)->sole();
    $line->replicate()->forceFill(['position' => 2, 'description' => 'One day more', 'billed_minutes' => null])->save();
    $copy->update(['net_minor' => 160_000]);
    expect(app(Invoices::class)->preview($copy->refresh())['warnings'])->not->toContain('copy_rounded');
});

it('keeps the time exact when the copy changes its currency and back (S-1857)', function () {
    $this->company->update(['einvoice_format' => 'zugferd']);
    $copy = app(Invoices::class)->copy(cpTimed(2, '80.0000', 267), $this->controller);
    ExchangeRate::query()->create(['from_currency' => 'EUR', 'to_currency' => 'BAM', 'rate' => '1.95583', 'rate_date' => '2026-10-31', 'created_by' => $this->controller->id]);
    app(Invoices::class)->changeCurrency($copy, 'BAM', $this->controller);
    // 2 minutes at 156.47 are 5.2157; 0.0333 hours are 5.2105.
    expect($copy->refresh()->net_minor)->toBe(522);
    app(Invoices::class)->changeCurrency($copy, 'EUR', $this->controller);
    expect($copy->refresh()->net_minor)->toBe(267);
});

it('copies free lines exactly, also of a draft, and the copy can be changed', function () {
    $invoice = cpDraft([cpLine('3', '33.33'), cpLine('1.5', '49.99', 'reduced', ['unit' => 'day', 'description' => 'Training'])]);
    $copy = app(Invoices::class)->copy($invoice, $this->controller);

    expect($copy->id)->not->toBe($invoice->id)->and(cpLines($copy))->toBe(cpLines($invoice))->and($copy->net_minor)->toBe($invoice->net_minor)->and($copy->status)->toBe('draft');
    $this->actingAs($this->controller)->put("/invoices/{$copy->id}", ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [cpLine('1', '10')]])->assertSessionHasNoErrors();
    expect($copy->refresh()->net_minor)->toBe(1000)->and(cpLines($invoice))->toHaveCount(2);
});

it('copies a cancelled invoice, but never a cancellation or a credit note', function () {
    $credited = cpIssue(cpDraft([cpLine('2', '100')]));
    $note = app(Invoices::class)->credit($credited, [1 => 5000], 'Discount agreed after the work.', $this->controller);
    $cancelled = cpIssue(cpDraft([cpLine('1', '80')]));
    $cancellation = app(Invoices::class)->cancel($cancelled, $this->controller);

    $this->actingAs($this->controller)->post("/invoices/{$cancellation->id}/copy")->assertSessionHasErrors('invoice');
    $this->post("/invoices/{$note->id}/copy")->assertSessionHasErrors('invoice');
    expect(Invoice::query()->where('status', 'draft')->count())->toBe(0);

    $this->post("/invoices/{$cancelled->id}/copy")->assertSessionHasNoErrors();
    $copy = Invoice::query()->where('status', 'draft')->sole();
    expect([$copy->net_minor, $copy->number, $copy->cancels_id, $cancelled->refresh()->status])->toBe([8000, null, null, 'cancelled']);
});

it('corrects an issued invoice by its cancellation and a new draft, numbering without a gap', function () {
    $invoice = cpIssue(cpDraft([cpLine('3', '33.33')]));

    $response = $this->actingAs($this->controller)->post("/invoices/{$invoice->id}/correct")->assertSessionHasNoErrors();
    $copy = Invoice::query()->where('status', 'draft')->sole();
    $cancellation = Invoice::query()->where('kind', 'cancellation')->sole();
    $response->assertRedirect("/invoices/{$copy->id}");

    expect($invoice->refresh()->status)->toBe('cancelled')->and([$cancellation->number, $cancellation->cancels_id, $cancellation->gross_minor])->toBe(['CN-2026-0001', $invoice->id, -$invoice->gross_minor])
        ->and(cpLines($copy))->toBe(cpLines($invoice))
        ->and(AuditEntry::query()->where('action', 'invoices.cancelled')->sole()->contextData()['cancellation'])->toBe('CN-2026-0001')
        ->and(cpIssue($copy)->number)->toBe('INV-2026-0002');

    // Once, and only an issued invoice.
    $this->post("/invoices/{$invoice->id}/correct")->assertSessionHasErrors('invoice');
    $this->post("/invoices/{$cancellation->id}/correct")->assertSessionHasErrors('invoice');
    $draft = cpDraft([cpLine('1', '1')]);
    $this->post("/invoices/{$draft->id}/correct")->assertSessionHasErrors('invoice');
    expect(Invoice::query()->where('status', 'draft')->count())->toBe(1)->and(Invoice::query()->where('kind', 'cancellation')->count())->toBe(1);
});

it('corrects an invoice of time with plain lines that hold its time, so it is never billed twice', function () {
    $project = cpBilledProject();
    $invoice = cpIssue(app(Invoices::class)->draftFromTime($project->id, '2026-10-01', '2026-10-31', $this->controller));

    $copy = app(Invoices::class)->correct($invoice, $this->controller);

    expect($copy->isDraft())->toBeTrue()->and(cpLines($copy)[0]['minutes'])->toBeNull()->and($copy->net_minor)->toBe(10000)
        // The time of the cancelled invoice moves to the new draft (QA-67).
        ->and(InvoiceTime::query()->where('invoice_id', $copy->id)->whereNotNull('active_key')->count())->toBe(3)
        ->and(InvoiceTime::query()->where('invoice_id', $invoice->id)->whereNotNull('active_key')->exists())->toBeFalse();
    expect(fn () => app(Invoices::class)->draftFromTime($project->id, '2026-10-01', '2026-10-31', $this->controller))->toThrow(ValidationException::class);

    // Thrown away, the draft gives the time back.
    app(Invoices::class)->discard($copy, $this->controller);
    expect(app(Invoices::class)->draftFromTime($project->id, '2026-10-01', '2026-10-31', $this->controller)->net_minor)->toBe(10000);
});

it('names the replaced invoice on the corrected one', function () {
    $invoice = cpIssue(cpDraft([cpLine('1', '100')]));
    $corrected = cpIssue(app(Invoices::class)->correct($invoice, $this->controller));

    expect($corrected->replaces_id)->toBe($invoice->id)
        ->and($corrected->content())->toMatchArray(['replaces' => 'INV-2026-0001', 'replaces_date' => '2026-11-05'])
        ->and(cpPdfText($corrected))->toContain('Replaces invoice INV-2026-0001')
        ->and(cpDocxText(app(InvoiceDoc::class)->render($corrected)))->toContain('Replaces invoice INV-2026-0001');
    $plain = cpIssue(app(Invoices::class)->copy($corrected, $this->controller));
    expect($plain->content())->not->toHaveKey('replaces')->and(cpPdfText($plain))->not->toContain('Replaces invoice');
});

it('corrects nothing when the cancellation is refused, and only with the rights and a fresh password', function () {
    $paid = cpIssue(cpDraft([cpLine('1', '100')]));
    app(Invoices::class)->pay($paid, '2026-11-05', 1000, null, $this->controller);
    $this->actingAs($this->controller)->post("/invoices/{$paid->id}/correct")->assertSessionHasErrors('invoice');
    expect(Invoice::query()->count())->toBe(1)->and($paid->refresh()->status)->toBe('finalized');

    $invoice = cpIssue(cpDraft([cpLine('1', '100')]));
    $this->withSession(['auth.password_confirmed_at' => 0])->post("/invoices/{$invoice->id}/correct")->assertRedirect('/user/confirm-password');
    $this->actingAs(cpUser('employee'))->withSession(['auth.password_confirmed_at' => time()])->post("/invoices/{$invoice->id}/correct")->assertForbidden();
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['invoices.cancel']);
    $this->actingAs($this->controller)->post("/invoices/{$invoice->id}/correct")->assertForbidden();
    expect(Invoice::query()->count())->toBe(2)->and($invoice->refresh()->status)->toBe('finalized');
});

it('copies and changes the currency only with the right to create invoices, and only in the own tenant', function () {
    $invoice = cpIssue(cpDraft([cpLine('1', '100')]));
    $draft = cpDraft([cpLine('1', '100')]);

    $other = Tenant::factory()->withDomain('other.test')->create();
    $foreign = app(TenantContext::class)->run($other, function (): User {
        app(TenantModules::class)->enable('invoices');
        app()->forgetScopedInstances();

        return cpUser('controller');
    });
    app()->forgetScopedInstances();
    $this->actingAs($foreign)->post("http://other.test/invoices/{$invoice->id}/copy")->assertNotFound();
    $this->put("http://other.test/invoices/{$draft->id}/currency", ['currency' => 'BAM'])->assertNotFound();
    $this->post("http://other.test/invoices/{$invoice->id}/correct")->assertNotFound();
    app(TenantContext::class)->run($other, function () use ($invoice, $draft, $foreign): void {
        expect(fn () => app(Invoices::class)->copy($invoice, $foreign))->toThrow(ModelNotFoundException::class)
            ->and(fn () => app(Invoices::class)->changeCurrency($draft, 'BAM', $foreign))->toThrow(ModelNotFoundException::class);
    });
    app(TenantContext::class)->set($this->tenant);
    app()->forgetScopedInstances();

    $this->actingAs(cpUser('employee'))->post("http://localhost/invoices/{$invoice->id}/copy")->assertForbidden();
    $this->put("http://localhost/invoices/{$draft->id}/currency", ['currency' => 'BAM'])->assertForbidden();
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['invoices.create']);
    $this->actingAs($this->controller)->post("http://localhost/invoices/{$invoice->id}/copy")->assertForbidden();
    $this->put("http://localhost/invoices/{$draft->id}/currency", ['currency' => 'BAM'])->assertForbidden();
    // A correction makes a draft too.
    $this->post("http://localhost/invoices/{$invoice->id}/correct")->assertForbidden();

    expect(Invoice::query()->count())->toBe(2)->and($draft->refresh()->currency)->toBe('EUR')->and($invoice->refresh()->status)->toBe('finalized');
});

it('converts every unit price of a draft from BAM to EUR at the fixed rate, half up to the cent', function () {
    $draft = cpDraft([cpLine('1', '100'), cpLine('3', '10', 'reduced')], cpCompany('BAM'));
    expect($draft->currency)->toBe('BAM');

    $this->actingAs($this->controller)->put("/invoices/{$draft->id}/currency", ['currency' => 'EUR'])->assertSessionHasNoErrors()->assertRedirect("/invoices/{$draft->id}");

    $draft->refresh();
    // 100.00 / 1.95583 = 51.1291...; 10.00 / 1.95583 = 5.1129..., three of them 15.33.
    expect([$draft->currency, $draft->net_minor])->toBe(['EUR', 6646])
        ->and(array_column(cpLines($draft), 'unit_price'))->toBe(['51.1300', '5.1100'])
        ->and(array_column(cpLines($draft), 'net_minor'))->toBe([5113, 1533])
        ->and([$draft->exchange_from, $draft->exchange_to, $draft->exchange_rate, $draft->exchange_date?->toDateString()])->toBe(['EUR', 'BAM', '1.9558300000', '2026-11-05'])
        ->and(AuditEntry::query()->where('action', 'invoices.currency_changed')->sole()->contextData())->toMatchArray(['from' => 'BAM', 'to' => 'EUR', 'rate' => '1 EUR = 1.95583 BAM', 'date' => '2026-11-05']);
});

it('converts EUR to BAM and back with exact minor amounts and keeps the rule on tax in a foreign currency', function () {
    $draft = cpDraft([cpLine('1', '100'), cpLine('2', '10')]);

    app(Invoices::class)->changeCurrency($draft, 'BAM', $this->controller);
    // 100.00 x 1.95583 = 195.583 -> 195.58; 10.00 x 1.95583 = 19.5583 -> 19.56.
    expect(array_column(cpLines($draft), 'unit_price'))->toBe(['195.5800', '19.5600'])
        ->and(array_column(cpLines($draft), 'net_minor'))->toBe([19558, 3912])
        ->and([$draft->refresh()->currency, $draft->net_minor])->toBe(['BAM', 23470])
        // A seller in Germany charges VAT in EUR only: the conversion does not lift it.
        ->and(app(Invoices::class)->preview($draft)['problems'])->toContain('tax_currency');

    app(Invoices::class)->changeCurrency($draft, 'EUR', $this->controller);
    // 195.58 / 1.95583 = 99.9984... -> 100.00; 19.56 / 1.95583 = 10.0008... -> 10.00.
    expect(array_column(cpLines($draft), 'unit_price'))->toBe(['100.0000', '10.0000'])
        ->and([$draft->refresh()->currency, $draft->net_minor])->toBe(['EUR', 12000])
        ->and(app(Invoices::class)->preview($draft)['problems'])->toBe([]);
});

it('refuses a currency without a rate of the day and converts with a stored one', function () {
    $draft = cpDraft([cpLine('1', '100')]);

    $this->actingAs($this->controller)->put("/invoices/{$draft->id}/currency", ['currency' => 'USD'])->assertSessionHasErrors('currency');
    expect(session('errors')->first('currency'))->toContain('USD')->toContain('EUR')
        ->and([$draft->refresh()->currency, cpLines($draft)[0]['unit_price'], $draft->exchange_rate])->toBe(['EUR', '100.0000', null]);
    $this->put("/invoices/{$draft->id}/currency", ['currency' => 'GBP'])->assertSessionHasErrors('currency');

    ExchangeRate::query()->create(['from_currency' => 'USD', 'to_currency' => 'EUR', 'rate' => '0.9', 'rate_date' => '2026-11-01', 'created_by' => $this->controller->id]);
    $this->put("/invoices/{$draft->id}/currency", ['currency' => 'USD'])->assertSessionHasNoErrors();
    // 100.00 / 0.9 = 111.111... -> 111.11.
    // The day of the stored rate, not the day of the conversion (QA-67).
    expect([$draft->refresh()->currency, cpLines($draft)[0]['unit_price'], $draft->net_minor, $draft->exchange_from, $draft->exchange_to, $draft->exchange_rate, $draft->exchange_date?->toDateString()])
        ->toBe(['USD', '111.1100', 11111, 'USD', 'EUR', '0.9000000000', '2026-11-01']);
});

it('changes the currency of a draft only, and not of a draft that holds time', function () {
    $issued = cpIssue(cpDraft([cpLine('1', '100')]));
    $this->actingAs($this->controller)->put("/invoices/{$issued->id}/currency", ['currency' => 'BAM'])->assertSessionHasErrors('invoice');
    expect($issued->refresh()->currency)->toBe('EUR');

    $project = cpBilledProject();
    $timed = app(Invoices::class)->draftFromTime($project->id, '2026-10-01', '2026-10-31', $this->controller);
    $this->put("/invoices/{$timed->id}/currency", ['currency' => 'BAM'])->assertSessionHasErrors('currency');
    expect([$timed->refresh()->currency, cpLines($timed)[0]['unit_price']])->toBe(['EUR', '100.0000']);

    // Its copy has plain lines and may change.
    $copy = app(Invoices::class)->copy($timed, $this->controller);
    app(Invoices::class)->changeCurrency($copy, 'BAM', $this->controller);
    expect($copy->refresh()->currency)->toBe('BAM')->and(cpLines($copy)[0]['unit_price'])->toBe('195.5800');
});

it('prints the applied exchange rate on the issued invoice and its cancellation, and nothing without a conversion', function () {
    $draft = cpDraft([cpLine('1', '100')], cpCompany('BAM'));
    app(Invoices::class)->changeCurrency($draft, 'EUR', $this->controller);
    $invoice = cpIssue($draft);

    expect($invoice->content()['exchange'])->toEqual(['from' => 'EUR', 'to' => 'BAM', 'rate' => '1.95583', 'date' => '2026-11-05'])
        ->and(cpPdfText($invoice))->toMatch('/Exchange rate: 1 EUR = 1\.95583 BAM \([^)]*2026\)/')
        ->and(cpDocxText(app(InvoiceDoc::class)->render($invoice)))->toContain('Exchange rate: 1 EUR = 1.95583 BAM');
    $cancellation = app(Invoices::class)->cancel($invoice, $this->controller);
    expect($cancellation->content()['exchange'])->toEqual($invoice->content()['exchange']);

    $plain = cpIssue(cpDraft([cpLine('1', '100')]));
    expect($plain->content())->not->toHaveKey('exchange')->and(cpPdfText($plain))->not->toContain('Exchange rate');
});

function cpShows(Invoice $invoice, ?string $currency): void
{
    test()->actingAs(test()->controller)->get("/invoices/{$invoice->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('invoice.client_currency', $currency));
}

/** A customer in another EU country: reverse charge, so its drafts carry no tax. */
function cpAbroad(): Company
{
    return app(Companies::class)->create([
        'company' => ['name' => 'Customer AT', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'eu_business', 'country_code' => 'AT', 'vat_id' => 'ATU12345678'],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '1000', 'country_code' => 'AT'],
    ], test()->controller);
}

it('tells a free draft that the client now has another currency, and leaves its amounts alone (S-1705)', function () {
    $company = cpAbroad();
    $draft = cpDraft([cpLine('1', '100')], $company);
    cpShows($draft, null);
    $company->update(['currency' => 'BAM']);
    cpShows($draft, 'BAM');
    expect([$draft->refresh()->currency, $draft->net_minor])->toBe(['EUR', 10000]);

    // An issued invoice says nothing: it cannot change. Nor does a correction, whose supply was already invoiced.
    $company->update(['currency' => 'EUR']);
    $issued = cpIssue(cpDraft([cpLine('1', '100')], $company));
    $company->update(['currency' => 'BAM']);
    cpShows($issued, null);
    $company->update(['currency' => 'EUR']);
    $copy = app(Invoices::class)->correct($issued, $this->controller);
    $company->update(['currency' => 'BAM']);
    cpShows($copy, null);
});

it('offers no conversion that would leave a draft with tax impossible to issue (S-1705)', function () {
    // The seller owes its tax in EUR: a draft with tax in EUR stays there.
    $draft = cpDraft([cpLine('1', '100')]);
    $this->company->update(['currency' => 'BAM']);
    cpShows($draft, null);
    // One that is in another currency is offered the way back to it.
    app(Invoices::class)->changeCurrency($draft, 'BAM', $this->controller);
    $this->company->update(['currency' => 'EUR']);
    cpShows($draft->refresh(), 'EUR');
});

it('offers no conversion while the tax of a draft is not known (S-1705)', function () {
    // No lines yet: the first one may carry tax.
    $empty = cpDraft([]);
    $this->company->update(['currency' => 'BAM']);
    cpShows($empty, null);

    // The tax case still has to be decided by hand.
    $private = app(Companies::class)->create([
        'company' => ['name' => 'Person CH', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'private', 'country_code' => 'CH'],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '1000', 'country_code' => 'CH'],
    ], $this->controller);
    $undecided = cpDraft([cpLine('1', '100')], $private);
    expect(app(Invoices::class)->preview($undecided)['totals'])->toBeNull();
    $private->update(['currency' => 'BAM']);
    cpShows($undecided, null);
});

it('tells only who may change a draft that the client has another currency (S-1705)', function () {
    $company = cpAbroad();
    $draft = cpDraft([cpLine('1', '100')], $company);
    $company->update(['currency' => 'BAM']);
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['invoices.create']);
    cpShows($draft, null);
});

it('rounds a half cent up when it converts a draft (S-1705)', function () {
    // 1500.00 x 1.95583 = 2933.745: half up gives .75, half even and half down .74.
    $draft = cpDraft([cpLine('1', '1500')]);
    app(Invoices::class)->changeCurrency($draft, 'BAM', $this->controller);
    expect(array_column(cpLines($draft), 'unit_price'))->toBe(['2933.7500']);
});

it('keeps a draft from time in the currency of its project and offers no conversion (S-1705)', function () {
    $this->company = cpAbroad();
    $project = cpBilledProject();
    $timed = app(Invoices::class)->draftFromTime($project->id, '2026-10-01', '2026-10-31', $this->controller);
    $this->company->update(['currency' => 'BAM']);
    expect(app(Invoices::class)->preview($timed)['totals']->taxMinor)->toBe(0);

    $this->actingAs($this->controller)->get("/invoices/{$timed->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('invoice.currency_kept', __('invoices:currency_project'))->where('invoice.client_currency', null));
});

it('gives untouched prices back to the cent when a draft is converted back, and prints no rate (S-1830)', function () {
    $draft = cpDraft([cpLine('1', '10'), cpLine('3', '7.77')], cpCompany('BAM'));
    app(Invoices::class)->changeCurrency($draft, 'EUR', $this->controller);
    expect(array_column(cpLines($draft), 'unit_price'))->toBe(['5.1100', '3.9700']);

    expect(app(Invoices::class)->changeCurrency($draft, 'BAM', $this->controller))->toBe(['rate' => null, 'restored' => 2, 'converted' => 0]);
    // By the rate it would be 9.99 and 7.76.
    expect(array_column(cpLines($draft), 'unit_price'))->toBe(['10.0000', '7.7700'])
        ->and([$draft->refresh()->net_minor, $draft->exchange_rate, $draft->exchange_from, $draft->exchange_to, $draft->exchange_date])->toBe([3331, null, null, null, null])
        ->and(AuditEntry::query()->where('action', 'invoices.currency_changed')->orderByDesc('seq')->firstOrFail()->contextData())->toEqual(['from' => 'EUR', 'to' => 'BAM', 'restored' => 2]);
    // Nothing is left of it: the next conversion starts anew.
    expect(InvoiceLine::query()->whereNotNull('prior_price')->exists())->toBeFalse();
});

it('converts only the lines whose price was changed since, and says so before (S-1830)', function () {
    $draft = cpDraft([cpLine('1', '10', changes: ['description' => 'One']), cpLine('1', '10', changes: ['description' => 'Two']), cpLine('1', '20', changes: ['description' => 'Three'])], cpCompany('BAM'));
    app(Invoices::class)->changeCurrency($draft, 'EUR', $this->controller);
    // The first price is changed, the second line gets another text and quantity, the third goes to the front, a new one comes.
    app(Invoices::class)->change($draft->refresh(), '2026-10-01', '2026-10-31', [cpLine('1', '10.23', changes: ['description' => 'Three']), cpLine('1', '6', changes: ['description' => 'One']), cpLine('2', '5.11', changes: ['description' => 'Second']), cpLine('1', '1', changes: ['description' => 'New'])], $this->controller);

    $answer = $this->actingAs($this->controller)->postJson("/invoices/{$draft->id}/currency-preview", ['currency' => 'BAM'])->assertOk()->json();
    expect($answer)->toMatchArray(['restored' => 2, 'converted' => 2, 'agreed' => false, 'before' => ['currency' => 'EUR', 'net_minor' => 2745, 'gross_minor' => 3267]])
        ->and($answer['rate'])->toEqual(['from' => 'EUR', 'to' => 'BAM', 'rate' => '1.95583', 'date' => '2026-11-05'])
        ->and([$draft->refresh()->currency, $draft->net_minor])->toBe(['EUR', 2745]);

    $this->put("/invoices/{$draft->id}/currency", ['currency' => 'BAM'])->assertSessionHasNoErrors()->assertRedirect();
    // 20.00, 6.00 x 1.95583 = 11.73, two of 10.00, 1.00 x 1.95583 = 1.96.
    expect(array_column(cpLines($draft), 'unit_price'))->toBe(['20.0000', '11.7300', '10.0000', '1.9600'])
        ->and($draft->refresh()->net_minor)->toBe(5369)->and($answer['after']['net_minor'])->toBe(5369)->and($draft->exchange_rate)->toBe('1.9558300000');
});

it('knows the first price over a third currency, and forgets it when the tax is taken out of the prices (S-1830)', function () {
    ExchangeRate::query()->create(['from_currency' => 'USD', 'to_currency' => 'EUR', 'rate' => '0.9', 'rate_date' => '2026-11-01', 'created_by' => $this->controller->id]);
    $draft = cpDraft([cpLine('1', '10')], cpCompany('BAM'));
    foreach (['EUR', 'USD'] as $currency) {
        app(Invoices::class)->changeCurrency($draft, $currency, $this->controller);
    }
    // There is no rate from USD to BAM: none is needed.
    expect(app(Invoices::class)->changeCurrency($draft, 'BAM', $this->controller)['restored'])->toBe(1)->and(cpLines($draft)[0]['unit_price'])->toBe('10.0000');

    $draft = cpDraft([cpLine('1', '119')], cpCompany('BAM'));
    app(Invoices::class)->changeCurrency($draft, 'EUR', $this->controller);
    app(Invoices::class)->taxOutOfPrices($draft->refresh(), $this->controller);
    expect(app(Invoices::class)->changeCurrency($draft->refresh(), 'BAM', $this->controller))->toMatchArray(['restored' => 0, 'converted' => 1]);
});

it('keeps the currency of an order and of expenses, and says why (S-1830)', function () {
    $id = app(InvoiceDrafts::class)->draft($this->company->id, '2026-10-01', '2026-10-31', [cpLine('1', '100')], $this->controller);
    $this->actingAs($this->controller)->get("/invoices/{$id}")->assertInertia(fn (AssertableInertia $p) => $p->where('invoice.currency_kept', __('invoices:errors.currency_of_order')));
    $this->postJson("/invoices/{$id}/currency-preview", ['currency' => 'BAM'])->assertJsonValidationErrors(['currency' => __('invoices:errors.currency_of_order')]);
    // So does the draft of its correction.
    $again = app(Invoices::class)->correct(cpIssue(Invoice::query()->findOrFail($id)), $this->controller);
    expect(app(Invoices::class)->currencyKept($again))->toBe('currency_of_order');
    // A copy is a draft of its own.
    expect(app(Invoices::class)->currencyKept(app(Invoices::class)->copy($again, $this->controller)))->toBeNull();

    $company = cpAbroad();
    $draft = cpDraft([], $company);
    $draft->lines()->create(['position' => 1, 'description' => 'Taxi', 'quantity' => '1', 'unit' => 'flat', 'unit_price' => '10', 'rate_class' => 'standard', 'net_minor' => 1000, 'expense_id' => (string) Str::ulid()]);
    $company->update(['currency' => 'BAM']);
    $this->get("/invoices/{$draft->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('invoice.currency_kept', __('invoices:errors.currency_of_expenses'))->where('invoice.client_currency', null)
        ->where('invoice.warnings', fn ($w): bool => collect($w)->contains(fn (string $text): bool => str_contains($text, 'BAM') && str_contains($text, __('invoices:errors.currency_of_expenses')))));
});

it('suggests no conversion of an agreed price, but can do it and says that it was agreed (S-1830)', function () {
    $company = cpAbroad();
    $id = app(InvoiceDrafts::class)->agreed($company->id, '2026-10-01', '2026-10-31', 'EUR', [[...cpLine('1', '100'), 'discount_ppm' => 0]], 0, 'Q-1', $this->controller);
    $company->update(['currency' => 'BAM']);
    $this->actingAs($this->controller)->get("/invoices/{$id}")->assertInertia(fn (AssertableInertia $p) => $p->where('invoice.agreed', true)->where('invoice.client_currency', null)->where('invoice.currency_kept', null));
    $this->postJson("/invoices/{$id}/currency-preview", ['currency' => 'BAM'])->assertOk()->assertJsonPath('agreed', true)->assertJsonPath('after.net_minor', 19558);
});

it('previews a conversion through the API and only for who may change drafts (S-1830)', function () {
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    $draft = cpDraft([cpLine('1', '100')]);
    $issued = cpIssue(cpDraft([cpLine('1', '100')]));
    Sanctum::actingAs($this->controller->fresh(), ['invoices:write', 'invoices:read']);
    $this->postJson("/api/v1/invoices/{$draft->id}/currency-preview", ['currency' => 'BAM'])->assertOk()->assertJsonPath('after', ['currency' => 'BAM', 'net_minor' => 19558, 'gross_minor' => 23274]);
    $this->postJson("/api/v1/invoices/{$issued->id}/currency-preview", ['currency' => 'BAM'])->assertNotFound();
    Sanctum::actingAs($this->controller->fresh(), ['invoices:read']);
    $this->postJson("/api/v1/invoices/{$draft->id}/currency-preview", ['currency' => 'BAM'])->assertForbidden();
    app()->forgetScopedInstances();
    $this->actingAs(cpUser('employee'))->postJson("/invoices/{$draft->id}/currency-preview", ['currency' => 'BAM'])->assertForbidden();
});

it('shows the minutes a copied line of time is counted from, and takes no tax out of its price (S-1857)', function () {
    $copy = app(Invoices::class)->copy(cpIssue(cpTimed(1000, '150', 250_000)), $this->controller);
    $copy->lines()->create(['position' => 9, 'description' => 'Licence', 'quantity' => '1', 'unit' => 'flat', 'unit_price' => '119', 'rate_class' => 'standard', 'net_minor' => 11_900]);
    $line = $this->actingAs($this->controller)->get("/invoices/{$copy->id}")->assertOk()->inertiaProps('invoice.lines.0');
    expect($line['billed_minutes'])->toBe(1000)->and($line['minutes'])->toBeNull()->and($line['net_minor'])->toBe(250_000);

    app(Invoices::class)->taxOutOfPrices($copy->refresh(), $this->controller);
    $prices = array_column(cpLines($copy), 'unit_price');
    expect($prices[0])->toBe('150.0000')->and($prices[1])->toBe('100.0000');
});
