<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Branding\Brand;
use App\Documents\Pdf;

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
