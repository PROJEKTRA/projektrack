<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Domain\Money\Amount;
use App\I18n\TenantLanguages;
use App\I18n\UsStates;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;

/**
 * What bookkeeping needs of issued documents and payments: exports, the
 * statement of account of a customer and the sales tax by jurisdiction
 * (PRD-US-03, PRD-US-05). Reads only; amounts come from the sealed documents.
 *
 * @phpstan-type Entry array{date: string, type: string, number: string, company_id: string, net_minor: int, tax_minor: int, gross_minor: int, currency: string, due_date: string|null, down_payment?: bool}
 */
final class Ledger
{
    /** Accounts of the file for desktop bookkeeping, each with the name it has there by default. */
    public const array ACCOUNTS = ['receivable' => 'Accounts Receivable', 'income' => 'Sales', 'tax' => 'Sales Tax Payable', 'bank' => 'Undeposited Funds'];

    public function __construct(
        private readonly CompanyDirectory $companies,
        private readonly Settings $settings,
        private readonly TenantContext $tenant,
    ) {}

    /** The first day of the fiscal year a day lies in. */
    public function fiscalYearStart(string $day): string
    {
        $month = $this->settings->get('core.fiscal_year_start');
        $date = CarbonImmutable::parse($day, 'UTC');
        $start = $date->setDate($date->year, is_int($month) ? $month : 1, 1);

        return ($start > $date ? $start->subYear() : $start)->toDateString();
    }

    public function today(): string
    {
        return now($this->tenant->current()->timezone)->toDateString();
    }

    /**
     * Issued documents and payments of a period in the order they happened.
     *
     * @return list<Entry>
     */
    public function entries(string $from, string $to, ?string $companyId = null): array
    {
        $entries = [];
        foreach ($this->documents($companyId)->whereDate('issue_date', '>=', $from)->whereDate('issue_date', '<=', $to)->get() as $i) {
            $entries[] = ['date' => (string) $i->issue_date?->toDateString(), 'type' => $i->kind, 'number' => (string) $i->number, 'company_id' => $i->company_id, 'net_minor' => $i->net_minor, 'tax_minor' => $i->tax_minor, 'gross_minor' => $i->gross_minor, 'currency' => $i->currency, 'due_date' => $i->kind === 'invoice' ? $i->due_date?->toDateString() : null, 'down_payment' => $i->advance];
        }
        $payments = InvoicePayment::query()->whereDate('paid_on', '>=', $from)->whereDate('paid_on', '<=', $to)
            ->when($companyId !== null, fn ($q) => $q->whereIn('invoice_id', $this->documents($companyId)->select('id')))->get();
        $invoices = Invoice::query()->whereIn('id', $payments->pluck('invoice_id')->unique()->values()->all())->get()->keyBy('id');
        foreach ($payments as $p) {
            $invoice = $invoices->get($p->invoice_id);
            if ($invoice !== null) {
                $entries[] = ['date' => $p->paid_on->toDateString(), 'type' => 'payment', 'number' => (string) $invoice->number, 'company_id' => $invoice->company_id, 'net_minor' => 0, 'tax_minor' => 0, 'gross_minor' => -$p->amount_minor, 'currency' => $invoice->currency, 'due_date' => null];
            }
        }
        // On the same day a document comes before its payment.
        usort($entries, fn (array $a, array $b): int => [$a['date'], $a['type'] === 'payment' ? 1 : 0, $a['number']] <=> [$b['date'], $b['type'] === 'payment' ? 1 : 0, $b['number']]);

        return $entries;
    }

    /**
     * The account of a customer: what was open before, everything in the period and what is open after it.
     *
     * @return list<array{currency: string, opening_minor: int, closing_minor: int, entries: list<array{date: string, type: string, number: string, due_date: string|null, amount_minor: int, balance_minor: int}>}>
     */
    public function statement(string $companyId, string $from, string $to): array
    {
        $before = CarbonImmutable::parse($from, 'UTC')->subDay()->toDateString();
        $opening = [];
        foreach ($this->entries('1970-01-01', $before, $companyId) as $entry) {
            $opening[$entry['currency']] = ($opening[$entry['currency']] ?? 0) + $entry['gross_minor'];
        }
        $rows = [];
        foreach ($this->entries($from, $to, $companyId) as $entry) {
            $rows[$entry['currency']][] = $entry;
        }
        $accounts = [];
        $currencies = array_unique([...array_keys(array_filter($opening)), ...array_keys($rows)]);
        sort($currencies);
        foreach ($currencies as $currency) {
            $balance = $opening[$currency] ?? 0;
            $entries = [];
            foreach ($rows[$currency] ?? [] as $entry) {
                $balance += $entry['gross_minor'];
                $entries[] = ['date' => $entry['date'], 'type' => $entry['type'], 'number' => $entry['number'], 'due_date' => $entry['due_date'], 'amount_minor' => $entry['gross_minor'], 'balance_minor' => $balance];
            }
            $accounts[] = ['currency' => (string) $currency, 'opening_minor' => $opening[$currency] ?? 0, 'closing_minor' => $balance, 'entries' => $entries];
        }

        return $accounts;
    }

    /**
     * Sales tax of the documents issued in a period by jurisdiction, for the returns of the states.
     *
     * @return list<array{state: string, name: string, level: string, rate_ppm: int, net_minor: int, tax_minor: int}>
     */
    public function salesTax(string $from, string $to): array
    {
        $sums = [];
        foreach ($this->documents(null)->where('tax_minor', '!=', 0)->whereDate('issue_date', '>=', $from)->whereDate('issue_date', '<=', $to)->get() as $invoice) {
            $content = $invoice->content();
            $state = self::state($content);
            foreach (is_array($content['groups'] ?? null) ? $content['groups'] : [] as $group) {
                if (! is_array($group) || ! is_int($group['net_minor'] ?? null)) {
                    continue;
                }
                foreach (is_array($group['parts'] ?? null) ? $group['parts'] : [] as $part) {
                    if (! is_array($part) || ! is_string($part['name'] ?? null) || ! is_string($part['level'] ?? null) || ! is_int($part['rate_ppm'] ?? null) || ! is_int($part['tax_minor'] ?? null)) {
                        continue;
                    }
                    $key = implode('|', [$state, array_search($part['level'], SalesTaxRate::LEVELS, true), $part['name'], sprintf('%07d', $part['rate_ppm'])]);
                    $sums[$key] ??= ['state' => $state, 'name' => $part['name'], 'level' => $part['level'], 'rate_ppm' => $part['rate_ppm'], 'net_minor' => 0, 'tax_minor' => 0];
                    $sums[$key]['net_minor'] += $group['net_minor'];
                    $sums[$key]['tax_minor'] += $part['tax_minor'];
                }
            }
        }
        ksort($sums);

        return array_values($sums);
    }

    /**
     * Rows for a spreadsheet or another program.
     *
     * @return array{head: list<string>, rows: list<list<string>>}
     */
    public function table(string $from, string $to): array
    {
        $entries = $this->entries($from, $to);
        $companies = $this->customers($entries);
        $locale = app(TenantLanguages::class)->official(app()->getLocale());
        $rows = [];
        foreach ($entries as $e) {
            $rows[] = [$e['date'], (string) __('invoices:accounting.type.'.(($e['down_payment'] ?? false) ? 'down_payment' : $e['type']), [], $locale), $e['number'], $companies[$e['company_id']]['number'], $companies[$e['company_id']]['name'], ...array_map(fn (int $minor): string => Amount::decimal($minor, $e['currency']), [$e['net_minor'], $e['tax_minor'], $e['gross_minor']]), $e['currency'], (string) $e['due_date']];
        }

        return ['head' => array_map(fn (string $c): string => (string) __("invoices:accounting.column.{$c}", [], $locale), ['date', 'type', 'number', 'customer_number', 'customer', 'net', 'tax', 'gross', 'currency', 'due_date']), 'rows' => $rows];
    }

    /**
     * The same as an IIF file: a transaction for each document and payment, each adding up to zero.
     * The format knows one currency and Windows characters only.
     */
    public function iif(string $from, string $to): string
    {
        $entries = $this->entries($from, $to);
        $home = $this->tenant->current()->base_currency;
        if (array_any($entries, fn (array $e): bool => $e['currency'] !== $home)) {
            throw ValidationException::withMessages(['format' => __('invoices:accounting.error.currency', ['currency' => $home])]);
        }
        $companies = $this->customers($entries);
        $accounts = [];
        foreach (self::ACCOUNTS as $key => $name) {
            $value = $this->settings->get("invoices.account_{$key}");
            $accounts[$key] = is_string($value) && trim($value) !== '' ? $value : $name;
        }
        $lines = [
            ['!TRNS', 'TRNSTYPE', 'DATE', 'ACCNT', 'NAME', 'AMOUNT', 'DOCNUM', 'DUEDATE'], ['!SPL', 'TRNSTYPE', 'DATE', 'ACCNT', 'NAME', 'AMOUNT', 'DOCNUM', 'DUEDATE'], ['!ENDTRNS'],
        ];
        $day = fn (?string $date): string => $date === null ? '' : CarbonImmutable::parse($date, 'UTC')->format('m/d/Y');
        foreach ($entries as $e) {
            $name = $companies[$e['company_id']]['name'];
            $money = fn (int $minor): string => Amount::decimal($minor, $e['currency']);
            if ($e['type'] === 'payment') {
                $lines[] = ['TRNS', 'PAYMENT', $day($e['date']), $accounts['bank'], $name, $money(-$e['gross_minor']), $e['number'], ''];
                $lines[] = ['SPL', 'PAYMENT', $day($e['date']), $accounts['receivable'], $name, $money($e['gross_minor']), $e['number'], ''];
            } else {
                $type = $e['gross_minor'] < 0 ? 'CREDIT MEMO' : 'INVOICE';
                $lines[] = ['TRNS', $type, $day($e['date']), $accounts['receivable'], $name, $money($e['gross_minor']), $e['number'], $day($e['due_date'])];
                $lines[] = ['SPL', $type, $day($e['date']), $accounts['income'], $name, $money(-$e['net_minor']), $e['number'], ''];
                if ($e['tax_minor'] !== 0) {
                    $lines[] = ['SPL', $type, $day($e['date']), $accounts['tax'], $name, $money(-$e['tax_minor']), $e['number'], ''];
                }
            }
            $lines[] = ['ENDTRNS'];
        }
        $text = implode('', array_map(fn (array $line): string => implode("\t", array_map(fn (string $v): string => (string) preg_replace('/[\t\r\n"]+/', ' ', $v), $line))."\r\n", $lines));

        return (string) mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
    }

    /** @return Builder<Invoice> */
    private function documents(?string $companyId): Builder
    {
        return Invoice::query()->whereNotNull('number')->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId));
    }

    /**
     * @param  list<Entry>  $entries
     * @return array<string, array{number: string, name: string}>
     */
    private function customers(array $entries): array
    {
        $today = $this->today();
        $customers = [];
        foreach (array_unique(array_column($entries, 'company_id')) as $id) {
            $company = $this->companies->billing($id, $today);
            $customers[$id] = ['number' => $company['number'] ?? '', 'name' => $company['name'] ?? ''];
        }

        return $customers;
    }

    /** @param array<array-key, mixed> $content */
    private static function state(array $content): string
    {
        $address = is_array($content['ship_to'] ?? null) ? $content['ship_to'] : (is_array($content['buyer'] ?? null) && is_array($content['buyer']['address'] ?? null) ? $content['buyer']['address'] : []);
        $region = $address['region'] ?? null;

        return is_string($region) ? (UsStates::code($region) ?? $region) : '';
    }
}
