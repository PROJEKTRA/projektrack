<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Branding\Brand;
use App\Documents\Pdf;
use App\Domain\Money\Amount;
use App\Domain\Tax\TaxContext;
use App\Domain\Tax\TaxEngine;
use App\Domain\Tax\TaxReviewRequired;
use App\Domain\Tax\TaxTotals;
use Modules\Invoices\Contracts\DocumentBasis;

final class Basis implements DocumentBasis
{
    public function __construct(private readonly Seller $seller, private readonly TaxEngine $tax, private readonly Brand $brand, private readonly SalesTaxes $salesTaxes, private readonly Pdf $pdf, private readonly DocumentLooks $looks) {}

    public function seller(?string $on = null): array
    {
        return $this->seller->data($on);
    }

    public function colors(string $document = 'invoices', ?string $companyId = null, ?string $lookId = null): array
    {
        $accent = $this->seller->design($document, $companyId, $lookId)['accent'];
        $on = Brand::readableOn($accent);

        // As on invoices: the brand color as text only where it reads on white (FIN-17).
        return ['accent' => $accent, 'text_accent' => $on === '#ffffff' ? $accent : Seller::ACCENT, 'on_accent' => $on];
    }

    public function design(string $document = 'invoices', ?string $companyId = null, ?string $lookId = null): array
    {
        $chosen = $this->seller->design($document, $companyId, $lookId);
        $design = [];
        if (isset($chosen['font'], InvoicePdf::FONTS[$chosen['font']])) {
            $design['font'] = InvoicePdf::FONTS[$chosen['font']];
        }
        if (isset($chosen['size'])) {
            $design['size'] = $chosen['size'] === 'small' ? 8 : 10;
        }
        // The design page offers the position with the custom layout only, and only that invoice follows it.
        if ($chosen['layout'] === 'custom' && in_array($position = $chosen['logo_position'] ?? null, ['center', 'end'], true)) {
            $design['logo_position'] = $position;
        }
        if (isset($chosen['logo_size'])) {
            $design['logo_height'] = $chosen['logo_size'] === 'small' ? 10 : 24;
        }
        $design += array_intersect_key($chosen, ['header_line' => true, 'footer_line' => true]);

        return $design;
    }

    public function lookChoice(string $companyId, ?string $lookId, string $url): ?array
    {
        return $this->looks->ofDraft($companyId, $lookId, $url);
    }

    public function knownLook(mixed $id): ?string
    {
        return $this->looks->known($id);
    }

    public function footerLabels(string $locale): array
    {
        $ids = ['tax_number', 'vat_id', 'bank', 'iban', 'bic', 'register_number', 'register_court', 'directors'];

        return array_intersect_key($this->seller->labels($this->pdf, $locale), array_flip(array_map(fn (string $id): string => "invoices:document.{$id}", $ids)));
    }

    public function logo(): ?string
    {
        $image = $this->brand->logoImage();

        return $image === null ? null : "data:{$image['mime']};base64,".base64_encode($image['bytes']);
    }

    public function tax(?array $customer, array $lines, int $discountPpm, string $date, ?array $address = null, string $companyId = ''): ?array
    {
        if ($customer === null) {
            return null;
        }
        $seller = $this->seller->data($date);
        $place = $seller['country'] === 'US' ? $this->salesTaxes->at($address, $companyId, $date) : null;
        $decided = [];
        $notices = [];
        $sums = [];
        try {
            foreach ($lines as $line) {
                $d = $this->tax->decide(new TaxContext($seller['country'], $seller['vat_status'], $customer['country_code'], $customer['tax_status'], ($customer['vat_id'] ?? '') !== '', $line['rate_class'], $date, $place));
                $decided[] = ['decision' => $d, 'net_minor' => $line['net_minor']];
                $sums[$line['rate_class']] = ['decision' => $d, 'net_minor' => ($sums[$line['rate_class']]['net_minor'] ?? 0) + $line['net_minor']];
                // The same notices as on the invoice that follows (Invoices::preview()).
                array_push($notices, ...TaxEngine::notices($d, $customer['country_code'], $customer['tax_status']));
            }
        } catch (TaxReviewRequired) {
            return null;
        }
        // The discount is rounded once on the whole sum and split by the largest remainder (ADR-0004 2.2).
        foreach (Amount::discountParts(array_map(fn (array $s): int => $s['net_minor'], $sums), $discountPpm) as $class => $share) {
            $decided[] = ['decision' => $sums[$class]['decision'], 'net_minor' => -$share];
        }
        $totals = TaxTotals::of($decided);

        return ['groups' => $totals->groups, 'net_minor' => $totals->netMinor, 'tax_minor' => $totals->taxMinor, 'notices' => array_values(array_unique($notices))];
    }
}
