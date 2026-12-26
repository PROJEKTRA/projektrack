<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Domain;

use App\Domain\Money\Amount;
use App\Support\BoundedPdfParser;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Brick\Money\Money;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Element;
use Smalot\PdfParser\Header;
use Smalot\PdfParser\PDFObject;
use Throwable;

/**
 * Reads an e-invoice of EN 16931: CII (ZUGFeRD, Factur-X, XRechnung) and UBL,
 * as XML or inside a PDF. The file comes from strangers: no external entities,
 * no document types, no network, and limits for size and lines. Amounts are
 * decimal strings turned into minor units, never floats; those of a credit
 * note are negative.
 *
 * @phpstan-type Party array{name: string, vat_id: string, tax_number: string, address: string, country: string, email: string, iban: string}
 * @phpstan-type Line array{position: string, description: string, quantity: string, unit: string, unit_price: string, net_minor: int, rate: string}
 * @phpstan-type Parsed array{syntax: string, profile: string, kind: string, number: string, issue_date: string, due_date: string|null, service_from: string|null, service_to: string|null, currency: string, seller: Party, buyer: Party, references: array{buyer: string, order: string, contract: string, project: string}, notes: list<string>, terms: string, lines: list<Line>, taxes: list<array{category: string, rate: string, net_minor: int, tax_minor: int, reason: string}>, lines_minor: int, allowance_minor: int, charge_minor: int, net_minor: int, tax_minor: int, gross_minor: int, paid_minor: int, due_minor: int}
 */
final class InvoiceReader
{
    private const int MAX_LINES = 2000;

    /** Bytes one stream of a PDF may unpack to. */
    private const int MAX_STREAM = 32 * 1024 * 1024;

    /** Bytes all streams of a PDF may unpack to. */
    private const int MAX_STREAMS = 64 * 1024 * 1024;

    private const int MAX_XML = 10 * 1024 * 1024;

    /** Tags and attributes: each takes far more memory than its few bytes. */
    private const int MAX_NODES = 200_000;

    private const string CII = 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100';

    private const string UBL = 'urn:oasis:names:specification:ubl:schema:xsd:';

    /** Names of the XML inside a PDF (ZUGFeRD 2, Factur-X, XRechnung). */
    private const array EMBEDDED = ['factur-x.xml', 'zugferd-invoice.xml', 'xrechnung.xml'];

    /** Types of UNTDID 1001 that give money back. */
    private const array CREDITS = ['81', '83', '261', '262', '296', '308', '381', '396', '420', '458', '502', '503', '532'];

    private DOMXPath $xpath;

    private string $currency = '';

    private int $sign = 1;

    /**
     * @return Parsed
     *
     * @throws Unreadable
     */
    public function read(string $bytes): array
    {
        $document = $this->load(str_starts_with(ltrim(substr($bytes, 0, 1024)), '%PDF') ? EmbeddedPdfParser::within(fn (): string => $this->embedded($bytes)) : $bytes);
        $root = $document->documentElement;
        $this->xpath = new DOMXPath($document);
        $this->sign = 1;

        return match (true) {
            $root === null => throw new Unreadable('not_einvoice'),
            $root->namespaceURI === self::CII && $root->localName === 'CrossIndustryInvoice' => $this->cii($root),
            $root->namespaceURI === self::UBL.'Invoice-2' && $root->localName === 'Invoice',
            $root->namespaceURI === self::UBL.'CreditNote-2' && $root->localName === 'CreditNote' => $this->ubl($root),
            default => throw new Unreadable('not_einvoice'),
        };
    }

    /**
     * What does not add up, for a person to look at. An invoice is taken in any case.
     *
     * @param  Parsed  $i
     * @return list<string>
     */
    public static function problems(array $i): array
    {
        return array_keys(array_filter([
            'lines' => array_sum(array_column($i['lines'], 'net_minor')) !== $i['lines_minor'],
            'totals' => $i['net_minor'] !== $i['lines_minor'] - $i['allowance_minor'] + $i['charge_minor'] || $i['gross_minor'] !== $i['net_minor'] + $i['tax_minor'],
            'taxes' => array_sum(array_column($i['taxes'], 'tax_minor')) !== $i['tax_minor'],
            // A credit note has nothing to pay.
            'due_date' => $i['due_date'] === null && $i['kind'] === 'invoice',
            // What was billed before may be booked already.
            'prepaid' => $i['paid_minor'] !== 0,
        ]));
    }

    private function load(string $xml): DOMDocument
    {
        if (strlen($xml) > self::MAX_XML || substr_count($xml, '<') + substr_count($xml, '=') > self::MAX_NODES) {
            throw new Unreadable('too_long');
        }
        $document = new DOMDocument;
        $before = libxml_use_internal_errors(true);
        try {
            // A document type is the way to entities; an e-invoice has none.
            if (stripos($xml, '<!DOCTYPE') !== false || $xml === '' || ! $document->loadXML($xml, LIBXML_NONET) || $document->doctype !== null) {
                throw new Unreadable('not_einvoice');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($before);
        }

        return $document;
    }

    /** The XML a PDF carries. */
    private function embedded(string $pdf): string
    {
        try {
            $config = new Config;
            $config->setDecodeMemoryLimit(self::MAX_STREAM);
            $config->setRetainImageContent(false);
            foreach ((new BoundedPdfParser($config, self::MAX_STREAMS))->parseContent($pdf)->getObjectsByType('Filespec') as $file) {
                if (! $file instanceof PDFObject) {
                    continue;
                }
                $name = self::content($file->get('F'));
                $streams = $file->get('EF');
                if ($name !== null && in_array(strtolower($name), self::EMBEDDED, true) && ($streams instanceof PDFObject || $streams instanceof Header)) {
                    $content = self::content($streams->get('F'));
                    if ($content !== null) {
                        return $content;
                    }
                }
            }
        } catch (Throwable) {
            // A PDF nobody can read carries no invoice either.
        }

        throw new Unreadable('no_xml');
    }

    private static function content(Element|Header|PDFObject $value): ?string
    {
        $content = $value instanceof Header ? null : $value->getContent();

        return is_string($content) ? $content : null;
    }

    /** @return Parsed */
    private function cii(DOMElement $root): array
    {
        $this->xpath->registerNamespace('rsm', self::CII);
        foreach (['ram' => 'ReusableAggregateBusinessInformationEntity', 'udt' => 'UnqualifiedDataType'] as $prefix => $name) {
            $this->xpath->registerNamespace($prefix, "urn:un:unece:uncefact:data:standard:{$name}:100");
        }
        $agreement = 'rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement';
        $settlement = 'rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement';
        $sum = "{$settlement}/ram:SpecifiedTradeSettlementHeaderMonetarySummation";
        $this->currency = $this->currency($this->text($root, "{$settlement}/ram:InvoiceCurrencyCode"));
        $gross = $this->text($root, "{$sum}/ram:GrandTotalAmount");
        $credit = in_array($this->text($root, 'rsm:ExchangedDocument/ram:TypeCode'), self::CREDITS, true);
        $this->sign = $credit && ! str_starts_with($gross, '-') ? -1 : 1;

        $lines = [];
        foreach ($this->nodes($root, 'rsm:SupplyChainTradeTransaction/ram:IncludedSupplyChainTradeLineItem') as $line) {
            $price = 'ram:SpecifiedLineTradeAgreement/ram:NetPriceProductTradePrice';
            $lines[] = [
                'position' => $this->short($line, 'ram:AssociatedDocumentLineDocument/ram:LineID'),
                'description' => $this->long(trim($this->text($line, 'ram:SpecifiedTradeProduct/ram:Name')."\n".$this->text($line, 'ram:SpecifiedTradeProduct/ram:Description'))),
                'quantity' => $this->decimal($this->text($line, 'ram:SpecifiedLineTradeDelivery/ram:BilledQuantity')), 'unit' => $this->short($line, 'ram:SpecifiedLineTradeDelivery/ram:BilledQuantity/@unitCode'),
                'unit_price' => $this->price($this->text($line, "{$price}/ram:ChargeAmount"), $this->text($line, "{$price}/ram:BasisQuantity")),
                'net_minor' => $this->minor($this->text($line, 'ram:SpecifiedLineTradeSettlement/ram:SpecifiedTradeSettlementLineMonetarySummation/ram:LineTotalAmount')),
                'rate' => $this->decimal($this->text($line, 'ram:SpecifiedLineTradeSettlement/ram:ApplicableTradeTax/ram:RateApplicablePercent')),
            ];
        }
        $taxes = [];
        foreach ($this->nodes($root, "{$settlement}/ram:ApplicableTradeTax") as $tax) {
            $taxes[] = ['category' => $this->short($tax, 'ram:CategoryCode'), 'rate' => $this->decimal($this->text($tax, 'ram:RateApplicablePercent')), 'net_minor' => $this->minor($this->text($tax, 'ram:BasisAmount')), 'tax_minor' => $this->minor($this->text($tax, 'ram:CalculatedAmount')), 'reason' => $this->long($this->text($tax, 'ram:ExemptionReason'))];
        }
        $party = fn (string $name): array => [
            'name' => $this->short($root, "{$agreement}/ram:{$name}/ram:Name"), 'vat_id' => $this->short($root, "{$agreement}/ram:{$name}/ram:SpecifiedTaxRegistration/ram:ID[@schemeID='VA']"),
            'tax_number' => $this->short($root, "{$agreement}/ram:{$name}/ram:SpecifiedTaxRegistration/ram:ID[@schemeID='FC']"),
            'address' => $this->joined($root, "{$agreement}/ram:{$name}/ram:PostalTradeAddress", ['ram:LineOne', 'ram:LineTwo', 'ram:LineThree', 'ram:PostcodeCode', 'ram:CityName', 'ram:CountryID']),
            'country' => strtoupper($this->short($root, "{$agreement}/ram:{$name}/ram:PostalTradeAddress/ram:CountryID")),
            'email' => $this->short($root, "{$agreement}/ram:{$name}/ram:DefinedTradeContact/ram:EmailURIUniversalCommunication/ram:URIID"), 'iban' => '',
        ];

        return $this->checked([
            'syntax' => 'cii', 'profile' => $this->short($root, 'rsm:ExchangedDocumentContext/ram:GuidelineSpecifiedDocumentContextParameter/ram:ID'), 'kind' => $credit ? 'credit_note' : 'invoice',
            'number' => $this->short($root, 'rsm:ExchangedDocument/ram:ID', 100), 'issue_date' => $this->date($this->text($root, 'rsm:ExchangedDocument/ram:IssueDateTime/udt:DateTimeString')) ?? '',
            'due_date' => $this->date($this->text($root, "{$settlement}/ram:SpecifiedTradePaymentTerms/ram:DueDateDateTime/udt:DateTimeString")),
            'service_from' => $this->date($this->text($root, "{$settlement}/ram:BillingSpecifiedPeriod/ram:StartDateTime/udt:DateTimeString")),
            'service_to' => $this->date($this->text($root, "{$settlement}/ram:BillingSpecifiedPeriod/ram:EndDateTime/udt:DateTimeString")) ?? $this->date($this->text($root, 'rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeDelivery/ram:ActualDeliverySupplyChainEvent/ram:OccurrenceDateTime/udt:DateTimeString')),
            'currency' => $this->currency,
            'seller' => [...$party('SellerTradeParty'), 'iban' => $this->short($root, "{$settlement}/ram:SpecifiedTradeSettlementPaymentMeans/ram:PayeePartyCreditorFinancialAccount/ram:IBANID")],
            'buyer' => $party('BuyerTradeParty'),
            'references' => ['buyer' => $this->short($root, "{$agreement}/ram:BuyerReference"), 'order' => $this->short($root, "{$agreement}/ram:BuyerOrderReferencedDocument/ram:IssuerAssignedID"), 'contract' => $this->short($root, "{$agreement}/ram:ContractReferencedDocument/ram:IssuerAssignedID"), 'project' => $this->short($root, "{$agreement}/ram:SpecifiedProcuringProject/ram:ID")],
            'notes' => $this->texts($root, 'rsm:ExchangedDocument/ram:IncludedNote/ram:Content'), 'terms' => $this->long($this->text($root, "{$settlement}/ram:SpecifiedTradePaymentTerms/ram:Description")),
            'lines' => $lines, 'taxes' => $taxes,
            'lines_minor' => $this->minor($this->text($root, "{$sum}/ram:LineTotalAmount")), 'allowance_minor' => $this->minor($this->text($root, "{$sum}/ram:AllowanceTotalAmount")), 'charge_minor' => $this->minor($this->text($root, "{$sum}/ram:ChargeTotalAmount")),
            'net_minor' => $this->minor($this->text($root, "{$sum}/ram:TaxBasisTotalAmount")),
            // The tax may stand in the currency of the books as well.
            'tax_minor' => $this->minor($this->text($root, "{$sum}/ram:TaxTotalAmount[@currencyID='{$this->currency}' or not(@currencyID)]")),
            'gross_minor' => $this->minor($gross), 'paid_minor' => $this->minor($this->text($root, "{$sum}/ram:TotalPrepaidAmount")), 'due_minor' => $this->minor($this->text($root, "{$sum}/ram:DuePayableAmount")),
        ]);
    }

    /** @return Parsed */
    private function ubl(DOMElement $root): array
    {
        $this->xpath->registerNamespace('cac', self::UBL.'CommonAggregateComponents-2');
        $this->xpath->registerNamespace('cbc', self::UBL.'CommonBasicComponents-2');
        $note = $root->localName === 'CreditNote';
        $sum = 'cac:LegalMonetaryTotal';
        $this->currency = $this->currency($this->text($root, 'cbc:DocumentCurrencyCode'));
        $gross = $this->text($root, "{$sum}/cbc:TaxInclusiveAmount");
        $credit = $note || in_array($this->text($root, 'cbc:InvoiceTypeCode'), self::CREDITS, true);
        $this->sign = $credit && ! str_starts_with($gross, '-') ? -1 : 1;
        $quantity = $note ? 'cbc:CreditedQuantity' : 'cbc:InvoicedQuantity';

        $lines = [];
        foreach ($this->nodes($root, $note ? 'cac:CreditNoteLine' : 'cac:InvoiceLine') as $line) {
            $lines[] = [
                'position' => $this->short($line, 'cbc:ID'), 'description' => $this->long(trim($this->text($line, 'cac:Item/cbc:Name')."\n".$this->text($line, 'cac:Item/cbc:Description'))),
                'quantity' => $this->decimal($this->text($line, $quantity)), 'unit' => $this->short($line, "{$quantity}/@unitCode"),
                'unit_price' => $this->price($this->text($line, 'cac:Price/cbc:PriceAmount'), $this->text($line, 'cac:Price/cbc:BaseQuantity')),
                'net_minor' => $this->minor($this->text($line, 'cbc:LineExtensionAmount')), 'rate' => $this->decimal($this->text($line, 'cac:Item/cac:ClassifiedTaxCategory/cbc:Percent')),
            ];
        }
        $total = "cac:TaxTotal[cbc:TaxAmount/@currencyID='{$this->currency}']";
        $taxes = [];
        foreach ($this->nodes($root, "{$total}/cac:TaxSubtotal") as $tax) {
            $taxes[] = ['category' => $this->short($tax, 'cac:TaxCategory/cbc:ID'), 'rate' => $this->decimal($this->text($tax, 'cac:TaxCategory/cbc:Percent')), 'net_minor' => $this->minor($this->text($tax, 'cbc:TaxableAmount')), 'tax_minor' => $this->minor($this->text($tax, 'cbc:TaxAmount')), 'reason' => $this->long($this->text($tax, 'cac:TaxCategory/cbc:TaxExemptionReason'))];
        }
        $party = function (string $role) use ($root): array {
            $at = "{$role}/cac:Party";
            $registered = $this->short($root, "{$at}/cac:PartyLegalEntity/cbc:RegistrationName");

            return [
                'name' => $registered !== '' ? $registered : $this->short($root, "{$at}/cac:PartyName/cbc:Name"), 'vat_id' => $this->short($root, "{$at}/cac:PartyTaxScheme[cac:TaxScheme/cbc:ID='VAT']/cbc:CompanyID"),
                'tax_number' => $this->short($root, "{$at}/cac:PartyTaxScheme[cac:TaxScheme/cbc:ID!='VAT']/cbc:CompanyID"),
                'address' => $this->joined($root, "{$at}/cac:PostalAddress", ['cbc:StreetName', 'cbc:AdditionalStreetName', 'cbc:PostalZone', 'cbc:CityName', 'cac:Country/cbc:IdentificationCode']),
                'country' => strtoupper($this->short($root, "{$at}/cac:PostalAddress/cac:Country/cbc:IdentificationCode")),
                'email' => $this->short($root, "{$at}/cac:Contact/cbc:ElectronicMail"), 'iban' => '',
            ];
        };
        $due = $this->date($this->text($root, 'cbc:DueDate')) ?? $this->date($this->text($root, 'cac:PaymentMeans/cbc:PaymentDueDate'));

        return $this->checked([
            'syntax' => 'ubl', 'profile' => $this->short($root, 'cbc:CustomizationID'), 'kind' => $credit ? 'credit_note' : 'invoice', 'number' => $this->short($root, 'cbc:ID', 100),
            'issue_date' => $this->date($this->text($root, 'cbc:IssueDate')) ?? '', 'due_date' => $due,
            'service_from' => $this->date($this->text($root, 'cac:InvoicePeriod/cbc:StartDate')), 'service_to' => $this->date($this->text($root, 'cac:InvoicePeriod/cbc:EndDate')) ?? $this->date($this->text($root, 'cac:Delivery/cbc:ActualDeliveryDate')),
            'currency' => $this->currency,
            'seller' => [...$party('cac:AccountingSupplierParty'), 'iban' => $this->short($root, 'cac:PaymentMeans/cac:PayeeFinancialAccount/cbc:ID')], 'buyer' => $party('cac:AccountingCustomerParty'),
            'references' => ['buyer' => $this->short($root, 'cbc:BuyerReference'), 'order' => $this->short($root, 'cac:OrderReference/cbc:ID'), 'contract' => $this->short($root, 'cac:ContractDocumentReference/cbc:ID'), 'project' => $this->short($root, "cac:ProjectReference/cbc:ID | cac:AdditionalDocumentReference[cbc:DocumentTypeCode='50']/cbc:ID")],
            'notes' => $this->texts($root, 'cbc:Note'), 'terms' => $this->long($this->text($root, 'cac:PaymentTerms/cbc:Note')),
            'lines' => $lines, 'taxes' => $taxes,
            'lines_minor' => $this->minor($this->text($root, "{$sum}/cbc:LineExtensionAmount")), 'allowance_minor' => $this->minor($this->text($root, "{$sum}/cbc:AllowanceTotalAmount")), 'charge_minor' => $this->minor($this->text($root, "{$sum}/cbc:ChargeTotalAmount")),
            'net_minor' => $this->minor($this->text($root, "{$sum}/cbc:TaxExclusiveAmount")), 'tax_minor' => $this->minor($this->text($root, "{$total}/cbc:TaxAmount")), 'gross_minor' => $this->minor($gross),
            'paid_minor' => $this->minor($this->text($root, "{$sum}/cbc:PrepaidAmount")), 'due_minor' => $this->minor($this->text($root, "{$sum}/cbc:PayableAmount")),
        ]);
    }

    /**
     * @param  Parsed  $i
     * @return Parsed
     */
    private function checked(array $i): array
    {
        if ($i['number'] === '' || $i['issue_date'] === '' || $i['seller']['name'] === '' || $i['gross_minor'] === 0 && $i['lines'] === []) {
            throw new Unreadable('incomplete');
        }

        return $i;
    }

    /** @return list<DOMElement> */
    private function nodes(DOMElement $at, string $path): array
    {
        $found = $this->xpath->query($path, $at);
        $nodes = $found === false ? [] : array_values(array_filter(iterator_to_array($found), fn (DOMNode|\DOMNameSpaceNode $n): bool => $n instanceof DOMElement));
        if (count($nodes) > self::MAX_LINES) {
            throw new Unreadable('too_long');
        }

        /** @var list<DOMElement> */
        return $nodes;
    }

    /** The first value of a path, without the spaces around it; empty when there is none. */
    private function text(DOMElement $at, string $path): string
    {
        $found = $this->xpath->query($path, $at);
        $first = $found === false ? null : $found->item(0);

        return $first === null ? '' : trim((string) $first->nodeValue);
    }

    private function short(DOMElement $at, string $path, int $length = 191): string
    {
        return mb_substr((string) preg_replace('/\s+/u', ' ', $this->text($at, $path)), 0, $length);
    }

    private function long(string $text): string
    {
        return mb_substr($text, 0, 4000);
    }

    /** @return list<string> */
    private function texts(DOMElement $at, string $path): array
    {
        return array_values(array_filter(array_map(fn (DOMElement $n): string => $this->long(trim($n->textContent)), array_slice($this->nodes($at, $path), 0, 50)), fn (string $t): bool => $t !== ''));
    }

    /** @param list<string> $parts */
    private function joined(DOMElement $at, string $path, array $parts): string
    {
        return implode(', ', array_filter(array_map(fn (string $part): string => $this->short($at, "{$path}/{$part}"), $parts), fn (string $t): bool => $t !== ''));
    }

    private function currency(string $code): string
    {
        if (preg_match('/^[A-Z]{3}\z/', $code) !== 1 || ! Amount::isCurrency($code)) {
            throw new Unreadable('incomplete');
        }

        return $code;
    }

    /** Dates as 20261231 (CII) or 2026-12-31 (UBL), without a time zone. */
    private function date(string $value): ?string
    {
        if (preg_match('/^(\d{4})-?(\d{2})-?(\d{2})/', $value, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return "{$m[1]}-{$m[2]}-{$m[3]}";
    }

    /** A plain decimal, at most 15 digits before the point; empty when there is none. */
    private function decimal(string $value): string
    {
        if ($value === '') {
            return '';
        }
        if (preg_match('/^([+-]?)(\d{1,15})?(\.\d{1,20})?\z/', $value, $m) !== 1 || ($m[2] ?? '') === '' && ($m[3] ?? '') === '') {
            throw new Unreadable('incomplete');
        }

        return ($m[1] === '-' ? '-' : '').(($m[2] ?? '') === '' ? '0' : $m[2]).($m[3] ?? '');
    }

    /** The price of one unit as text; with the quantity it is for when that is not one. */
    private function price(string $price, string $basis): string
    {
        $price = $this->decimal($price);
        $basis = $this->decimal($basis);

        return $price === '' || $basis === '' || preg_match('/^1(\.0+)?\z/', $basis) === 1 ? $price : "{$price} / {$basis}";
    }

    private function minor(string $value): int
    {
        $value = $this->decimal($value);

        try {
            return $value === '' ? 0 : $this->sign * Money::of($value, $this->currency, roundingMode: RoundingMode::HalfUp)->getMinorAmount()->toInt();
        } catch (MathException) {
            // More than a number can hold.
            throw new Unreadable('incomplete');
        }
    }
}
