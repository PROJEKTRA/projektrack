<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Branding\Brand;
use App\Documents\Pdf;
use App\Settings\Settings;
use App\Tenancy\TenantContext;

/**
 * The issuing company, from Settings > Invoicing and the tenant.
 */
final class Seller
{
    /** Document layouts; the first is the one of invoices issued before there was a choice. */
    public const array LAYOUTS = ['classic', 'modern', 'business', 'custom'];

    /** The color of the document without a brand color of its own. */
    public const string ACCENT = '#0e285c';

    public function __construct(
        private readonly Settings $settings,
        private readonly TenantContext $tenant,
        private readonly Brand $brand,
        private readonly VatStatus $vat,
        private readonly DocumentLooks $looks,
    ) {}

    /**
     * @param  string|null  $on  the day (Y-m-d) whose VAT status counts; today without one
     * @return array{register_number?: string, register_court?: string, directors?: string, name: string, street: string, postal_code: string, city: string, region: string, country: string, tax_number: string, vat_id: string, vat_status: string, bank: string, iban: string, bic: string, contact: string, contact_name: string, contact_phone: string, contact_email: string}
     */
    public function data(?string $on = null): array
    {
        $get = function (string $key): string {
            $value = $this->settings->get("invoices.{$key}");

            return is_string($value) ? trim($value) : '';
        };

        // Register data and directors are part of the sealed seller only when filled in: documents of a seller without them stay as they were.
        $legal = array_filter(['register_number' => $get('register_number'), 'register_court' => $get('register_court'), 'directors' => $get('directors')], fn (string $value): bool => $value !== '');

        return [
            'name' => $get('legal_name'), 'street' => $get('street'), 'postal_code' => $get('postal_code'), 'city' => $get('city'), 'region' => $get('region'), 'country' => $this->tenant->current()->country_code,
            'tax_number' => $get('tax_number'), 'vat_id' => $get('vat_id'), 'vat_status' => $this->vat->on($on), 'bank' => $get('bank'), 'iban' => $get('iban'), 'bic' => $get('bic'), 'contact' => $get('contact'), 'contact_name' => $get('contact_name'), 'contact_phone' => $get('contact_phone'), 'contact_email' => $get('contact_email'),
            ...$legal,
        ];
    }

    /**
     * The register data and the managing directors as lines of the document, in its language: the same words on
     * invoice, quote and Word file. Empty when the seller filled in none.
     *
     * @param  array<array-key, mixed>  $seller
     * @param  callable(string): string  $t
     * @return list<string>
     */
    public static function registry(array $seller, callable $t): array
    {
        $lines = [];
        foreach (['register_number', 'register_court', 'directors'] as $key) {
            $value = $seller[$key] ?? null;
            if (is_string($value) && $value !== '') {
                $lines[] = $t("invoices:document.{$key}").': '.$value;
            }
        }

        return $lines;
    }

    /**
     * The look of the document (BL-067): the chosen layout, the color and the
     * other choices of the design, sealed with each invoice. The required
     * content is the same in every design. The look of the draft or of its customer
     * comes first (S-1853). For another document type with its own
     * look (S-1704) those choices replace the ones of invoices; it has no layouts,
     * so its logo position always applies, as in the custom layout.
     *
     * @return array{layout: string, accent: string, font?: string, size?: string, logo_position?: string, logo_size?: string, address_position?: string, payment_qr?: string, payment_qr_file?: string, columns?: list<string>, intro?: string, outro?: string, header_line?: string, footer_line?: string}
     */
    public function design(string $document = 'invoices', ?string $companyId = null, ?string $lookId = null): array
    {
        $layout = $this->settings->get('invoices.design');
        $design = InvoiceDesign::current();
        $options = InvoiceDesign::clean($design->options);
        $own = $this->looks->nearest($companyId, $lookId);
        $chosen = $own['layout'] ?? 'custom';
        unset($own['layout']);
        if ($own !== null || ($own = $design->own($document)) !== null) {
            // The choices of InvoiceDesign::OWN; an empty header or footer takes that of the company.
            unset($options['color'], $options['font'], $options['size'], $options['logo_position'], $options['logo_size']);
            $options = [...$options, ...$own];
            $layout = $document === 'invoices' ? $chosen : 'custom';
        }
        $accent = $options['color'] ?? $this->brand->current()['primaryColor'];
        unset($options['color']);

        return ['layout' => in_array($layout, self::LAYOUTS, true) ? $layout : 'classic', 'accent' => $accent ?? self::ACCENT, ...$options];
    }

    /**
     * Whether the seller data an invoice needs are filled in, as the preview
     * checks them (Invoices::preview): name, address, a tax number or VAT id,
     * and in BiH the PDV number when registered. For Getting started (BL-071).
     */
    public function complete(): bool
    {
        $s = $this->data();

        return $s['name'] !== '' && $s['street'] !== '' && $s['postal_code'] !== '' && $s['city'] !== ''
            && ($s['tax_number'] !== '' || $s['vat_id'] !== '' || $s['country'] === 'US')
            && ! ($s['country'] === 'BA' && $s['vat_status'] === 'registered' && $s['vat_id'] === '');
    }

    /**
     * The words of the document as they are sealed with it. Sellers in the United
     * States say "Sales tax", "EIN" and "Credit memo" (PRD-US-03).
     *
     * @param  list<string>  $more  prefixes besides those of the document
     * @return array<string, string>
     */
    public function labels(Pdf $pdf, string $locale, array $more = []): array
    {
        $labels = $pdf->labels(['invoices:document.', 'invoices:unit.', ...$more], $locale);
        if ($this->tenant->current()->country_code === 'US') {
            foreach ($pdf->labels(['invoices:document_us.'], $locale) as $id => $text) {
                $labels[str_replace('document_us.', 'document.', $id)] = $text;
            }
        }

        return $labels;
    }

    /**
     * How to pay and what a late payment costs, printed below the totals when filled in.
     *
     * @return array{remittance?: string, late_fee?: string}
     */
    public function payment(): array
    {
        $texts = [];
        foreach (['remittance', 'late_fee'] as $key) {
            $value = $this->settings->get("invoices.{$key}");
            if (is_string($value) && trim($value) !== '') {
                $texts[$key] = trim($value);
            }
        }

        return $texts;
    }

    /** Who bears the costs of a bank transfer on a new draft; null states nothing (S-1707). */
    public function bankCharges(): ?string
    {
        $value = $this->settings->get('invoices.bank_charges');

        return is_string($value) ? $value : null;
    }

    public function textsConfirmed(): bool
    {
        return $this->settings->get('invoices.legal_texts_confirmed') === true;
    }

    /**
     * Prefix and first number of a series (BL-031): 'invoice' or 'cancellation' (with credit notes).
     *
     * @return array{prefix: string, start: int, startYear: int|null, pattern: string|null}
     */
    public function series(string $type): array
    {
        $key = $type === 'invoice' ? 'number' : 'cancellation';
        $prefix = $this->settings->get("invoices.{$key}_prefix");
        $start = $this->settings->get("invoices.{$key}_start");
        $year = $this->settings->get('invoices.number_start_year');
        $pattern = $this->settings->get("invoices.{$key}_pattern");

        return ['prefix' => is_string($prefix) && $prefix !== '' ? $prefix : ($type === 'invoice' ? 'INV' : 'CN'), 'start' => is_int($start) && $start > 0 ? $start : 1, 'startYear' => is_int($year) ? $year : null, 'pattern' => is_string($pattern) && $pattern !== '' ? $pattern : null];
    }
}
