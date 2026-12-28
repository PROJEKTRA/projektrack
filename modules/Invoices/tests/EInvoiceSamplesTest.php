<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use Illuminate\Support\Facades\File;
use Modules\Crm\Domain\Companies;
use Modules\Invoices\Domain\EInvoice;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceLine;
use Modules\Invoices\Domain\InvoicePdf;
use Modules\Invoices\Domain\Invoices;

/*
 * Writes synthetic e-invoices (S-0968, S-0969) to the folder EINVOICE_SAMPLES,
 * where CI checks them with the official validators.
 */

it('writes samples for the official validators', function (string $name, string $format, string $seller, string $status, string $country, ?string $vatId, array $lines) {
    $folder = (string) getenv('EINVOICE_SAMPLES');
    File::ensureDirectoryExists($folder);
    $this->tenant->update(['country_code' => str_starts_with($seller, 'BA') ? 'BA' : 'DE', 'base_currency' => str_starts_with($seller, 'BA') ? 'BAM' : 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('invoices');
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', 'admin')->firstOrFail());
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => ['DE' => '99/999/99999', 'small' => '99/999/99999', 'BA' => null, 'BA-free' => '4200000000000'][$seller], 'vat_id' => ['DE' => 'DE999999999', 'small' => null, 'BA' => '123456789012', 'BA-free' => null][$seller], 'vat_status' => ['small' => 'small_business', 'BA-free' => 'not_registered'][$seller] ?? 'registered', 'bank' => 'Test Bank', 'iban' => 'DE02120300000000202051', 'bic' => 'BYLADEM1001', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 711 0000000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], $user);
    app()->forgetScopedInstances();
    $company = app(Companies::class)->create([
        'company' => ['name' => "Customer {$country}", 'kind' => 'customer', 'document_locale' => 'de', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => $format, 'leitweg_id' => '04011000-1234512345-06'],
        'tax' => ['tax_status' => $status, 'country_code' => $country, 'vat_id' => $vatId],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '10000', 'country_code' => $country],
        'contacts' => [['last_name' => 'Amt', 'email' => 'invoice@example.test', 'invoice_recipient' => true]],
    ], $user);
    $today = now()->toDateString();
    $draft = function () use ($company, $today, $lines, $user, $name, $seller) {
        $made = app(Invoices::class)->draft($company->id, $today, $today, $lines, $user);
        if (str_ends_with($name, '-discount')) {
            app(Invoices::class)->setDiscount($made, 50_000, $user);
        }
        // Time: minutes at a price for sixty of them (S-1857).
        if (str_ends_with($name, '-time')) {
            InvoiceLine::query()->where('invoice_id', $made->id)->where('position', 1)->update(['minutes' => 1000, 'unit_price' => '150.0000', 'net_minor' => 250_000]);
        }
        // No invoice of a seller there is issued without it; the validators then see it in the file too.
        if (str_starts_with($seller, 'BA')) {
            app(Invoices::class)->setFiscalReference($made, 'BF-1001', null, $user);
        }

        return $made->refresh();
    };
    $invoice = app(Invoices::class)->finalizeUnseen($draft(), $user);
    $documents = ['invoice' => $invoice, 'credit' => app(Invoices::class)->credit($invoice->refresh(), [1 => 1000], 'Discount', $user), 'cancellation' => app(Invoices::class)->cancel(app(Invoices::class)->finalizeUnseen($draft(), $user), $user)];
    foreach ($documents as $kind => $document) {
        $xml = $document->refresh()->content()['xml'] ?? null;
        expect($xml)->toBeString();
        File::put("{$folder}/{$name}-{$kind}.xml", $xml);
        if ($format === 'zugferd') {
            File::put("{$folder}/{$name}-{$kind}.pdf", app(InvoicePdf::class)->render($document));
        }
    }
    // BT-122: the invoice when it bills an approved service report version (S-0961).
    File::put("{$folder}/{$name}-reference.xml", app(EInvoice::class)->write([...$invoice->refresh()->content(), 'service_report' => ['label' => 'SR-2026-0012 v2', 'hash' => str_repeat('0', 64)]]));
    // BT-11: the invoice of a project (BL-066).
    File::put("{$folder}/{$name}-project.xml", app(EInvoice::class)->write([...$invoice->refresh()->content(), 'project' => ['number' => 'P-00012', 'name' => 'Synthetic project']]));
    File::put("{$folder}/{$name}-project-credit.xml", app(EInvoice::class)->write([...$documents['credit']->refresh()->content(), 'project' => ['number' => 'P-00012', 'name' => 'Synthetic project']]));
    // BT-12: the invoice of a contract (S-1824).
    File::put("{$folder}/{$name}-contract.xml", app(EInvoice::class)->write([...$invoice->refresh()->content(), 'contract_number' => 'C-2026-004']));
    // Two down payments, the final invoice that takes them off, and that one cancelled (S-1823).
    if ($seller === 'BA-free') {
        $service = app(Invoices::class);
        $advances = array_map(function (int $net) use ($service, $company, $user, $today): Invoice {
            $asked = $service->downPayment($company->id, null, 'EUR', ['standard' => $net], null, $net, 'C-2026-004', $user);
            $service->setFiscalReference($asked, 'BF-1002', null, $user);
            $asked = $service->finalizeUnseen($asked->refresh(), $user)->refresh();
            $service->pay($asked, $today, $asked->gross_minor, null, $user);

            return $asked->refresh();
        }, [30_000, 10_000]);
        $final = $draft();
        $service->takeOff($final, array_map(fn (Invoice $a): string => $a->id, $advances), $user);
        $final = $service->finalizeUnseen($final->refresh(), $user)->refresh();
        foreach (['advance' => $advances[0], 'final' => $final, 'final-cancellation' => $service->cancel($final, $user)->refresh(), 'advance-credit' => $service->credit($advances[0]->refresh(), [1 => 1000], 'Discount', $user)->refresh()] as $kind => $document) {
            File::put("{$folder}/{$name}-{$kind}.xml", (string) $document->content()['xml']);
        }
    }
})->with(function () {
    $line = fn (string $quantity, string $price, string $class = 'standard', string $unit = 'hour'): array => ['description' => 'Synthetic service', 'quantity' => $quantity, 'unit' => $unit, 'unit_price' => $price, 'rate_class' => $class];
    foreach (['zugferd', 'xrechnung_cii', 'xrechnung_ubl'] as $format) {
        yield [$format.'-domestic', $format, 'DE', 'domestic', 'DE', null, [$line('1.25', '99.99'), $line('3', '33.333')]];
        yield [$format.'-mixed', $format, 'DE', 'domestic', 'DE', null, [$line('2', '100'), $line('1', '50', 'reduced', 'piece'), $line('1', '-20', 'standard', 'flat')]];
        yield [$format.'-discount', $format, 'DE', 'domestic', 'DE', null, [[...$line('10', '19.99', 'standard', 'piece'), 'discount_ppm' => 100_000], $line('1', '33.33', 'reduced', 'piece')]];
        yield [$format.'-time', $format, 'DE', 'domestic', 'DE', null, [$line('16.6667', '150'), $line('1', '50', 'reduced', 'piece')]];
        yield [$format.'-reverse', $format, 'DE', 'eu_business', 'AT', 'ATU12345678', [$line('10', '120')]];
        yield [$format.'-outside', $format, 'DE', 'non_eu_business', 'CH', null, [$line('10', '120'), $line('1', '50', 'reduced', 'piece')]];
        yield [$format.'-small', $format, 'small', 'domestic', 'DE', null, [$line('10', '120')]];
        yield [$format.'-ba', $format, 'BA', 'eu_business', 'DE', 'DE123456789', [$line('10', '120')]];
        // A seller outside the VAT system: reverse charge without a VAT number of its own, the KM total as a note.
        yield [$format.'-ba-free', $format, 'BA-free', 'eu_business', 'DE', 'DE123456789', [$line('10', '120'), $line('1', '50', 'reduced', 'piece')]];
    }
})->skip(fn (): bool => (string) getenv('EINVOICE_SAMPLES') === '', 'only for the official validators (EINVOICE_SAMPLES)');
