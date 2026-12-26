<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Domain\Money\Amount;
use Brick\Math\BigDecimal;
use Brick\Money\Currency;
use DOMDocument;
use DOMElement;
use horstoeko\zugferdublbridge\XmlConverterCiiToUbl;
use Illuminate\Validation\ValidationException;

/**
 * The issued document as CII XML (EN 16931): embedded as ZUGFeRD/Factur-X, or
 * as XRechnung. Written from the sealed content with decimal strings, never
 * floats, and checked against the official schema. The business rules are
 * covered by tests; the official Schematron needs a validator outside PHP.
 */
final class EInvoice
{
    private const string RSM = 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100';

    private const string RAM = 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100';

    private const string UDT = 'urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100';

    private const string QDT = 'urn:un:unece:uncefact:data:standard:QualifiedDataType:100';

    private DOMDocument $xml;

    private string $currency = '';

    private const string CAC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';

    private const string CBC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';

    public function __construct(private readonly EInvoiceRules $rules) {}

    /**
     * What the format needs beyond a normal invoice.
     *
     * @param  array<string, string>  $seller
     * @param  array{einvoice_format: string, leitweg_id: string|null, email: string|null, address: array{postal_code: string|null, ...}|null, ...}  $buyer
     * @return list<string>
     */
    public static function missing(array $seller, array $buyer, string $currency): array
    {
        if ($buyer['einvoice_format'] !== 'pdf' && Currency::of($currency)->getDefaultFractionDigits() > 2) {
            return ['x_currency'];
        }
        if (! str_starts_with($buyer['einvoice_format'], 'xrechnung')) {
            return [];
        }

        return array_keys(array_filter([
            'x_leitweg' => ($buyer['leitweg_id'] ?? '') === '',
            'x_contact' => $seller['contact_name'] === '' || $seller['contact_phone'] === '' || $seller['contact_email'] === '',
            'x_postal' => trim((string) ($buyer['address']['postal_code'] ?? '')) === '',
            'x_iban' => $seller['iban'] === '',
            'x_email' => ($buyer['email'] ?? '') === '',
        ]));
    }

    /**
     * The e-invoice of an invoice, or why it can not be one, in the language of the person.
     *
     * @param  array<array-key, mixed>  $c  sealed content of the invoice
     */
    public function write(array $c): string
    {
        $xml = $this->cii($c);
        $problems = array_values(array_filter($this->problemsOf($c, $xml), fn (array $p): bool => $p['stops']));
        if ($problems !== []) {
            // The messages can quote the invoice, so they stay out of the log.
            throw ValidationException::withMessages(['invoice' => array_map(fn (array $p): string => $p['text'], $problems)]);
        }

        return $this->inFormat($c, $xml);
    }

    /**
     * What stops the e-invoice of this content or is only a hint, each with the code of the rule and the field to look at (S-1824).
     *
     * @param  array<array-key, mixed>  $c
     * @return list<array{code: string, field: string, text: string, stops: bool}>
     */
    public function problems(array $c): array
    {
        return $this->problemsOf($c, $this->cii($c));
    }

    /**
     * @param  array<array-key, mixed>  $c
     * @return list<array{code: string, field: string, text: string, stops: bool}>
     */
    private function problemsOf(array $c, string $xml): array
    {
        $problems = [];
        foreach ($this->schemaErrors($xml) as $error) {
            // Only the place: the message can quote what stands there.
            $place = preg_match("/Element '(?:\\{[^}]*\\})?([^']+)'/", $error->message, $m) === 1 ? $m[1] : "{$error->line}";
            $code = "XSD-{$error->code}";
            $problems["{$code}|{$place}"] = ['code' => $code, 'field' => '', 'text' => __('invoices:einvoice.unknown', ['code' => $code, 'place' => $place]), 'stops' => true];
        }
        // What was issued before these rules can always be taken back: a correction repeats the data of its invoice.
        if ($problems === [] && self::text($c, 'kind') === 'invoice') {
            $other = $this->inFormat($c, $xml);
            foreach ([...$this->rules->problems($xml), ...($other === $xml ? [] : $this->rules->problems($other))] as $p) {
                $problems[$p['key'].implode('|', $p['values'])] ??= ['code' => $p['code'], 'field' => $p['field'], 'text' => __($p['key'], $p['values']), 'stops' => $p['stops']];
            }
        }

        return array_values($problems);
    }

    /** @param array<array-key, mixed> $c */
    private function cii(array $c): string
    {
        // A credit note (381) states what is given back as positive amounts (EN 16931, BR-CO-15).
        $credit = self::text($c, 'kind') === 'credit_note';
        if ($credit) {
            $c = self::positive($c);
        }
        $buyer = self::map($c['buyer'] ?? null);
        $seller = self::map($c['seller'] ?? null);
        $xrechnung = str_starts_with(self::text($buyer, 'einvoice_format'), 'xrechnung');
        $this->currency = self::text($c, 'currency');
        $this->xml = new DOMDocument('1.0', 'UTF-8');
        $root = $this->xml->createElementNS(self::RSM, 'rsm:CrossIndustryInvoice');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:ram', self::RAM);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:udt', self::UDT);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:qdt', self::QDT);
        $this->xml->appendChild($root);
        $outside = in_array('O', array_map(fn (array $g): string => self::text($g, 'category'), self::rows($c['groups'] ?? null)), true);

        $context = $this->add($root, 'rsm:ExchangedDocumentContext');
        if ($xrechnung) {
            $this->add($this->add($context, 'ram:BusinessProcessSpecifiedDocumentContextParameter'), 'ram:ID', 'urn:fdc:peppol.eu:2017:poacc:billing:01:1.0');
        }
        $this->add($this->add($context, 'ram:GuidelineSpecifiedDocumentContextParameter'), 'ram:ID', 'urn:cen.eu:en16931:2017'.($xrechnung ? '#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0' : ''));

        $document = $this->add($root, 'rsm:ExchangedDocument');
        $this->add($document, 'ram:ID', self::text($c, 'number'));
        $this->add($document, 'ram:TypeCode', match (true) {
            // A down payment is a prepayment invoice; XRechnung does not know that type and takes the partial one (BR-DE-17, S-1823).
            self::text($c, 'kind') === 'invoice' => ($c['advance'] ?? false) !== true ? '380' : ($xrechnung ? '326' : '386'),
            $credit => '381',
            default => '384',
        });
        $this->date($this->add($document, 'ram:IssueDateTime'), self::text($c, 'issue_date'));
        $notes = array_values(array_filter(is_array($c['notices'] ?? null) ? $c['notices'] : [], is_string(...)));
        // The own fields that print are part of the invoice, so of the e-invoice too (BL-068).
        foreach (self::rows($c['fields'] ?? null) as $field) {
            if (($field['print'] ?? false) === true) {
                $notes[] = self::text($field, 'label').': '.self::text($field, 'text');
            }
        }
        // The free texts of the design, so the e-invoice says what the page says (BL-067).
        foreach (['intro', 'outro'] as $key) {
            $text = self::text(self::map($c['design'] ?? null), $key);
            if ($text !== '') {
                $notes[] = $text;
            }
        }
        // Place of issue, fiscal receipt and the total in KM, as on the page.
        $labels = self::map($c['labels'] ?? null);
        foreach (['place_of_issue' => 'place_of_issue', 'fiscal_reference' => 'fiscal_number'] as $key => $label) {
            if (self::text($c, $key) !== '') {
                $notes[] = self::text($labels, "invoices:document.{$label}").': '.self::text($c, $key);
            }
        }
        $counter = self::map($c['counter'] ?? null);
        if (is_int($counter['gross_minor'] ?? null)) {
            $currency = self::text($counter, 'currency');
            $notes[] = strtr(self::text($labels, 'invoices:document.counter_value'), ['{amount}' => Amount::decimal($counter['gross_minor'], $currency).' '.$currency, '{rate}' => self::text($counter, 'rate'), '{date}' => self::text($counter, 'date')]);
        }
        // Who bears the costs of the bank transfer (S-1707): for an XML invoice nothing else says it.
        if (self::text($c, 'kind') === 'invoice' && self::text($c, 'bank_charges') !== '') {
            $notes[] = self::text($labels, 'invoices:document.bank_charges.'.self::text($c, 'bank_charges'));
        }
        // Each down payment with its tax, as on the page: the format has one amount for all of them (S-1823).
        foreach (self::rows($c['advances'] ?? null) as $advance) {
            $notes[] = strtr(self::text($labels, 'invoices:document.advance_note'), ['{number}' => self::text($advance, 'number'), '{date}' => self::text($advance, 'date'),
                '{net}' => $this->amount(self::int($advance, 'net_minor')), '{tax}' => $this->amount(self::int($advance, 'tax_minor')), '{total}' => $this->amount(self::int($advance, 'gross_minor')).' '.$this->currency]);
        }
        // UBL allows one note on the document (PEPPOL-EN16931-R002), so there they are joined.
        if (self::text($buyer, 'einvoice_format') === 'xrechnung_ubl' && $notes !== []) {
            $notes = [implode("\n", $notes)];
        }
        foreach ($notes as $note) {
            $this->add($this->add($document, 'ram:IncludedNote'), 'ram:Content', $note);
        }

        $transaction = $this->add($root, 'rsm:SupplyChainTradeTransaction');
        foreach (self::rows($c['lines'] ?? null) as $line) {
            $this->line($transaction, $line);
        }

        $agreement = $this->add($transaction, 'ram:ApplicableHeaderTradeAgreement');
        if (self::text($buyer, 'leitweg_id') !== '') {
            $this->add($agreement, 'ram:BuyerReference', self::text($buyer, 'leitweg_id'));
        }
        $this->seller($this->add($agreement, 'ram:SellerTradeParty'), $seller, $outside);
        $this->buyer($this->add($agreement, 'ram:BuyerTradeParty'), $buyer, $outside);
        // BT-13, the purchase order of the customer.
        if (self::text($c, 'po_number') !== '') {
            $this->add($this->add($agreement, 'ram:BuyerOrderReferencedDocument'), 'ram:IssuerAssignedID', self::text($c, 'po_number'));
        }
        // BT-12, the contract (S-1824).
        if (self::text($c, 'contract_number') !== '') {
            $this->add($this->add($agreement, 'ram:ContractReferencedDocument'), 'ram:IssuerAssignedID', self::text($c, 'contract_number'));
        }
        // BT-122, a supporting document: the approved service report version the invoice bills.
        $report = self::map($c['service_report'] ?? null);
        if (self::text($report, 'label') !== '') {
            $supporting = $this->add($agreement, 'ram:AdditionalReferencedDocument');
            $this->add($supporting, 'ram:IssuerAssignedID', self::text($report, 'label'));
            $this->add($supporting, 'ram:TypeCode', '916');
        }
        // BT-11, the project reference; the syntax also needs a name.
        $project = self::map($c['project'] ?? null);
        if (self::text($project, 'number') !== '') {
            $procuring = $this->add($agreement, 'ram:SpecifiedProcuringProject');
            $this->add($procuring, 'ram:ID', self::text($project, 'number'));
            $this->add($procuring, 'ram:Name', self::text($project, 'name') !== '' ? self::text($project, 'name') : self::text($project, 'number'));
        }

        $delivery = $this->add($transaction, 'ram:ApplicableHeaderTradeDelivery');
        // A down payment asks for money before the work: it has no day of delivery and no period (BT-72, BG-14).
        if (($c['advance'] ?? null) !== true) {
            $this->date($this->add($this->add($delivery, 'ram:ActualDeliverySupplyChainEvent'), 'ram:OccurrenceDateTime'), self::text($c, 'service_to'));
        }
        $this->settlement($this->add($transaction, 'ram:ApplicableHeaderTradeSettlement'), $c, $seller);

        return (string) $this->xml->saveXML();
    }

    /**
     * The other syntax of the same standard, made from the checked document; a credit note (381) becomes a UBL CreditNote (BR-CL-01).
     *
     * @param  array<array-key, mixed>  $c
     */
    private function inFormat(array $c, string $out): string
    {
        if (self::text(self::map($c['buyer'] ?? null), 'einvoice_format') !== 'xrechnung_ubl') {
            return $out;
        }
        $credit = self::text($c, 'kind') === 'credit_note';
        $ubl = XmlConverterCiiToUbl::fromString($out)->enableAutomaticMode()->convert()->saveXmlString();
        $project = self::text(self::map($c['project'] ?? null), 'number');

        // A cancellation names the document it cancels, and that alone.
        $ubl = self::allAdvances($ubl, self::text($c, 'cancels') !== '' ? [] : array_slice(self::rows($c['advances'] ?? null), 1));

        return $credit && $project !== '' ? self::creditProject($ubl, $project) : $ubl;
    }

    /**
     * The library writes the first invoice an invoice refers to; a final invoice names every down payment (BG-3).
     *
     * @param  list<array<array-key, mixed>>  $more
     */
    private static function allAdvances(string $ubl, array $more): string
    {
        $doc = new DOMDocument;
        $doc->loadXML($ubl, LIBXML_NONET);
        $first = $doc->getElementsByTagNameNS(self::CAC, 'BillingReference')->item(0);
        if ($more === [] || $first === null) {
            return $ubl;
        }
        foreach (array_reverse($more) as $advance) {
            $reference = $doc->createElementNS(self::CAC, 'cac:BillingReference');
            $document = $reference->appendChild($doc->createElementNS(self::CAC, 'cac:InvoiceDocumentReference'));
            $document->appendChild($doc->createElementNS(self::CBC, 'cbc:ID'))->appendChild($doc->createTextNode(self::text($advance, 'number')));
            $document->appendChild($doc->createElementNS(self::CBC, 'cbc:IssueDate', self::text($advance, 'date')));
            $first->parentNode?->insertBefore($reference, $first->nextSibling);
        }

        return (string) $doc->saveXML();
    }

    /**
     * A UBL CreditNote has no project reference; EN 16931 puts BT-11 there as a
     * document reference of type 50, in the order of the schema (BL-066).
     */
    private static function creditProject(string $ubl, string $project): string
    {
        [$cac, $cbc] = [self::CAC, self::CBC];
        $doc = new DOMDocument;
        $doc->loadXML($ubl, LIBXML_NONET);
        $root = $doc->documentElement ?? throw new \LogicException('UBL without root');
        $reference = $doc->createElementNS($cac, 'cac:AdditionalDocumentReference');
        $reference->appendChild($doc->createElementNS($cbc, 'cbc:ID'))->appendChild($doc->createTextNode($project));
        $reference->appendChild($doc->createElementNS($cbc, 'cbc:DocumentTypeCode', '50'));
        $before = null;
        foreach ($root->childNodes as $child) {
            if ($child instanceof DOMElement && $child->namespaceURI === $cac && in_array($child->localName, ['StatementDocumentReference', 'OriginatorDocumentReference', 'Signature', 'AccountingSupplierParty'], true)) {
                $before = $child;
                break;
            }
        }
        $root->insertBefore($reference, $before);

        return (string) $doc->saveXML();
    }

    /**
     * The amounts of a credit note with the sign turned, so what is given back reads positive.
     *
     * @param  array<array-key, mixed>  $c
     * @return array<array-key, mixed>
     */
    private static function positive(array $c): array
    {
        $turn = function (array $row): array {
            foreach (['minutes', 'net_minor', 'tax_minor', 'gross_minor', 'discount_minor', 'subtotal_minor', 'allowance_minor'] as $key) {
                if (is_int($row[$key] ?? null)) {
                    $row[$key] = -$row[$key];
                }
            }
            if (is_string($row['quantity'] ?? null) && $row['quantity'] !== '') {
                $row['quantity'] = str_starts_with($row['quantity'], '-') ? substr($row['quantity'], 1) : '-'.$row['quantity'];
            }

            return $row;
        };
        $c = $turn($c);
        $c['lines'] = array_map($turn, self::rows($c['lines'] ?? null));
        $c['groups'] = array_map($turn, self::rows($c['groups'] ?? null));
        if (is_array($c['counter'] ?? null)) {
            $c['counter'] = $turn($c['counter']);
        }

        return $c;
    }

    /** @return list<string> problems against the schema of EN 16931 */
    public function validate(string $xml): array
    {
        return array_map(fn (\LibXMLError $e): string => trim($e->message), $this->schemaErrors($xml));
    }

    /** @return list<\LibXMLError> */
    private function schemaErrors(string $xml): array
    {
        $document = new DOMDocument;
        $before = libxml_use_internal_errors(true);
        try {
            if ($document->loadXML($xml, LIBXML_NONET)) {
                $document->schemaValidate(base_path('vendor/horstoeko/zugferd/src/schema/FACTUR-X_EN16931.xsd'));
            }

            return libxml_get_errors();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($before);
        }
    }

    /** @param array<array-key, mixed> $line */
    private function line(DOMElement $parent, array $line): void
    {
        $item = $this->add($parent, 'ram:IncludedSupplyChainTradeLineItem');
        $this->add($this->add($item, 'ram:AssociatedDocumentLineDocument'), 'ram:LineID', (string) self::int($line, 'position'));
        $this->add($this->add($item, 'ram:SpecifiedTradeProduct'), 'ram:Name', self::text($line, 'description'));

        // Time is billed in minutes at the price of 60, so nothing is rounded twice.
        $minutes = is_int($line['minutes'] ?? null) ? $line['minutes'] : null;
        $quantity = $minutes === null ? self::text($line, 'quantity') : (string) $minutes;
        $unit = $minutes === null ? (EInvoiceRules::UNITS[self::text($line, 'unit')] ?? self::text($line, 'unit')) : 'MIN';
        $price = self::text($line, 'unit_price');
        if (str_starts_with($price, '-')) {
            // A price is never negative (BR-27); the quantity is.
            $price = substr($price, 1);
            $quantity = str_starts_with($quantity, '-') ? substr($quantity, 1) : '-'.$quantity;
        }
        $net = $this->add($this->add($item, 'ram:SpecifiedLineTradeAgreement'), 'ram:NetPriceProductTradePrice');
        $this->add($net, 'ram:ChargeAmount', $price);
        if ($minutes !== null) {
            $this->add($net, 'ram:BasisQuantity', '60', ['unitCode' => $unit]);
        }
        $this->add($this->add($item, 'ram:SpecifiedLineTradeDelivery'), 'ram:BilledQuantity', $quantity, ['unitCode' => $unit]);

        $settlement = $this->add($item, 'ram:SpecifiedLineTradeSettlement');
        $tax = $this->add($settlement, 'ram:ApplicableTradeTax');
        $this->add($tax, 'ram:TypeCode', 'VAT');
        $this->add($tax, 'ram:CategoryCode', self::text($line, 'category'));
        if (self::text($line, 'category') !== 'O') {
            $this->add($tax, 'ram:RateApplicablePercent', self::percent(self::int($line, 'rate_ppm')));
        }
        // BG-27, the discount of the line.
        if (self::int($line, 'allowance_minor') !== 0) {
            $this->allowance($settlement, self::int($line, 'allowance_minor'));
        }
        $this->add($this->add($settlement, 'ram:SpecifiedTradeSettlementLineMonetarySummation'), 'ram:LineTotalAmount', $this->amount(self::int($line, 'net_minor')));
    }

    /** @param array<array-key, mixed> $seller */
    private function seller(DOMElement $party, array $seller, bool $outside): void
    {
        // An identifier other than the tax registration, so the seller is known without a VAT ID (BR-CO-26).
        $id = self::text($seller, 'tax_number') !== '' ? self::text($seller, 'tax_number') : self::text($seller, 'vat_id');
        $this->add($party, 'ram:ID', $id);
        $this->add($party, 'ram:Name', self::text($seller, 'name'));
        // BT-33 and BT-30, in the order of the schema: after the name, before the contact.
        $court = array_filter([self::text($seller, 'register_court'), self::text($seller, 'directors')], fn (string $text): bool => $text !== '');
        if ($court !== []) {
            $this->add($party, 'ram:Description', implode('; ', $court));
        }
        if (self::text($seller, 'register_number') !== '') {
            $this->add($this->add($party, 'ram:SpecifiedLegalOrganization'), 'ram:ID', self::text($seller, 'register_number'));
        }
        if (self::text($seller, 'contact_name') !== '') {
            $contact = $this->add($party, 'ram:DefinedTradeContact');
            $this->add($contact, 'ram:PersonName', self::text($seller, 'contact_name'));
            if (self::text($seller, 'contact_phone') !== '') {
                $this->add($this->add($contact, 'ram:TelephoneUniversalCommunication'), 'ram:CompleteNumber', self::text($seller, 'contact_phone'));
            }
            if (self::text($seller, 'contact_email') !== '') {
                $this->add($this->add($contact, 'ram:EmailURIUniversalCommunication'), 'ram:URIID', self::text($seller, 'contact_email'));
            }
        }
        $this->address($party, self::text($seller, 'postal_code'), self::text($seller, 'street'), '', self::text($seller, 'city'), self::text($seller, 'country'));
        if (self::text($seller, 'contact_email') !== '') {
            $this->add($this->add($party, 'ram:URIUniversalCommunication'), 'ram:URIID', self::text($seller, 'contact_email'), ['schemeID' => 'EM']);
        }
        $vatId = self::text($seller, 'vat_id');
        // A VAT ID starts with its country (BR-CO-09); a number without one, as in BiH, is a tax number.
        $isVatId = preg_match('/^[A-Z]{2}/', $vatId) === 1;
        if (self::text($seller, 'tax_number') !== '') {
            $this->add($this->add($party, 'ram:SpecifiedTaxRegistration'), 'ram:ID', self::text($seller, 'tax_number'), ['schemeID' => 'FC']);
        }
        if ($vatId !== '' && ! $isVatId && self::text($seller, 'tax_number') === '') {
            $this->add($this->add($party, 'ram:SpecifiedTaxRegistration'), 'ram:ID', $vatId, ['schemeID' => 'FC']);
        }
        // Outside the scope of VAT there is no VAT ID on the document (BR-O-02).
        if ($isVatId && ! $outside) {
            $this->add($this->add($party, 'ram:SpecifiedTaxRegistration'), 'ram:ID', $vatId, ['schemeID' => 'VA']);
        }
    }

    /** @param array<array-key, mixed> $buyer */
    private function buyer(DOMElement $party, array $buyer, bool $outside): void
    {
        $address = self::map($buyer['address'] ?? null);
        $tax = self::map($buyer['tax'] ?? null);
        $this->add($party, 'ram:ID', self::text($buyer, 'number'));
        $this->add($party, 'ram:Name', self::text($buyer, 'name'));
        $this->address($party, self::text($address, 'postal_code'), self::text($address, 'line1'), self::text($address, 'line2'), self::text($address, 'city'), self::text($address, 'country_code'));
        if (self::text($buyer, 'email') !== '') {
            $this->add($this->add($party, 'ram:URIUniversalCommunication'), 'ram:URIID', self::text($buyer, 'email'), ['schemeID' => 'EM']);
        }
        if (preg_match('/^[A-Z]{2}/', self::text($tax, 'vat_id')) === 1 && ! $outside) {
            $this->add($this->add($party, 'ram:SpecifiedTaxRegistration'), 'ram:ID', self::text($tax, 'vat_id'), ['schemeID' => 'VA']);
        }
    }

    /**
     * @param  array<array-key, mixed>  $c
     * @param  array<array-key, mixed>  $seller
     */
    private function settlement(DOMElement $s, array $c, array $seller): void
    {
        // The amounts of the whole; what was paid before and what is left follow from it (BT-113, BT-115).
        $due = self::int($c, 'gross_minor');
        $xrechnung = str_starts_with(self::text(self::map($c['buyer'] ?? null), 'einvoice_format'), 'xrechnung');
        $c = [...$c, ...self::map($c['before_advances'] ?? null)];
        $this->add($s, 'ram:InvoiceCurrencyCode', $this->currency);
        if (self::text($seller, 'iban') !== '') {
            $means = $this->add($s, 'ram:SpecifiedTradeSettlementPaymentMeans');
            $this->add($means, 'ram:TypeCode', $this->currency === 'EUR' ? '58' : '30');
            $this->add($this->add($means, 'ram:PayeePartyCreditorFinancialAccount'), 'ram:IBANID', strtoupper((string) preg_replace('/\s+/', '', self::text($seller, 'iban'))));
            if (self::text($seller, 'bic') !== '') {
                $this->add($this->add($means, 'ram:PayeeSpecifiedCreditorFinancialInstitution'), 'ram:BICID', strtoupper(self::text($seller, 'bic')));
            }
        }
        $reason = implode(' ', array_filter(is_array($c['notices'] ?? null) ? $c['notices'] : [], is_string(...)));
        foreach (self::rows($c['groups'] ?? null) as $group) {
            $category = self::text($group, 'category');
            $tax = $this->add($s, 'ram:ApplicableTradeTax');
            $this->add($tax, 'ram:CalculatedAmount', $this->amount(self::int($group, 'tax_minor')));
            $this->add($tax, 'ram:TypeCode', 'VAT');
            if ($category !== 'S' && $reason !== '') {
                $this->add($tax, 'ram:ExemptionReason', $reason);
            }
            $this->add($tax, 'ram:BasisAmount', $this->amount(self::int($group, 'net_minor')));
            $this->add($tax, 'ram:CategoryCode', $category);
            $code = ['AE' => 'VATEX-EU-AE', 'O' => 'VATEX-EU-O'][$category] ?? null;
            if ($code !== null) {
                $this->add($tax, 'ram:ExemptionReasonCode', $code);
            }
            // Outside the tax there is no rate, but XRechnung wants one in every group (BR-DE-14).
            if ($category !== 'O' || $xrechnung) {
                $this->add($tax, 'ram:RateApplicablePercent', self::percent(self::int($group, 'rate_ppm')));
            }
        }
        if (($c['advance'] ?? null) !== true) {
            $period = $this->add($s, 'ram:BillingSpecifiedPeriod');
            $this->date($this->add($period, 'ram:StartDateTime'), self::text($c, 'service_from'));
            $this->date($this->add($period, 'ram:EndDateTime'), self::text($c, 'service_to'));
        }
        // BG-20, the part of the discount on the whole invoice in each tax group.
        foreach (self::rows($c['groups'] ?? null) as $group) {
            if (self::int($group, 'discount_minor') !== 0) {
                $allowance = $this->allowance($s, self::int($group, 'discount_minor'));
                $tax = $this->add($allowance, 'ram:CategoryTradeTax');
                $this->add($tax, 'ram:TypeCode', 'VAT');
                $this->add($tax, 'ram:CategoryCode', self::text($group, 'category'));
                if (self::text($group, 'category') !== 'O') {
                    $this->add($tax, 'ram:RateApplicablePercent', self::percent(self::int($group, 'rate_ppm')));
                }
            }
        }
        $this->date($this->add($this->add($s, 'ram:SpecifiedTradePaymentTerms'), 'ram:DueDateDateTime'), self::text($c, 'due_date'));

        $sum = $this->add($s, 'ram:SpecifiedTradeSettlementHeaderMonetarySummation');
        $discount = self::int($c, 'discount_minor');
        $this->add($sum, 'ram:LineTotalAmount', $this->amount(self::int($c, 'net_minor') + $discount));
        if ($discount !== 0) {
            $this->add($sum, 'ram:AllowanceTotalAmount', $this->amount($discount));
        }
        $this->add($sum, 'ram:TaxBasisTotalAmount', $this->amount(self::int($c, 'net_minor')));
        $this->add($sum, 'ram:TaxTotalAmount', $this->amount(self::int($c, 'tax_minor')), ['currencyID' => $this->currency]);
        $this->add($sum, 'ram:GrandTotalAmount', $this->amount(self::int($c, 'gross_minor')));
        if (isset($c['before_advances'])) {
            $this->add($sum, 'ram:TotalPrepaidAmount', $this->amount(self::int($c, 'gross_minor') - $due));
        }
        $this->add($sum, 'ram:DuePayableAmount', $this->amount($due));
        $documents = self::text($c, 'cancels') !== '' ? [[self::text($c, 'cancels'), self::text($c, 'cancels_date')]]
            : array_map(fn (array $a): array => [self::text($a, 'number'), self::text($a, 'date')], self::rows($c['advances'] ?? null));
        // The schema the official check uses has room for one (D16B; that of ZUGFeRD itself would take more). Of several down payments none is named here: a list with one of
        // them would be wrong, and the notes name all. For UBL the others are added after the conversion.
        if (count($documents) > 1 && self::text(self::map($c['buyer'] ?? null), 'einvoice_format') !== 'xrechnung_ubl') {
            $documents = [];
        }
        foreach ($documents as [$number, $date]) {
            $reference = $this->add($s, 'ram:InvoiceReferencedDocument');
            $this->add($reference, 'ram:IssuerAssignedID', $number);
            // BT-26, the issue date of the referenced document.
            if ($date !== '') {
                $this->add($this->add($reference, 'ram:FormattedIssueDateTime'), 'qdt:DateTimeString', str_replace('-', '', $date), ['format' => '102']);
            }
        }
    }

    /** An allowance with its amount and reason; the caller adds the tax category of one on the document. */
    private function allowance(DOMElement $parent, int $minor): DOMElement
    {
        $allowance = $this->add($parent, 'ram:SpecifiedTradeAllowanceCharge');
        $this->add($this->add($allowance, 'ram:ChargeIndicator'), 'udt:Indicator', 'false');
        $this->add($allowance, 'ram:ActualAmount', $this->amount($minor));
        $this->add($allowance, 'ram:Reason', 'Discount');

        return $allowance;
    }

    private function address(DOMElement $party, string $code, string $line1, string $line2, string $city, string $country): void
    {
        $address = $this->add($party, 'ram:PostalTradeAddress');
        foreach (['PostcodeCode' => $code, 'LineOne' => $line1, 'LineTwo' => $line2, 'CityName' => $city, 'CountryID' => $country] as $name => $value) {
            if ($value !== '') {
                $this->add($address, "ram:{$name}", $value);
            }
        }
    }

    private function date(DOMElement $parent, string $date): void
    {
        $this->add($parent, 'udt:DateTimeString', str_replace('-', '', $date), ['format' => '102']);
    }

    private function amount(int $minor): string
    {
        return Amount::decimal($minor, $this->currency);
    }

    private static function percent(int $ppm): string
    {
        // At least two decimals, and all four of a rate such as 8.875 % (BR-CO-17).
        $exact = BigDecimal::ofUnscaledValue($ppm, 4)->strippedOfTrailingZeros();

        return (string) ($exact->getScale() < 2 ? $exact->toScale(2) : $exact);
    }

    /** @param array<string, string> $attributes */
    private function add(DOMElement $parent, string $name, ?string $value = null, array $attributes = []): DOMElement
    {
        $element = $this->xml->createElementNS(['rsm' => self::RSM, 'ram' => self::RAM, 'udt' => self::UDT, 'qdt' => self::QDT][explode(':', $name)[0]] ?? self::RAM, $name);
        if ($value !== null) {
            // Characters XML does not know are dropped; everything else is escaped by the DOM.
            $element->appendChild($this->xml->createTextNode((string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $value)));
        }
        foreach ($attributes as $key => $text) {
            $element->setAttribute($key, $text);
        }
        $parent->appendChild($element);

        return $element;
    }

    /** @return array<array-key, mixed> */
    private static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /** @return list<array<array-key, mixed>> */
    private static function rows(mixed $value): array
    {
        return array_values(array_filter(self::map($value), is_array(...)));
    }

    /** @param array<array-key, mixed> $data */
    private static function text(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? $value : '';
    }

    /** @param array<array-key, mixed> $data */
    private static function int(array $data, string $key): int
    {
        $value = $data[$key] ?? null;

        return is_int($value) ? $value : 0;
    }
}
