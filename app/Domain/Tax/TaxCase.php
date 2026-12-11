<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Domain\Tax;

/**
 * Tax cases of ADR-0004 section 5 that are built. The legal notices still need
 * the confirmation of an accountant (A-04).
 */
enum TaxCase: string
{
    case DeStandard = 'DE_DOMESTIC_STANDARD';
    case DeReduced = 'DE_DOMESTIC_REDUCED';
    case EuB2bReverseCharge = 'EU_B2B_REVERSE_CHARGE';
    case NonEuB2bOutsideScope = 'NON_EU_B2B_OUTSIDE_SCOPE';
    case EuB2cSellerCountry = 'EU_B2C_SELLER_COUNTRY';
    case DeSmallBusiness = 'DE_SMALL_BUSINESS';
    case Exempt = 'EXEMPT';
    case BaStandard = 'BA_DOMESTIC_STANDARD';
    case BaExportService = 'BA_EXPORT_SERVICE_B2B';
    case BaNotRegistered = 'BA_NOT_REGISTERED';
    case UsSalesTax = 'US_SALES_TAX';
    case UsNotTaxable = 'US_NOT_TAXABLE';
    case UsExempt = 'US_EXEMPT_CUSTOMER';
    case UsNoNexus = 'US_NO_NEXUS';
    case UsNotCollecting = 'US_NOT_COLLECTING';
    case UsOutside = 'US_OUTSIDE';

    /** Identifier of the notice printed on the document, if any. */
    public function notice(): ?string
    {
        return match ($this) {
            self::EuB2bReverseCharge => 'invoices:legal_notice.reverse_charge',
            self::NonEuB2bOutsideScope => 'invoices:legal_notice.outside_scope_de',
            self::DeSmallBusiness => 'invoices:legal_notice.small_business_de',
            self::BaExportService => 'invoices:legal_notice.ba_export_service',
            self::BaNotRegistered => 'invoices:legal_notice.ba_not_registered',
            self::Exempt => 'invoices:legal_notice.exempt',
            self::UsExempt => 'invoices:legal_notice.us_exempt',
            default => null,
        };
    }
}
