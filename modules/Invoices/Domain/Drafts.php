<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Domain\Tax\TaxDecision;
use App\Models\User;
use Modules\Invoices\Contracts\InvoiceDrafts;

final class Drafts implements InvoiceDrafts
{
    public function __construct(private readonly Invoices $invoices) {}

    public function draft(string $companyId, string $from, string $to, array $lines, User $actor, bool $inAdvance = false): string
    {
        $invoice = $this->invoices->draft($companyId, $from, $to, $lines, $actor);
        $invoice->update(['origin' => 'order', 'billed_in_advance' => $inAdvance]);

        return $invoice->id;
    }

    public function agreed(string $companyId, string $from, string $to, string $currency, array $lines, int $discountPpm, string $reference, User $actor, ?string $projectId = null, array $documents = []): string
    {
        return $this->invoices->agreedDraft($companyId, $from, $to, $currency, $lines, $discountPpm, $reference, $actor, $projectId, $documents)->id;
    }

    public function downPayments(): bool
    {
        return app(Advances::class)->allowed();
    }

    public function downPayment(string $companyId, ?string $projectId, string $currency, array $sums, ?int $percentPpm, ?int $amountMinor, string $number, User $actor): string
    {
        return $this->invoices->downPayment($companyId, $projectId, $currency, $sums, $percentPpm, $amountMinor, $number, $actor, true)->id;
    }

    public function live(array $invoiceIds): array
    {
        return array_values(array_filter(Invoice::query()->whereIn('id', $invoiceIds)->where('status', '!=', 'cancelled')->pluck('id')->all(), is_string(...)));
    }

    public function standing(string $invoiceId): ?string
    {
        // Replacements and copies of a cancelled invoice bill the same. A fully
        // credited one still stands, because its credit note can be taken back.
        $queue = [$invoiceId];
        for ($i = 0; $i < count($queue); $i++) {
            $invoice = Invoice::query()->find($queue[$i]);
            if ($invoice === null) {
                continue;
            }
            if ($invoice->status !== 'cancelled') {
                return $invoice->id;
            }
            foreach (Invoice::query()->where('replaces_id', $invoice->id)->orWhere('copied_from_id', $invoice->id)->pluck('id') as $next) {
                if (is_string($next) && ! in_array($next, $queue, true)) {
                    $queue[] = $next;
                }
            }
        }

        return null;
    }

    public function taxCases(string $invoiceId): array
    {
        $decisions = $this->invoices->preview(Invoice::query()->findOrFail($invoiceId))['decisions'];

        return array_values(array_unique(array_map(fn (TaxDecision $d): string => "{$d->case->value} {$d->ratePpm}", array_values($decisions))));
    }

    public function note(string $invoiceId, string $note, User $actor): void
    {
        $this->invoices->setInternalNote(Invoice::query()->findOrFail($invoiceId), $note, $actor);
    }

    public function problems(string $invoiceId): array
    {
        $result = [];
        foreach ($this->invoices->preview(Invoice::query()->findOrFail($invoiceId))['problems'] as $problem) {
            $result[$problem] = __("invoices:problem.{$problem}");
        }

        return $result;
    }

    public function discard(string $invoiceId, User $actor): void
    {
        $this->invoices->discard(Invoice::query()->findOrFail($invoiceId), $actor);
    }

    public function state(string $invoiceId): ?array
    {
        $i = Invoice::query()->find($invoiceId);

        return $i === null ? null : [
            'status' => $i->status, 'net_minor' => $i->net_minor, 'currency' => $i->currency, 'due_date' => $i->due_date?->toDateString(),
            'void' => $i->status === 'cancelled' || ($i->status === 'finalized' && $i->gross_minor !== 0 && $i->gross_minor + $i->credited_minor === 0 && $i->paid_minor === 0),
            // Nothing left to pay after the down payments is paid as well (S-1823).
            'paid' => $i->status === 'finalized' && ($i->paid_minor > 0 || $i->gross_minor === 0) && $i->openMinor() <= 0,
            'settled' => $i->status === 'finalized' && $i->credited_minor === 0 && ($i->paid_minor > 0 || $i->gross_minor === 0) && $i->openMinor() <= 0,
        ];
    }
}
