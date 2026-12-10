<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Branding\Brand;
use App\Documents\Pdf;
use App\Tenancy\TenantContext;

final class InvoicePdf
{
    public function __construct(
        private readonly Pdf $pdf,
        private readonly Brand $brand,
    ) {}

    /** The issued document, with its sealed words and look. */
    public function render(Invoice $invoice): string
    {
        $content = $invoice->content();
        $format = $content['format'] ?? null;
        // Invoices issued before the designs keep the look they had (BL-067).
        $design = is_array($content['design'] ?? null) ? $content['design'] : [];
        $layout = in_array($design['layout'] ?? null, Seller::LAYOUTS, true) ? $design['layout'] : 'classic';
        $accent = is_string($design['accent'] ?? null) && Brand::isColor($design['accent']) ? $design['accent'] : Seller::ACCENT;
        // The brand color as text only where it reads on white; otherwise the default (FIN-17).
        $textAccent = Brand::readableOn($accent) === '#ffffff' ? $accent : Seller::ACCENT;
        // The tenant logo, embedded: the PDF library never fetches a URL (PRD-INV-18). Not on
        // documents issued before the designs, which had none (FIN-19).
        $image = $design === [] ? null : $this->brand->logoImage();
        $logo = $image === null ? null : "data:{$image['mime']};base64,".base64_encode($image['bytes']);

        return $this->pdf->render('invoices::invoice', ['i' => $content, 'layout' => $layout, 'accent' => $accent, 'textAccent' => $textAccent, 'onAccent' => Brand::readableOn($accent), 'logo' => $logo], $invoice->locale, (string) $invoice->number, is_array($content['labels'] ?? null) ? $content['labels'] : [], is_string($format) ? $format : null, self::embedded($content));
    }

    /**
     * A sample in the chosen design with the own seller data and a made-up
     * customer and line (BL-071), so the look can be checked before the first
     * invoice. No number, nothing stored; the rate is only an example.
     */
    public function sample(string $locale): string
    {
        $seller = app(Seller::class);
        $data = $seller->data();
        $tenant = app(TenantContext::class)->current();
        $today = now($tenant->timezone)->toDateString();
        $labels = $this->pdf->labels(['invoices:document.', 'invoices:unit.', 'invoices:sample.'], $locale);
        $word = fn (string $key): string => $labels["invoices:sample.{$key}"] ?? $key;
        $rate = ['BA' => 170000, 'DE' => 190000][$data['country']] ?? 0;
        $net = 40000;
        $tax = intdiv($net * $rate + 500000, 1000000);
        $content = [
            'kind' => 'invoice', 'number' => $word('number'), 'issue_date' => $today, 'due_date' => now($tenant->timezone)->addDays(14)->toDateString(),
            'service_from' => $today, 'service_to' => $today, 'currency' => $tenant->base_currency, 'locale' => $locale, 'seller' => $data,
            'buyer' => ['name' => $word('customer'), 'number' => 'K-00001', 'address' => ['line1' => $word('street'), 'line2' => null, 'postal_code' => '00000', 'city' => $word('city'), 'country_code' => $data['country']], 'tax' => ['tax_number' => '', 'vat_id' => '']],
            'lines' => [['position' => 1, 'description' => $word('line'), 'minutes' => 480, 'quantity' => null, 'unit' => 'hour', 'unit_price' => '50.00', 'net_minor' => $net, 'rate_ppm' => $rate]],
            'groups' => $rate === 0 ? [] : [['rate_ppm' => $rate, 'net_minor' => $net, 'tax_minor' => $tax]],
            'net_minor' => $net, 'tax_minor' => $tax, 'gross_minor' => $net + $tax, 'notices' => [], 'labels' => $labels,
        ];
        $design = $seller->design();
        $textAccent = Brand::readableOn($design['accent']) === '#ffffff' ? $design['accent'] : Seller::ACCENT;
        $image = $this->brand->logoImage();
        $logo = $image === null ? null : "data:{$image['mime']};base64,".base64_encode($image['bytes']);

        return $this->pdf->render('invoices::invoice', ['i' => $content, 'layout' => $design['layout'], 'accent' => $design['accent'], 'textAccent' => $textAccent, 'onAccent' => Brand::readableOn($design['accent']), 'logo' => $logo], $locale, $word('number'), $labels, $this->pdf->format($locale)->locale);
    }

    /**
     * The XML that travels inside the PDF (ZUGFeRD); an XRechnung is a file of its own.
     *
     * @param  array<array-key, mixed>  $content
     */
    private static function embedded(array $content): ?string
    {
        $xml = $content['xml'] ?? null;

        return is_string($xml) && is_array($content['buyer'] ?? null) && ($content['buyer']['einvoice_format'] ?? null) === 'zugferd' ? $xml : null;
    }
}
