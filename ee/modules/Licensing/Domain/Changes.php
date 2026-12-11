<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Licensing\Domain;

use App\Domain\Money\Amount;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Invoices\Contracts\InvoiceDrafts;

/**
 * More users and the next term of a license sold directly (PRD-LIC-08,
 * PRD-LIC-11). Both are invoiced first and count once the invoice is paid: the
 * order then asks for a new issue of the license. One open change at a time.
 */
final class Changes
{
    /** Days before the end at which the managers are told. */
    private const array NOTICES = [60, 30, 7];

    private const int DRAFT_DAYS = 30;

    /** An ended license is renewed for so long, later it is sold anew. */
    private const int LATE_DAYS = 31;

    public function __construct(private readonly Orders $orders, private readonly InvoiceDrafts $invoices) {}

    /** More users until the end of the term, for the days that are left of it. */
    public function seats(LicenseOrder $order, int $full, int $light, User $actor): LicenseOrderChange
    {
        return DB::transaction(function () use ($order, $full, $light, $actor): LicenseOrderChange {
            $locked = $this->changeable($order);
            $today = $this->orders->today();
            $end = $locked->ends_on->toDateString();
            if ($end < $today) {
                throw ValidationException::withMessages(['order' => __('licensing:errors.ended')]);
            }
            $plan = LicensePlan::query()->findOrFail($locked->license_plan_id);
            [$left, $term] = self::days($end, $plan->term_months, $today);
            $bill = $this->orders->bill($locked, $plan->name, [['full', $full, self::share($locked->full_price, $left, $term)], ['light', $light, self::share($locked->light_price, $left, $term)]], $today, $end, $actor);

            return $this->open($locked, 'seats', $bill, [
                'full_seats' => $locked->full_seats + $full, 'light_seats' => $locked->light_seats + $light,
                'full_price' => $locked->full_price, 'light_price' => $locked->light_price, 'ends_on' => $end,
            ], $actor);
        }, 3);
    }

    /** The next term with the same users: at the agreed prices while they are locked, then at those of the plan. */
    public function renew(LicenseOrder $order, User $actor): LicenseOrderChange
    {
        return DB::transaction(function () use ($order, $actor): LicenseOrderChange {
            $locked = $this->changeable($order);
            $start = CarbonImmutable::parse($locked->ends_on->toDateString(), 'UTC')->addDay();
            if ($start->addDays(self::LATE_DAYS)->toDateString() < $this->orders->today()) {
                throw ValidationException::withMessages(['order' => __('licensing:errors.ended')]);
            }
            $plan = LicensePlan::query()->findOrFail($locked->license_plan_id);
            $end = Orders::lastDay($start, $plan->term_months);
            $prices = $start->toDateString() <= $locked->price_locked_until->toDateString() ? $locked : $plan;
            $bill = $this->orders->bill($locked, $plan->name, [['full', $locked->full_seats, $prices->full_price], ['light', $locked->light_seats, $prices->light_price]], $start->toDateString(), $end, $actor);

            return $this->open($locked, 'renewal', $bill, [
                'full_seats' => $locked->full_seats, 'light_seats' => $locked->light_seats,
                'full_price' => $prices->full_price, 'light_price' => $prices->light_price, 'ends_on' => $end,
            ], $actor);
        }, 3);
    }

    /** An issued invoice is cancelled first; a draft is thrown away. */
    public function withdraw(LicenseOrder $order, User $actor): void
    {
        DB::transaction(function () use ($order, $actor): void {
            $locked = $this->orders->locked($order->id);
            $change = LicenseOrderChange::query()->where('license_order_id', $locked->id)->where('status', 'open')->lockForUpdate()->first();
            if ($change === null) {
                return;
            }
            $invoice = $change->invoice_id === null ? null : $this->invoices->state($change->invoice_id);
            $draft = ($invoice['status'] ?? '') === 'draft' ? $change->invoice_id : null;
            if ($invoice !== null && $draft === null && ! $invoice['void']) {
                throw ValidationException::withMessages(['order' => __('licensing:errors.cancel_invoice')]);
            }
            $change->update(['status' => 'withdrawn', ...($draft !== null ? ['invoice_id' => null] : [])]);
            if ($draft !== null) {
                $this->invoices->discard($draft, $actor);
            }
            $this->orders->log($locked, 'change_withdrawn', $actor);
        }, 3);
    }

    /** The invoice of a change is paid. Safe to be told twice; another amount is for a person. */
    public function paid(string $invoiceId): void
    {
        DB::transaction(function () use ($invoiceId): void {
            $orderId = LicenseOrderChange::query()->where('invoice_id', $invoiceId)->where('status', 'open')->first()?->license_order_id;
            if ($orderId === null) {
                return;
            }
            // The order first, as everywhere, so no two wait for each other.
            $order = $this->orders->locked($orderId);
            $change = LicenseOrderChange::query()->where('invoice_id', $invoiceId)->where('status', 'open')->lockForUpdate()->first();
            if ($change === null) {
                return;
            }
            if (! $this->orders->settles($invoiceId, $change->net_minor, $order->currency)) {
                $this->orders->review($order);

                return;
            }
            $change->update(['status' => 'applied']);
            $order->update([
                ...$change->only(['full_seats', 'light_seats', 'full_price', 'light_price']), 'ends_on' => $change->ends_on->toDateString(),
                ...($change->kind === 'renewal' ? ['renewal_notice' => null] : []),
            ]);
            $event = $change->kind === 'renewal' ? 'renewed' : 'seats_added';
            // Under review nothing is signed; the next issue then has the change in it.
            $order->status === 'review' ? $this->orders->log($order, $event, null) : $this->orders->due($order, $event);
        }, 3);
    }

    /** Daily: payments nobody told about, licenses that end soon, and the invoice of their next term. */
    public function check(): void
    {
        foreach (LicenseOrderChange::query()->where('status', 'open')->whereNotNull('invoice_id')->orderBy('id')->get() as $change) {
            if ($change->invoice_id !== null && ($this->invoices->state($change->invoice_id)['settled'] ?? false)) {
                $this->paid($change->invoice_id);
            }
        }
        $today = $this->orders->today();
        $last = CarbonImmutable::parse($today, 'UTC')->addDays(max(self::NOTICES) + 1)->toDateString();
        $ending = LicenseOrder::query()->where('channel', 'direct')->whereIn('status', ['paid', 'active'])->where('ends_on', '>=', $today)->where('ends_on', '<', $last)->orderBy('id')->get();
        foreach ($ending as $order) {
            $this->remind($order, $today);
        }
    }

    private function remind(LicenseOrder $order, string $today): void
    {
        $days = (int) CarbonImmutable::parse($today, 'UTC')->diffInDays(CarbonImmutable::parse($order->ends_on->toDateString(), 'UTC'));
        $step = match (true) {
            $days <= 7 => 7,
            $days <= 30 => 30,
            default => 60,
        };
        if ($order->renewal_notice !== null && $order->renewal_notice <= $step) {
            return;
        }
        $order->update(['renewal_notice' => $step]);
        $message = 'licensing:notice.ending';
        $actor = $this->orders->managers()[0] ?? null;
        if ($step <= self::DRAFT_DAYS && $order->renews && $actor !== null && ! $this->hasOpen($order)) {
            try {
                $this->renew($order, $actor);
                $message = 'licensing:notice.renewal_drafted';
            } catch (ValidationException) {
                $message = 'licensing:notice.renewal_failed';
            }
        }
        $this->orders->tell($message, $order);
    }

    public function hasOpen(LicenseOrder $order): bool
    {
        return LicenseOrderChange::query()->where('license_order_id', $order->id)->where('status', 'open')->exists();
    }

    private function changeable(LicenseOrder $order): LicenseOrder
    {
        $locked = $this->orders->locked($order->id);
        if ($locked->channel !== 'direct' || ! in_array($locked->status, ['paid', 'active'], true)) {
            throw ValidationException::withMessages(['order' => __('licensing:errors.not_active')]);
        }
        if ($this->hasOpen($locked)) {
            throw ValidationException::withMessages(['order' => __('licensing:errors.open_change')]);
        }

        return $locked;
    }

    /**
     * @param  array{invoice_id: string, net_minor: int}  $bill
     * @param  array{full_seats: int, light_seats: int, full_price: string, light_price: string, ends_on: string}  $result
     */
    private function open(LicenseOrder $order, string $kind, array $bill, array $result, User $actor): LicenseOrderChange
    {
        $change = LicenseOrderChange::query()->create([...$bill, ...$result, 'license_order_id' => $order->id, 'kind' => $kind, 'status' => 'open']);
        $this->orders->log($order, $kind === 'renewal' ? 'renewal_ordered' : 'seats_ordered', $actor);

        return $change;
    }

    /** @return array{int, int} days left with today, and days of the whole term */
    public static function days(string $end, int $months, string $today): array
    {
        $after = CarbonImmutable::parse($end, 'UTC')->addDay();
        $term = (int) $after->subMonthsNoOverflow($months)->diffInDays($after);

        return [min($term, (int) CarbonImmutable::parse($today, 'UTC')->diffInDays($after)), $term];
    }

    /** The price for the days that are left, with two decimals. */
    public static function share(string $price, int $left, int $term): string
    {
        return (string) BigDecimal::of($price)->multipliedBy($left)->dividedBy($term, 2, RoundingMode::HalfUp);
    }

    /**
     * What the licenses bring per month and year, what ends in 90 days and what
     * ended in the last year without another term, each per currency.
     *
     * @return list<array{currency: string, monthly: int, yearly: int, licenses: int, ending: int, ending_monthly: int, lost: int, lost_monthly: int}>
     */
    public function overview(): array
    {
        $today = CarbonImmutable::parse($this->orders->today(), 'UTC');
        $day = $today->toDateString();
        $terms = LicensePlan::query()->get()->keyBy('id');
        $orders = LicenseOrder::query()->whereIn('status', ['pending_payment', 'paid', 'active', 'review'])->where('ends_on', '>=', $today->subYear()->toDateString())->orderBy('id')->get();
        // Sold anew for the same installation: not lost.
        $live = $orders->filter(fn (LicenseOrder $o): bool => $o->ends_on->toDateString() >= $day)->map(fn (LicenseOrder $o): string => $o->instance_id)->all();
        $sums = [];
        foreach ($orders as $order) {
            $yearly = self::yearly($order, $terms->get($order->license_plan_id)->term_months ?? 12);
            $sum = $sums[$order->currency] ?? ['yearly' => 0, 'licenses' => 0, 'ending' => 0, 'ending_yearly' => 0, 'lost' => 0, 'lost_yearly' => 0];
            $end = $order->ends_on->toDateString();
            if ($end >= $day) {
                $sum['yearly'] += $yearly;
                $sum['licenses']++;
                if ($end <= $today->addDays(90)->toDateString()) {
                    $sum['ending']++;
                    $sum['ending_yearly'] += $yearly;
                }
            } elseif (! in_array($order->instance_id, $live, true)) {
                $sum['lost']++;
                $sum['lost_yearly'] += $yearly;
            }
            $sums[$order->currency] = $sum;
        }
        ksort($sums);
        $monthly = fn (int $minor): int => BigDecimal::of($minor)->dividedBy(12, 0, RoundingMode::HalfUp)->toInt();

        return array_map(fn (string $currency, array $s): array => [
            'currency' => $currency, 'monthly' => $monthly($s['yearly']), 'yearly' => $s['yearly'], 'licenses' => $s['licenses'],
            'ending' => $s['ending'], 'ending_monthly' => $monthly($s['ending_yearly']), 'lost' => $s['lost'], 'lost_monthly' => $monthly($s['lost_yearly']),
        ], array_keys($sums), array_values($sums));
    }

    private static function yearly(LicenseOrder $order, int $months): int
    {
        $term = BigDecimal::of($order->full_price)->multipliedBy($order->full_seats)->plus(BigDecimal::of($order->light_price)->multipliedBy($order->light_seats));

        return Amount::line('12', (string) $term->dividedBy(max(1, $months), 10, RoundingMode::HalfUp), $order->currency);
    }
}
