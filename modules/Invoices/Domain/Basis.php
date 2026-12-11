<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Branding\Brand;
use App\Domain\Money\Amount;
use App\Domain\Tax\TaxCase;
use App\Domain\Tax\TaxContext;
use App\Domain\Tax\TaxEngine;
use App\Domain\Tax\TaxReviewRequired;
use App\Domain\Tax\TaxTotals;
use Modules\Invoices\Contracts\DocumentBasis;

final class Basis implements DocumentBasis
{
    public function __construct(private readonly Seller $seller, private readonly TaxEngine $tax, private readonly Brand $brand, private readonly SalesTaxes $salesTaxes) {}

    public function seller(): array
    {
        return $this->seller->data();
    }

    public function colors(): array
    {
        $accent = $this->seller->design()['accent'];
        $on = Brand::readableOn($accent);

        // As on invoices: the brand color as text only where it reads on white (FIN-17).
        return ['accent' => $accent, 'text_accent' => $on === '#ffffff' ? $accent : Seller::ACCENT, 'on_accent' => $on];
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
        $seller = $this->seller->data();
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
                $notices[] = $d->case->notice();
                if ($d->case === TaxCase::BaExportService && $d->category === 'AE' && $customer['country_code'] !== 'DE') {
                    $notices[] = 'invoices:legal_notice.reverse_charge';
                }
                if (($d->case === TaxCase::BaExportService && $customer['country_code'] === 'DE') || $d->case === TaxCase::EuB2bReverseCharge) {
                    $notices[] = 'invoices:legal_notice.reverse_charge_de';
                }
            }
        } catch (TaxReviewRequired) {
            return null;
        }
        // The discount is rounded once on the whole sum and split by the largest remainder (ADR-0004 2.2).
        $left = Amount::share(array_sum(array_column($sums, 'net_minor')), $discountPpm);
        $shares = array_map(fn (array $s): int => intdiv($s['net_minor'] * $discountPpm, 1_000_000), $sums);
        $rest = array_map(fn (array $s): int => $s['net_minor'] * $discountPpm % 1_000_000, $sums);
        arsort($rest);
        foreach (array_slice(array_keys($rest), 0, $left - array_sum($shares)) as $class) {
            $shares[$class]++;
        }
        foreach ($sums as $class => $sum) {
            $decided[] = ['decision' => $sum['decision'], 'net_minor' => -$shares[$class]];
        }
        $totals = TaxTotals::of($decided);

        return ['groups' => $totals->groups, 'net_minor' => $totals->netMinor, 'tax_minor' => $totals->taxMinor, 'notices' => array_values(array_unique(array_filter($notices)))];
    }
}
