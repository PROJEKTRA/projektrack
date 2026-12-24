<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Domain;

/**
 * Which invoices are copies of one bill, for the warning, the result and the bank alike (S-1748, S-1749): of the
 * same supplier, of the same kind, issued in the same year and with the same number, whatever its letters and
 * spaces look like. The copies are gathered into groups, as two of them may have nothing in common but a third.
 */
final class SameBill
{
    /**
     * The other copies of an invoice that were not rejected, in the order they came.
     *
     * @return list<IncomingInvoice>
     */
    public static function copies(IncomingInvoice $invoice): array
    {
        $others = IncomingInvoice::query()->with('payment')->when($invoice->exists, fn ($q) => $q->whereKeyNot($invoice->id))->where('kind', $invoice->kind)->where('status', '!=', 'rejected')
            // Its year only; numbers are compared in PHP, as the databases disagree about letters and spaces.
            ->whereDate('issue_date', '>=', $invoice->issue_date->format('Y-01-01'))->whereDate('issue_date', '<=', $invoice->issue_date->format('Y-12-31'))->orderBy('id')
            ->get(['id', 'syntax', 'kind', 'number', 'supplier_name', 'supplier_key', 'supplier_company_id', 'issue_date'])->all();
        foreach (self::groups([...$others, $invoice]) as $group) {
            if (in_array($invoice, $group, true)) {
                return array_values(array_filter($group, fn (IncomingInvoice $i): bool => $i !== $invoice));
            }
        }

        return [];
    }

    /**
     * @param  iterable<IncomingInvoice>  $invoices
     * @return list<list<IncomingInvoice>> each in the order given
     */
    public static function groups(iterable $invoices): array
    {
        $numbers = [];
        foreach ($invoices as $invoice) {
            $numbers[$invoice->kind.' '.$invoice->issue_date->year.' '.mb_strtoupper((string) preg_replace('/\s+/u', '', $invoice->number))][] = $invoice;
        }

        return array_merge([], ...array_values(array_map(self::bySupplier(...), $numbers)));
    }

    /**
     * First by VAT ID and by the company in the list, then by name. A name alone never joins two different VAT IDs.
     *
     * @param  list<IncomingInvoice>  $invoices
     * @return list<list<IncomingInvoice>>
     */
    private static function bySupplier(array $invoices): array
    {
        // The key of a supplier is the VAT ID, else the name.
        $vat = array_map(fn (IncomingInvoice $i): ?string => $i->supplier_key === mb_strtolower($i->supplier_name) ? null : $i->supplier_key, $invoices);
        $name = array_map(fn (IncomingInvoice $i): string => mb_strtoupper((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $i->supplier_name)), $invoices);
        // The group of each invoice, named by its first member.
        $of = array_keys($invoices);
        $sameSupplier = fn (int $a, int $b): bool => ($vat[$a] !== null && $vat[$a] === $vat[$b])
            || ($invoices[$a]->supplier_company_id !== null && $invoices[$a]->supplier_company_id === $invoices[$b]->supplier_company_id);
        // One typed in may be known by its name only, so it is also the supplier whose e-invoice carries that name.
        $sameName = fn (int $a, int $b): bool => $invoices[$a]->supplier_key === $invoices[$b]->supplier_key
            || ($name[$a] === $name[$b] && in_array('manual', [$invoices[$a]->syntax, $invoices[$b]->syntax], true));
        foreach ([true, false] as $sure) {
            for ($a = 0; $a < count($invoices); $a++) {
                for ($b = $a + 1; $b < count($invoices); $b++) {
                    if ($of[$a] !== $of[$b] && ($sure ? $sameSupplier($a, $b) : $sameName($a, $b) && ! (self::has($of, $of[$a], $vat) && self::has($of, $of[$b], $vat)))) {
                        [$to, $from] = [min($of[$a], $of[$b]), max($of[$a], $of[$b])];
                        $of = array_map(fn (int $group): int => $group === $from ? $to : $group, $of);
                    }
                }
            }
        }
        $groups = [];
        foreach ($invoices as $n => $invoice) {
            $groups[$of[$n]][] = $invoice;
        }

        return array_values($groups);
    }

    /**
     * Whether a VAT ID is known for a group.
     *
     * @param  array<int, int>  $of
     * @param  array<int, string|null>  $vat
     */
    private static function has(array $of, int $group, array $vat): bool
    {
        return array_any($of, fn (int $g, int $n): bool => $g === $group && $vat[$n] !== null);
    }
}
