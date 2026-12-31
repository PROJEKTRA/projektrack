<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Dunning\Domain;

use App\Audit\AuditLog;
use App\Audit\CanonicalJson;
use App\Documents\Pdf;
use App\I18n\Strings;
use App\Models\User;
use App\SharedLinks\ExternalSharing;
use App\Tenancy\TenantContext;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Brick\Money\Currency;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Invoices\Contracts\DocumentBasis;
use Modules\Invoices\Contracts\OpenInvoices;
use Modules\Rates\Contracts\CurrencyRates;
use Modules\Timesheets\Contracts\PublicHolidays;

/**
 * Reminding customers of overdue invoices (PRD-INV-17): which reminder is
 * next, what it costs, and the letter as it was issued. Fees and interest are
 * compensation, not a supply, so they carry no tax and do not change the
 * invoice.
 *
 * @phpstan-import-type OpenInvoice from OpenInvoices
 *
 * @phpstan-type Charges array{fee_minor: int, earlier_minor: int, interest_minor: int, total_minor: int}
 * @phpstan-type LevelData array{days_after_due: int, pay_within_days: int, fee_minor: int, interest_ppm: int, private_interest_ppm: int, texts: array<string, array{title?: string, text?: string}>}
 */
final class Dunning
{
    /** Texts sealed with a reminder. */
    private const array LABELS = ['dunning:document.'];

    public function __construct(
        private readonly OpenInvoices $invoices,
        private readonly CompanyDirectory $companies,
        private readonly DocumentBasis $basis,
        private readonly CurrencyRates $rates,
        private readonly PublicHolidays $holidays,
        private readonly Strings $strings,
        private readonly Pdf $pdf,
        private readonly TenantContext $tenant,
        private readonly AuditLog $audit,
    ) {}

    public function today(): string
    {
        return now($this->tenant->current()->timezone)->toDateString();
    }

    /** @return Collection<int, DunningLevel> */
    public function levels(): Collection
    {
        return DunningLevel::query()->orderBy('level_no')->get()->toBase();
    }

    /**
     * Every overdue invoice with its last reminder, the next level and whether
     * that one is due today.
     *
     * @return list<array{invoice: OpenInvoice, overdue_days: int, last: array{level_no: int, issued_on: string}|null, next: int|null, ready: bool, next_on: string|null, hold: array{reason: string, until: string|null}|null, undelivered: bool}>
     */
    public function overview(): array
    {
        $today = $this->today();
        $overdue = $this->invoices->overdue($today);
        // Read once for all invoices. A day after today decides nothing here: such an invoice is not overdue.
        $holidays = $overdue === [] ? [] : $this->holidays->ofCompany(min(array_column($overdue, 'due_date')), $today);
        $open = array_values(array_filter($overdue, fn (array $i): bool => $this->payable($i['due_date'], $holidays) < $today));
        $ids = array_column($open, 'id');
        $levels = $this->levels();
        $last = DunningNotice::query()->whereIn('invoice_id', $ids)->orderBy('level_no')->get(['id', 'tenant_id', 'invoice_id', 'level_no', 'days_after_due', 'issued_on'])->keyBy('invoice_id');
        $holds = $this->holds($ids, $today);
        $undelivered = $this->invoices->undelivered($open);

        return array_map(function (array $invoice) use ($levels, $last, $holds, $undelivered, $today, $holidays): array {
            $before = $last->get($invoice['id']);
            [$next, $on] = $this->next($invoice, $levels, $before, $holidays);
            $hold = $holds->get($invoice['id']);

            return [
                'invoice' => $invoice, 'overdue_days' => self::days($this->payable($invoice['due_date'], $holidays), $today),
                'last' => $before === null ? null : ['level_no' => $before->level_no, 'issued_on' => $before->issued_on->toDateString()],
                'next' => $next?->level_no, 'next_on' => $on, 'ready' => $next !== null && $on !== null && $on <= $today && $hold === null,
                'hold' => $hold === null ? null : ['reason' => $hold->reason, 'until' => $hold->until?->toDateString()],
                'undelivered' => in_array($invoice['id'], $undelivered, true),
            ];
        }, $open);
    }

    /**
     * Issues the chosen reminders, all or none. Each names the level the user
     * saw, so a page that is out of date reminds nobody twice.
     *
     * @param  list<array{invoice_id: string, level_no: int}>  $chosen
     * @param  list<string>  $confirmed  new addresses the sender says they looked at (S-1845)
     * @return list<DunningNotice>
     */
    public function issue(array $chosen, bool $send, User $actor, array $confirmed = []): array
    {
        if ($send) {
            // Before the transaction, so the refusal stays in the audit log and nothing is issued (BL-101).
            $to = $this->recipientsOf(array_column($chosen, 'invoice_id'));
            app(ExternalSharing::class)->ensure(array_values(array_unique(array_merge(...array_values($to)))), 'dunning', $actor, 'items');
            $this->invoices->ensureConfirmed($this->invoices->newRecipients($to), $confirmed);
        }

        return DB::transaction(function () use ($chosen, $send, $actor, $confirmed): array {
            $today = $this->today();
            $levels = $this->levels();
            $notices = [];
            foreach ($chosen as $item) {
                $invoice = $this->invoices->lock($item['invoice_id'], $today);
                $before = DunningNotice::query()->where('invoice_id', $item['invoice_id'])->orderBy('level_no')->get();
                [$level, $on] = $invoice === null ? [null, null] : $this->next($invoice, $levels, $before->last());
                if ($invoice === null || $level === null || $on > $today || $level->level_no !== $item['level_no'] || $this->holds([$item['invoice_id']], $today)->isNotEmpty()) {
                    throw ValidationException::withMessages(['items' => __('dunning:errors.changed')]);
                }
                $notices[] = $notice = $this->write($invoice, $level, array_values($before->all()), $today, $actor);
                if ($send) {
                    $this->send($notice, $this->recipients($notice), $actor, $confirmed);
                }
            }

            return $notices;
        }, 3);
    }

    /**
     * Who would get reminders of these invoices, by customer.
     *
     * @param  list<string>  $invoiceIds
     * @return array<string, list<string>>
     */
    public function recipientsOf(array $invoiceIds): array
    {
        $to = [];
        foreach ($invoiceIds as $id) {
            $company = $this->invoices->overdue($this->today(), $id)[0]['company_id'] ?? null;
            if ($company !== null) {
                $to[$company] ??= $this->companies->invoiceRecipients($company);
            }
        }

        return $to;
    }

    /** @return list<string> contacts that get the invoices of the customer */
    public function recipients(DunningNotice $notice): array
    {
        return $this->companies->invoiceRecipients($notice->company_id);
    }

    /**
     * @param  list<string>  $recipients
     * @param  list<string>  $confirmed  as in issue(): the invoice goes along
     */
    public function send(DunningNotice $notice, array $recipients, User $actor, array $confirmed = []): void
    {
        if ($recipients === []) {
            throw ValidationException::withMessages(['items' => __('dunning:errors.no_recipient', ['number' => $notice->invoice_number])]);
        }
        if ($this->held($notice->invoice_id)) {
            throw ValidationException::withMessages(['items' => __('dunning:errors.held', ['number' => $notice->invoice_number])]);
        }
        if ($this->changed($notice)) {
            throw ValidationException::withMessages(['items' => __('dunning:errors.open_changed')]);
        }
        app(ExternalSharing::class)->ensure($recipients, 'dunning', $actor, 'items');
        $new = $this->invoices->newRecipients([$notice->company_id => $recipients]);
        $this->invoices->ensureConfirmed($new, $confirmed);
        DB::transaction(function () use ($notice, $recipients, $actor, $new): void {
            foreach ($recipients as $address) {
                $delivery = DunningDelivery::query()->create(['dunning_notice_id' => $notice->id, 'recipient' => $address, 'status' => 'queued', 'sent_by' => $actor->id]);
                SendNotice::dispatch($notice->tenant_id, $delivery->id);
            }
            $this->audit->record('dunning.sent', $notice, ['number' => $notice->invoice_number, 'level' => $notice->level_no, 'recipients' => count($recipients), ...($new === [] ? [] : ['new_recipients' => count($new)])], $actor);
        }, 3);
    }

    public function held(string $invoiceId): bool
    {
        return $this->holds([$invoiceId], $this->today())->isNotEmpty();
    }

    /** Whether less, or more, is open now than the reminder says. Nothing open is for the mail to notice. */
    public function changed(DunningNotice $notice): bool
    {
        $now = $this->invoices->overdue($this->today(), $notice->invoice_id)[0] ?? null;

        return $now !== null && $now['open_minor'] !== $notice->open_minor;
    }

    /**
     * What a reminder of an invoice asks for on a day. The interest runs from
     * the day after the last day to pay on what is open now, with 365 days a year,
     * rounded once, half up. Earlier fees stay due; earlier interest is part of
     * the new one.
     *
     * @param  OpenInvoice  $invoice
     * @param  list<DunningNotice>  $before
     * @return Charges
     */
    public function charges(array $invoice, DunningLevel $level, array $before, string $today, bool $private): array
    {
        $earlier = array_sum(array_map(fn (DunningNotice $n): int => $n->fee_minor, $before));
        $interest = BigRational::of($invoice['open_minor'])->multipliedBy($private ? $level->private_interest_ppm : $level->interest_ppm)->multipliedBy(self::days($this->payable($invoice['due_date']), $today))->dividedBy(1_000_000 * 365)->toScale(0, RoundingMode::HalfUp)->toInt();
        $fee = $this->fee($level->fee_minor, $invoice['currency'], $today);

        return ['fee_minor' => $fee, 'earlier_minor' => $earlier, 'interest_minor' => $interest, 'total_minor' => $invoice['open_minor'] + $earlier + $fee + $interest];
    }

    /** @param list<LevelData> $levels in their order */
    public function saveLevels(array $levels, User $actor): void
    {
        DB::transaction(function () use ($levels, $actor): void {
            $days = array_column($levels, 'days_after_due');
            $sorted = array_values(array_unique($days));
            sort($sorted);
            if ($days !== $sorted) {
                throw ValidationException::withMessages(['levels' => __('dunning:errors.order')]);
            }
            DunningLevel::query()->lockForUpdate()->get();
            DunningLevel::query()->delete();
            foreach ($levels as $i => $level) {
                $plain = new DunningLevel(['level_no' => $i + 1, 'texts' => []]);
                foreach ($level['texts'] as $locale => $parts) {
                    $level['texts'][$locale] = array_filter($parts, fn (string $text, string $part): bool => $text !== $this->text($plain, $part, $locale), ARRAY_FILTER_USE_BOTH);
                }
                DunningLevel::query()->create([...$level, 'level_no' => $i + 1]);
            }
            $this->audit->record('dunning.levels_changed', null, ['levels' => array_map(fn (array $l): array => ['days' => $l['days_after_due'], 'fee_minor' => $l['fee_minor'], 'interest_ppm' => $l['interest_ppm'], 'private_interest_ppm' => $l['private_interest_ppm']], $levels)], $actor);
        }, 3);
    }

    public function hold(string $invoiceId, string $reason, ?string $until, User $actor): void
    {
        DB::transaction(function () use ($invoiceId, $reason, $until, $actor): void {
            $invoice = $this->invoices->lock($invoiceId, $this->today()) ?? abort(404);
            $hold = DunningHold::query()->updateOrCreate(['invoice_id' => $invoiceId], ['reason' => $reason, 'until' => $until, 'held_by' => $actor->id]);
            $this->audit->record('dunning.held', $hold, ['number' => $invoice['number'], 'until' => $until], $actor);
        }, 3);
    }

    public function release(string $invoiceId, User $actor): void
    {
        $hold = DunningHold::query()->where('invoice_id', $invoiceId)->firstOrFail();
        $hold->delete();
        $this->audit->record('dunning.released', $hold, [], $actor);
    }

    /** The title or the text of a level: the own one, else that of the application. */
    public function text(DunningLevel $level, string $part, string $locale): string
    {
        $own = $level->texts[$locale][$part] ?? '';

        return $own !== '' ? $own : $this->strings->get('dunning:level.'.min($level->level_no, 3).".{$part}", [], $locale);
    }

    /**
     * The level after the last reminder and the first day it may go out. Between
     * two reminders lie at least as many days as between their levels, so a
     * reminder that went out late does not draw the next one the day after.
     *
     * @param  OpenInvoice  $invoice
     * @param  Collection<int, DunningLevel>  $levels
     * @param  list<string>|null  $holidays  as for payable()
     * @return array{0: DunningLevel|null, 1: string|null}
     */
    private function next(array $invoice, Collection $levels, ?DunningNotice $before, ?array $holidays = null): array
    {
        $level = $levels->first(fn (DunningLevel $l): bool => $l->level_no > ($before->level_no ?? 0));
        if ($level === null) {
            return [null, null];
        }
        $on = CarbonImmutable::parse($this->payable($invoice['due_date'], $holidays), 'UTC')->addDays($level->days_after_due);
        if ($before !== null) {
            $earliest = CarbonImmutable::parse($before->issued_on->toDateString(), 'UTC')->addDays(max(1, $level->days_after_due - $before->days_after_due));
            $on = $earliest > $on ? $earliest : $on;
        }

        return [$level, $on->toDateString()];
    }

    /**
     * @param  OpenInvoice  $invoice
     * @param  list<DunningNotice>  $before
     */
    private function write(array $invoice, DunningLevel $level, array $before, string $today, User $actor): DunningNotice
    {
        $company = $this->companies->billing($invoice['company_id'], $today) ?? abort(404);
        $private = ($company['tax']['tax_status'] ?? null) === 'private';
        $charges = $this->charges($invoice, $level, $before, $today, $private);
        $locale = $invoice['locale'];
        $until = CarbonImmutable::parse($today, 'UTC')->addDays($level->pay_within_days)->toDateString();
        $snapshot = CanonicalJson::encode([
            'number' => $invoice['number'], 'issue_date' => $invoice['issue_date'], 'due_date' => $invoice['due_date'], 'overdue_days' => self::days($this->payable($invoice['due_date']), $today),
            'date' => $today, 'pay_until' => $until, 'level_no' => $level->level_no, 'title' => $this->text($level, 'title', $locale), 'text' => $this->text($level, 'text', $locale),
            'currency' => $invoice['currency'], 'gross_minor' => $invoice['gross_minor'], 'open_minor' => $invoice['open_minor'], 'interest_ppm' => $private ? $level->private_interest_ppm : $level->interest_ppm, ...$charges,
            'locale' => $locale, 'format' => $this->pdf->format($locale)->locale, 'seller' => $this->basis->seller(), 'colors' => $this->basis->colors(companyId: $invoice['company_id']),
            'buyer' => ['name' => $company['name'], 'number' => $company['number'], 'address' => $company['address']], 'labels' => $this->pdf->labels(self::LABELS, $locale),
        ]);
        $notice = DunningNotice::query()->create([
            'invoice_id' => $invoice['id'], 'company_id' => $invoice['company_id'], 'invoice_number' => $invoice['number'], 'level_no' => $level->level_no, 'days_after_due' => $level->days_after_due, 'issued_on' => $today, 'pay_until' => $until,
            'currency' => $invoice['currency'], 'open_minor' => $invoice['open_minor'], 'fee_minor' => $charges['fee_minor'], 'interest_minor' => $charges['interest_minor'], 'total_minor' => $charges['total_minor'],
            'snapshot' => $snapshot, 'content_hash' => hash('sha256', $snapshot), 'issued_by' => $actor->id,
        ]);
        $this->audit->record('dunning.issued', $notice, ['number' => $invoice['number'], 'level' => $level->level_no, 'total_minor' => $charges['total_minor'], 'currency' => $invoice['currency'], 'hash' => $notice->content_hash], $actor);

        return $notice;
    }

    /** The fee in the currency of the invoice, at the rate of the day, rounded once. */
    private function fee(int $minor, string $currency, string $today): int
    {
        $base = $this->tenant->current()->base_currency;
        if ($minor === 0 || $base === $currency) {
            return $minor;
        }
        $rate = $this->rates->on($base, $currency, $today) ?? throw ValidationException::withMessages(['items' => __('dunning:errors.no_rate', ['from' => $base, 'to' => $currency])]);

        return $rate->multipliedBy($minor)->multipliedBy(10 ** Currency::of($currency)->getDefaultFractionDigits())->dividedBy(10 ** Currency::of($base)->getDefaultFractionDigits())->toScale(0, RoundingMode::HalfUp)->toInt();
    }

    /**
     * @param  list<string>  $ids
     * @return Collection<string, DunningHold> by invoice, those that still count
     */
    private function holds(array $ids, string $today): Collection
    {
        return DunningHold::query()->whereIn('invoice_id', $ids)->where(fn ($q) => $q->whereNull('until')->orWhereDate('until', '>=', $today))->get()->toBase()->keyBy('invoice_id');
    }

    /**
     * The last day to pay: a due date on a weekend or a public holiday of the
     * company moves to the next working day. The printed due date stays.
     *
     * @param  list<string>|null  $holidays  those of the company when they are read already
     */
    private function payable(string $due, ?array $holidays = null): string
    {
        $day = CarbonImmutable::parse($due, 'UTC');
        while ($day->isWeekend() || ($holidays === null ? $this->holidays->isHoliday(null, $day->toDateString()) : in_array($day->toDateString(), $holidays, true))) {
            $day = $day->addDay();
        }

        return $day->toDateString();
    }

    private static function days(string $from, string $to): int
    {
        return (int) CarbonImmutable::parse($from, 'UTC')->diffInDays(CarbonImmutable::parse($to, 'UTC'));
    }
}
