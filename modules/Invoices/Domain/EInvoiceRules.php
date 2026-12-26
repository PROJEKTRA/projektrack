<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Support\Iban;
use Brick\Math\BigDecimal;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * The rules of EN 16931 and XRechnung an invoice of this program can break although the schema
 * takes it (ADR-0008, S-1824): sums, tax and reason for each category, codes and addresses, in
 * both ways of writing it. A rule is never stricter than the official one of the same code: what is
 * only a warning there does not stop an invoice here.
 *
 * @phpstan-type Problem array{code: string, field: string, key: string, values: array<string, string>, stops: bool}
 */
final class EInvoiceRules
{
    /** Codes of UN/ECE recommendation 20 this program writes. */
    public const array UNITS = ['piece' => 'C62', 'hour' => 'HUR', 'day' => 'DAY', 'flat' => 'LS', 'minute' => 'MIN'];

    /** Where each value stands: in the CII form, then in UBL. */
    private const array PATHS = [
        'line' => ['//ram:IncludedSupplyChainTradeLineItem', '/*/cac:InvoiceLine | /*/cac:CreditNoteLine'],
        'line_id' => ['ram:AssociatedDocumentLineDocument/ram:LineID', 'cbc:ID'],
        'line_net' => ['ram:SpecifiedLineTradeSettlement/ram:SpecifiedTradeSettlementLineMonetarySummation/ram:LineTotalAmount', 'cbc:LineExtensionAmount'],
        'line_category' => ['ram:SpecifiedLineTradeSettlement/ram:ApplicableTradeTax/ram:CategoryCode', 'cac:Item/cac:ClassifiedTaxCategory/cbc:ID'],
        'line_rate' => ['ram:SpecifiedLineTradeSettlement/ram:ApplicableTradeTax/ram:RateApplicablePercent', 'cac:Item/cac:ClassifiedTaxCategory/cbc:Percent'],
        'line_unit' => ['ram:SpecifiedLineTradeDelivery/ram:BilledQuantity/@unitCode', 'cbc:InvoicedQuantity/@unitCode | cbc:CreditedQuantity/@unitCode'],
        'allowance' => ['//ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeAllowanceCharge', '/*/cac:AllowanceCharge'],
        'allowance_amount' => ['ram:ActualAmount', 'cbc:Amount'],
        'allowance_category' => ['ram:CategoryTradeTax/ram:CategoryCode', 'cac:TaxCategory/cbc:ID'],
        'allowance_rate' => ['ram:CategoryTradeTax/ram:RateApplicablePercent', 'cac:TaxCategory/cbc:Percent'],
        'group' => ['//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax', '/*/cac:TaxTotal/cac:TaxSubtotal'],
        'group_net' => ['ram:BasisAmount', 'cbc:TaxableAmount'],
        'group_tax' => ['ram:CalculatedAmount', 'cbc:TaxAmount'],
        'group_category' => ['ram:CategoryCode', 'cac:TaxCategory/cbc:ID'],
        'group_rate' => ['ram:RateApplicablePercent', 'cac:TaxCategory/cbc:Percent'],
        'group_reason' => ['ram:ExemptionReason | ram:ExemptionReasonCode', 'cac:TaxCategory/cbc:TaxExemptionReason | cac:TaxCategory/cbc:TaxExemptionReasonCode'],
        'sum_lines' => ['//ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:LineTotalAmount', '/*/cac:LegalMonetaryTotal/cbc:LineExtensionAmount'],
        'sum_allowances' => ['//ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:AllowanceTotalAmount', '/*/cac:LegalMonetaryTotal/cbc:AllowanceTotalAmount'],
        'sum_net' => ['//ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:TaxBasisTotalAmount', '/*/cac:LegalMonetaryTotal/cbc:TaxExclusiveAmount'],
        'sum_tax' => ['//ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:TaxTotalAmount', '/*/cac:TaxTotal/cbc:TaxAmount'],
        'sum_gross' => ['//ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:GrandTotalAmount', '/*/cac:LegalMonetaryTotal/cbc:TaxInclusiveAmount'],
        'sum_prepaid' => ['//ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:TotalPrepaidAmount', '/*/cac:LegalMonetaryTotal/cbc:PrepaidAmount'],
        'sum_due' => ['//ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:DuePayableAmount', '/*/cac:LegalMonetaryTotal/cbc:PayableAmount'],
        'seller_address' => ['//ram:SellerTradeParty/ram:URIUniversalCommunication/ram:URIID', '/*/cac:AccountingSupplierParty/cac:Party/cbc:EndpointID'],
        'buyer_address' => ['//ram:BuyerTradeParty/ram:URIUniversalCommunication/ram:URIID', '/*/cac:AccountingCustomerParty/cac:Party/cbc:EndpointID'],
        'seller_phone' => ['//ram:SellerTradeParty/ram:DefinedTradeContact/ram:TelephoneUniversalCommunication/ram:CompleteNumber', '/*/cac:AccountingSupplierParty/cac:Party/cac:Contact/cbc:Telephone'],
        'iban' => ['//ram:PayeePartyCreditorFinancialAccount/ram:IBANID', '/*/cac:PaymentMeans/cac:PayeeFinancialAccount/cbc:ID'],
    ];

    private DOMXPath $xpath;

    private int $syntax;

    /** @return list<Problem> in the order of the document, each once */
    public function problems(string $xml): array
    {
        $document = new DOMDocument;
        if (! @$document->loadXML($xml, LIBXML_NONET)) {
            return [self::problem('XML', '', 'unknown', ['code' => 'XML', 'place' => ''])];
        }
        $this->syntax = $document->documentElement?->localName === 'CrossIndustryInvoice' ? 0 : 1;
        $this->xpath = new DOMXPath($document);
        foreach (['ram' => 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100',
            'cac' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2', 'cbc' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2'] as $prefix => $uri) {
            $this->xpath->registerNamespace($prefix, $uri);
        }

        return [...$this->lines(), ...$this->taxes(), ...$this->sums(), ...$this->people(str_contains($xml, 'urn:xeinkauf.de:kosit:xrechnung'))];
    }

    /** @return list<Problem> */
    private function lines(): array
    {
        $problems = [];
        foreach ($this->nodes('line') as $line) {
            $where = ['line' => $this->text('line_id', $line)];
            if (! in_array($this->text('line_unit', $line), self::UNITS, true)) {
                $problems[] = self::problem('BR-CL-23', 'draft.lines', 'unit', $where);
            }
            if (! self::rateFits($this->text('line_category', $line), $this->text('line_rate', $line))) {
                $problems[] = self::problem('BR-'.$this->text('line_category', $line).'-05', 'draft.lines', 'tax', ['code' => 'BR-'.$this->text('line_category', $line).'-05']);
            }
        }

        return $problems;
    }

    /** @return list<Problem> the groups of tax: net, tax and reason */
    private function taxes(): array
    {
        $nets = [];
        foreach ($this->nodes('line') as $line) {
            $key = $this->text('line_category', $line).'|'.self::rate($this->text('line_rate', $line));
            $nets[$key] = $this->number('line_net', $line)->plus($nets[$key] ?? 0);
        }
        foreach ($this->nodes('allowance') as $allowance) {
            $key = $this->text('allowance_category', $allowance).'|'.self::rate($this->text('allowance_rate', $allowance));
            $nets[$key] = BigDecimal::of($nets[$key] ?? 0)->minus($this->number('allowance_amount', $allowance));
        }
        $problems = [];
        foreach ($this->nodes('group') as $group) {
            $category = $this->text('group_category', $group);
            $rate = self::rate($this->text('group_rate', $group));
            $net = $this->number('group_net', $group);
            // The official rules let both differ by less than one, for the rounding of the lines.
            if ($net->minus($nets["{$category}|{$rate}"] ?? 0)->abs()->isGreaterThanOrEqualTo(1)) {
                $problems[] = self::sum("BR-{$category}-08");
            }
            unset($nets["{$category}|{$rate}"]);
            if ($net->multipliedBy($rate)->dividedByExact(100)->minus($this->number('group_tax', $group))->abs()->isGreaterThanOrEqualTo(1)) {
                $problems[] = self::sum('BR-CO-17');
            }
            // XRechnung wants a rate in every group (BR-DE-14), so what is outside the tax has 0 there.
            if (! self::rateFits($category, $category === 'O' && BigDecimal::of($rate)->isZero() ? '' : $this->text('group_rate', $group))) {
                $problems[] = self::problem("BR-{$category}-09", 'draft.lines', 'tax', ['code' => "BR-{$category}-09"]);
            }
            // Only the full and the zero rate need no reason, and may not have one.
            if (in_array($category, ['S', 'Z'], true) !== ($this->text('group_reason', $group) === '')) {
                $problems[] = self::problem("BR-{$category}-10", 'seller.legal_texts_confirmed', 'reason', ['code' => "BR-{$category}-10"]);
            }
        }
        // Lines without their group of tax.
        foreach (array_keys($nets) as $key) {
            $problems[] = self::sum('BR-'.explode('|', $key)[0].'-08');
        }
        // What is outside the tax stands alone on its document.
        $categories = array_unique(array_map(fn (DOMElement $group): string => $this->text('group_category', $group), $this->nodes('group')));
        if (count($categories) > 1 && in_array('O', $categories, true)) {
            $problems[] = self::problem('BR-O-11', 'draft.lines', 'outside_mixed');
        }

        return $problems;
    }

    /** @return list<Problem> the sums of the whole document, to the cent */
    private function sums(): array
    {
        $all = fn (string $list, string $value): BigDecimal => array_reduce($this->nodes($list), fn (BigDecimal $sum, DOMElement $node): BigDecimal => $sum->plus($this->number($value, $node)), BigDecimal::zero());
        $net = $this->number('sum_net');
        $gross = $this->number('sum_gross');

        return array_map(self::sum(...), array_keys(array_filter([
            'BR-CO-10' => ! $all('line', 'line_net')->isEqualTo($this->number('sum_lines')),
            'BR-CO-11' => ! $all('allowance', 'allowance_amount')->isEqualTo($this->number('sum_allowances')),
            'BR-CO-13' => ! $this->number('sum_lines')->minus($this->number('sum_allowances'))->isEqualTo($net),
            'BR-CO-14' => ! $all('group', 'group_tax')->isEqualTo($this->number('sum_tax')),
            'BR-CO-15' => ! $net->plus($this->number('sum_tax'))->isEqualTo($gross),
            'BR-CO-16' => ! $gross->minus($this->number('sum_prepaid'))->isEqualTo($this->number('sum_due')),
        ])));
    }

    /** @return list<Problem> addresses, telephone and account: hints, as in the official rules */
    private function people(bool $xrechnung): array
    {
        // The form of BR-DE-28: letters of any language are right.
        $wrong = fn (string $key): bool => $this->text($key) !== '' && preg_match('/^[^@\s]+@([^@.\s]+\.)+[^@.\s]+$/u', $this->text($key)) !== 1;
        $iban = $this->text('iban');

        return array_values(array_filter([
            $xrechnung && $wrong('seller_address') ? self::problem('BR-DE-28', 'seller.contact_email', 'seller_address', stops: false) : null,
            $wrong('buyer_address') ? self::problem('BT-49', 'buyer.email', 'buyer_address', stops: false) : null,
            $xrechnung && $this->text('seller_phone') !== '' && preg_match('/(\D*\d){3}/', $this->text('seller_phone')) !== 1 ? self::problem('BR-DE-27', 'seller.contact_phone', 'seller_phone', stops: false) : null,
            $xrechnung && $iban !== '' && ! Iban::valid($iban) ? self::problem('BR-DE-19', 'seller.iban', 'iban', stops: false) : null,
        ]));
    }

    /** A rate above zero belongs to the category S alone, and what is outside the tax has none. */
    private static function rateFits(string $category, string $rate): bool
    {
        return match ($category) {
            'S' => $rate !== '' && BigDecimal::of($rate)->isGreaterThan(0),
            'O' => $rate === '',
            default => $rate !== '' && BigDecimal::of($rate)->isZero(),
        };
    }

    private static function rate(string $rate): string
    {
        return (string) BigDecimal::of($rate === '' ? '0' : $rate)->strippedOfTrailingZeros();
    }

    /** @return Problem */
    private static function sum(string $code): array
    {
        return self::problem($code, '', 'sum', ['code' => $code]);
    }

    /**
     * @param  array<string, string>  $values
     * @return Problem
     */
    private static function problem(string $code, string $field, string $key, array $values = [], bool $stops = true): array
    {
        return ['code' => $code, 'field' => $field, 'key' => "invoices:einvoice.{$key}", 'values' => $values, 'stops' => $stops];
    }

    /** @return list<DOMElement> */
    private function nodes(string $key): array
    {
        $found = $this->xpath->query(self::PATHS[$key][$this->syntax]);

        return array_values(array_filter($found === false ? [] : iterator_to_array($found), fn (mixed $node): bool => $node instanceof DOMElement));
    }

    private function text(string $key, ?DOMElement $in = null): string
    {
        $found = $this->xpath->query(self::PATHS[$key][$this->syntax], $in);

        return $found === false ? '' : trim((string) $found->item(0)?->nodeValue);
    }

    private function number(string $key, ?DOMElement $in = null): BigDecimal
    {
        $text = $this->text($key, $in);

        return BigDecimal::of(is_numeric($text) ? $text : '0');
    }
}
