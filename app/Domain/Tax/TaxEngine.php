<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Domain\Tax;

/**
 * Decision table of ADR-0004 section 6 for sellers in Germany, in Bosnia
 * and Herzegovina and in the United States (sales tax), general services. First match wins; without a match the
 * result is a refusal, never a guess.
 */
final class TaxEngine
{
    public const string VERSION = '2026.3';

    private const array EU = ['AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK'];

    /** country => rate class => [valid from, ppm], newest first */
    private const array RATES = [
        'DE' => ['standard' => [['2021-01-01', 190000]], 'reduced' => [['2021-01-01', 70000]]],
        'BA' => ['standard' => [['2006-01-01', 170000]]],
    ];

    /** Countries whose addresses are complete only with a postal code. */
    public static function needsPostalCode(string $country): bool
    {
        return $country === 'BA' || (in_array($country, self::EU, true) && $country !== 'IE');
    }

    /** @return list<string> classes a line may have for a seller of the country */
    public static function rateClasses(string $sellerCountry): array
    {
        return $sellerCountry === 'US' ? ['standard', 'goods', 'exempt'] : ['standard', 'reduced'];
    }

    /** The currency a document with tax is issued in. */
    public static function taxCurrency(string $sellerCountry): string
    {
        return match ($sellerCountry) {
            'BA' => 'BAM',
            'US' => 'USD',
            default => 'EUR',
        };
    }

    /** @return list<TaxCase> cases a person may choose for a seller of the country */
    public static function choices(string $sellerCountry): array
    {
        return match ($sellerCountry) {
            'DE' => [TaxCase::DeStandard, TaxCase::DeReduced, TaxCase::EuB2bReverseCharge, TaxCase::NonEuB2bOutsideScope, TaxCase::EuB2cSellerCountry],
            'BA' => [TaxCase::BaStandard, TaxCase::BaExportService],
            'US' => [TaxCase::UsSalesTax, TaxCase::UsNotTaxable],
            default => [],
        };
    }

    /** The decision for a case a person chose; its rate is still the one of the country. */
    public function chosen(TaxCase $case, TaxContext $c): TaxDecision
    {
        if (! in_array($case, self::choices($c->sellerCountry), true)) {
            throw new TaxReviewRequired('seller_country');
        }
        // Who may not charge VAT cannot choose to, and reverse charge names the recipient.
        if ($c->sellerStatus !== 'registered') {
            throw new TaxReviewRequired('seller_status');
        }
        $liableRecipient = $case === TaxCase::EuB2bReverseCharge || ($case === TaxCase::BaExportService && in_array($c->customerCountry, self::EU, true));
        if ($liableRecipient && ! $c->customerHasVatId) {
            throw new TaxReviewRequired('vat_id_missing');
        }
        $rule = $c->sellerCountry.'.override';

        return match ($case) {
            TaxCase::DeReduced => $this->taxed(new TaxContext($c->sellerCountry, $c->sellerStatus, $c->customerCountry, $c->customerStatus, $c->customerHasVatId, 'reduced', $c->date), $case, $rule),
            TaxCase::DeStandard, TaxCase::EuB2cSellerCountry, TaxCase::BaStandard => $this->taxed(new TaxContext($c->sellerCountry, $c->sellerStatus, $c->customerCountry, $c->customerStatus, $c->customerHasVatId, 'standard', $c->date), $case, $rule),
            TaxCase::EuB2bReverseCharge => $this->free($case, 'AE', $rule),
            TaxCase::UsSalesTax => $this->salesTax($c->salesTax ?? throw new TaxReviewRequired('us_state'), $rule),
            TaxCase::BaExportService => $this->free($case, in_array($c->customerCountry, self::EU, true) ? 'AE' : 'O', $rule),
            default => $this->free($case, 'O', $rule),
        };
    }

    public function decide(TaxContext $c): TaxDecision
    {
        $abroad = $c->customerCountry !== $c->sellerCountry;
        $eu = in_array($c->customerCountry, self::EU, true);
        // The status has to fit the country: a wrong one decides nothing.
        $fits = match ($c->customerStatus) {
            'private' => true,
            'domestic' => ! $abroad,
            'eu_business' => $abroad && $eu,
            'non_eu_business' => $abroad && ! $eu,
            'exempt', 'public_sector' => ! $abroad || ($eu && $c->customerHasVatId),
            default => false,
        };
        if (! $fits) {
            throw new TaxReviewRequired('customer_status');
        }
        $business = $c->customerStatus !== 'private';

        return match ($c->sellerCountry) {
            'DE' => $this->germany($c, $business),
            'BA' => $this->bosnia($c, $business),
            'US' => $this->unitedStates($c),
            default => throw new TaxReviewRequired('seller_country'),
        };
    }

    private function germany(TaxContext $c, bool $business): TaxDecision
    {
        $eu = in_array($c->customerCountry, self::EU, true);

        return match (true) {
            $c->sellerStatus === 'small_business' => $this->free(TaxCase::DeSmallBusiness, 'E', 'DE.02'),
            $c->sellerStatus !== 'registered' => throw new TaxReviewRequired('seller_status'),
            $c->rateClass === 'exempt' => $this->free(TaxCase::Exempt, 'E', 'DE.03'),
            $c->customerCountry === 'DE' => $this->taxed($c, $c->rateClass === 'reduced' ? TaxCase::DeReduced : TaxCase::DeStandard, 'DE.04'),
            $eu && $business && $c->customerHasVatId => $this->free(TaxCase::EuB2bReverseCharge, 'AE', 'DE.05'),
            $eu && $business => throw new TaxReviewRequired('vat_id_missing'),
            $eu => $this->taxed($c, TaxCase::EuB2cSellerCountry, 'DE.07'),
            $business => $this->free(TaxCase::NonEuB2bOutsideScope, 'O', 'DE.08'),
            // Private persons outside the EU: the place of supply depends on the kind of service.
            default => throw new TaxReviewRequired('private_outside_eu'),
        };
    }

    private function bosnia(TaxContext $c, bool $business): TaxDecision
    {
        // A service to a business in the EU is taxed there by the recipient, whether or not the seller
        // is in the VAT system here; the e-invoice then names the recipient by the VAT ID (BR-AE-02).
        $liableRecipient = $business && $c->customerHasVatId && in_array($c->customerCountry, self::EU, true);

        return match (true) {
            $c->sellerStatus === 'not_registered' => $this->free(TaxCase::BaNotRegistered, $liableRecipient ? 'AE' : 'O', 'BA.11'),
            $c->sellerStatus !== 'registered' => throw new TaxReviewRequired('seller_status'),
            $c->rateClass !== 'standard' => throw new TaxReviewRequired('rate_class'),
            $c->customerCountry === 'BA' => $this->taxed($c, TaxCase::BaStandard, 'BA.12'),
            // Free of tax only for a recipient who is shown to be a business: in the EU by the VAT ID (S-1791).
            $business && ! $c->customerHasVatId && in_array($c->customerCountry, self::EU, true) => throw new TaxReviewRequired('vat_id_missing'),
            $business => $this->free(TaxCase::BaExportService, in_array($c->customerCountry, self::EU, true) ? 'AE' : 'O', 'BA.13'),
            // Needs the accountant (ADR-0004 row 14).
            default => throw new TaxReviewRequired('private_abroad'),
        };
    }

    public static function inEu(string $country): bool
    {
        return in_array($country, self::EU, true);
    }

    /**
     * Every notice of a decision, the same on quotes and invoices.
     *
     * @return list<string>
     */
    public static function notices(TaxDecision $d, string $customerCountry, string $customerStatus): array
    {
        // Outside the VAT system, a service to a business abroad still says where it is taxed.
        $unregistered = $d->case === TaxCase::BaNotRegistered && $customerCountry !== 'BA' && $customerStatus !== 'private';
        // Where a business recipient in the EU is liable. Germany also has its own wording (section 14a(5) UStG), which
        // a German document prints (noticesIn).
        // Without the VAT ID the document does not say so (BR-AE-02), whatever the case.
        $liable = in_array($d->case, [TaxCase::BaExportService, TaxCase::BaNotRegistered], true) && $d->category === 'AE';
        $german = $d->case === TaxCase::EuB2bReverseCharge || ($liable && $customerCountry === 'DE');

        return array_values(array_filter([
            $d->case->notice(),
            $unregistered ? 'invoices:legal_notice.ba_export_service' : null,
            $liable ? 'invoices:legal_notice.reverse_charge' : null,
            $german ? 'invoices:legal_notice.reverse_charge_de' : null,
        ]));
    }

    /**
     * The languages the legal notes of a document are written in. A seller in Bosnia and Herzegovina writes
     * them in Bosnian and English, the language of the document first; a German document in German, with
     * the Bosnian beside it (accountant, 16. and 22.12.2026). Every other seller in the document's language.
     *
     * @return list<string>
     */
    public static function noticeLanguages(string $sellerCountry, string $locale): array
    {
        return match (true) {
            $sellerCountry !== 'BA' => [$locale],
            $locale === 'bs' => ['bs', 'en'],
            $locale === 'de' => ['de', 'bs'],
            default => ['en', 'bs'],
        };
    }

    /**
     * The German wording of section 14a(5) UStG belongs on a German document. A seller in Bosnia and
     * Herzegovina leaves it off other documents, which carry the same note in their own languages.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public static function noticesIn(array $ids, string $sellerCountry, string $locale): array
    {
        if ($sellerCountry !== 'BA' || $locale === 'de' || ! in_array('invoices:legal_notice.reverse_charge', $ids, true)) {
            return $ids;
        }

        return array_values(array_diff($ids, ['invoices:legal_notice.reverse_charge_de']));
    }

    /**
     * Sales tax follows the place of the customer. Collected only in states
     * where the seller has nexus; services only where the state taxes them.
     */
    private function unitedStates(TaxContext $c): TaxDecision
    {
        $place = $c->salesTax;

        return match (true) {
            $c->customerCountry !== 'US' => $this->free(TaxCase::UsOutside, 'O', 'US.01'),
            $c->sellerStatus === 'not_registered' => $this->free(TaxCase::UsNotCollecting, 'O', 'US.02'),
            $c->sellerStatus !== 'registered' => throw new TaxReviewRequired('seller_status'),
            $place === null => throw new TaxReviewRequired('us_state'),
            ! $place->nexus => $this->free(TaxCase::UsNoNexus, 'O', 'US.03'),
            $c->rateClass === 'exempt', $c->rateClass === 'standard' && ! $place->services => $this->free(TaxCase::UsNotTaxable, 'O', 'US.04'),
            ! in_array($c->rateClass, self::rateClasses('US'), true) => throw new TaxReviewRequired('rate_class'),
            $place->certificate => $this->free(TaxCase::UsExempt, 'E', 'US.05'),
            // Exempt customers are exempt with a certificate only; without one the seller owes the tax.
            in_array($c->customerStatus, ['exempt', 'public_sector'], true) => throw new TaxReviewRequired('certificate_missing'),
            default => $this->salesTax($place, 'US.06'),
        };
    }

    private function salesTax(SalesTax $place, string $rule): TaxDecision
    {
        if (! $place->nexus) {
            throw new TaxReviewRequired('us_state');
        }

        return new TaxDecision(TaxCase::UsSalesTax, $place->ratePpm(), 'S', $rule.'@'.self::VERSION, $place->parts);
    }

    private function free(TaxCase $case, string $category, string $rule): TaxDecision
    {
        return new TaxDecision($case, 0, $category, $rule.'@'.self::VERSION);
    }

    private function taxed(TaxContext $c, TaxCase $case, string $rule): TaxDecision
    {
        foreach (self::RATES[$c->sellerCountry][$c->rateClass] ?? [] as [$from, $ppm]) {
            if ($from <= $c->date) {
                return new TaxDecision($case, $ppm, 'S', $rule.'@'.self::VERSION);
            }
        }

        throw new TaxReviewRequired('rate_class');
    }
}
