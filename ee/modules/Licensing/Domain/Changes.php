<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Licensing\Domain;

use App\Domain\Money\Amount;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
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
            [$fullPrice, $lightPrice] = self::share($this->terms($locked, $plan), $today);
            // Less than half a cent is nothing to pay either.
            $free = Amount::line((string) $full, $fullPrice, $locked->currency) + Amount::line((string) $light, $lightPrice, $locked->currency) === 0;
            $bill = $free ? ['invoice_id' => null, 'net_minor' => 0] : $this->orders->bill($locked, $plan->name, [['full', $full, $fullPrice], ['light', $light, $lightPrice]], $today, $end, $actor);

            $change = $this->open($locked, 'seats', $bill, [
                'full_seats' => $locked->full_seats + $full, 'light_seats' => $locked->light_seats + $light,
                'full_price' => $locked->full_price, 'light_price' => $locked->light_price, 'added_full' => $full, 'added_light' => $light, 'starts_on' => $today, 'ends_on' => $end, 'accepted' => $free,
            ], $actor);
            if ($free) {
                // Nothing to pay: it counts at once.
                $this->orders->due($locked, $this->apply($locked, $change));
            }

            return $change;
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
            $bill = $this->orders->bill($locked, $plan->name, [['full', $locked->full_seats, $prices->full_price], ['light', $locked->light_seats, $prices->light_price]], $start->toDateString(), $end, $actor, true);

            return $this->open($locked, 'renewal', $bill, [
                'full_seats' => $locked->full_seats, 'light_seats' => $locked->light_seats,
                'full_price' => $prices->full_price, 'light_price' => $prices->light_price, 'starts_on' => $start->toDateString(), 'ends_on' => $end,
            ], $actor);
        }, 3);
    }

    /** An issued invoice is cancelled first; a draft is thrown away. */
    public function withdraw(LicenseOrder $order, User $actor): void
    {
        DB::transaction(function () use ($order, $actor): void {
            $locked = $this->orders->locked($order->id);
            $change = LicenseOrderChange::query()->where('license_order_id', $locked->id)->whereIn('status', ['open', 'review'])->orderByDesc('id')->lockForUpdate()->first();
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
            if ($change->kind === 'seats') {
                $locked->update(['renewal_notice' => self::unseen($locked)]);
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
                $change->update(['status' => 'review']);
                $this->orders->review($order, 'amount_differs');

                return;
            }
            $event = $this->apply($order, $change);
            // Under review nothing is signed; the next issue then has the change in it.
            $order->status === 'review' ? $this->orders->log($order, $event, null) : $this->orders->due($order, $event);
        }, 3);
    }

    /** @return string the event */
    private function apply(LicenseOrder $order, LicenseOrderChange $change): string
    {
        $change->update(['status' => 'applied']);
        $order->update([
            'full_seats' => $order->full_seats + $change->added_full, 'light_seats' => $order->light_seats + $change->added_light, 'ends_on' => $change->ends_on->toDateString(),
            'renewal_notice' => $change->kind === 'renewal' ? null : self::unseen($order),
        ]);

        return $change->kind === 'renewal' ? 'renewed' : 'seats_added';
    }

    /** No next term was drafted while more users were ordered: the check tries again. */
    private static function unseen(LicenseOrder $order): ?int
    {
        return $order->renewal_notice === null ? null : max(self::NOTICES);
    }

    /** Its invoice was given back in full: so is what it brought, unless a later term was paid with it. */
    private function reverse(LicenseOrder $order, LicenseOrderChange $change, User $actor): void
    {
        $change->update(['status' => 'reversed']);
        if ($order->ends_on->toDateString() === $change->ends_on->toDateString()) {
            // Users added later paid for this term too.
            if ($change->kind === 'renewal' && LicenseOrderChange::query()->where('license_order_id', $order->id)->where('status', 'applied')->where('kind', 'seats')->whereNotNull('invoice_id')->where('id', '>', $change->id)->exists()) {
                throw ValidationException::withMessages(['order' => __('licensing:errors.later_change')]);
            }
            $order->update($change->kind === 'renewal'
                ? ['ends_on' => CarbonImmutable::parse($change->starts_on->toDateString(), 'UTC')->subDay()->toDateString(), 'renewal_notice' => null]
                : ['full_seats' => max(1, $order->full_seats - $change->added_full), 'light_seats' => max(0, $order->light_seats - $change->added_light)]);
        }
        $this->orders->log($order, 'change_reversed', $actor);
    }

    /**
     * A person looked at an order under review: what was paid counts as it is,
     * what was given back in full is taken back, and the license is issued again.
     */
    public function checked(LicenseOrder $order, User $actor): void
    {
        DB::transaction(function () use ($order, $actor): void {
            $locked = $this->orders->locked($order->id);
            if ($locked->status !== 'review') {
                throw ValidationException::withMessages(['order' => __('licensing:errors.not_active')]);
            }
            $changes = LicenseOrderChange::query()->where('license_order_id', $locked->id)->whereIn('status', ['applied', 'review'])->orderBy('id')->lockForUpdate()->get();
            $changes = $changes->reject(fn (LicenseOrderChange $c): bool => $c->status === 'applied' && ($locked->channel !== 'direct' || $this->orders->fits($c, $locked->currency)));
            $invoices = $changes->mapWithKeys(fn (LicenseOrderChange $c): array => [$c->id => $c->invoice_id === null ? null : $this->invoices->state($c->invoice_id)]);
            [$void, $changes] = $changes->partition(fn (LicenseOrderChange $c): bool => $invoices[$c->id]['void'] ?? false);
            // The last one first: each goes back to what was before it.
            foreach ($void->reverse() as $change) {
                if ($change->status === 'review') {
                    $change->update(['status' => 'withdrawn']);
                } elseif (LicenseOrderChange::query()->where('license_order_id', $locked->id)->where('status', 'open')->exists()) {
                    // It was priced with the term that goes back.
                    throw ValidationException::withMessages(['order' => __('licensing:errors.open_change')]);
                } else {
                    $this->reverse($locked, $change, $actor);
                }
            }
            foreach ($changes as $change) {
                self::mustBePaid($locked, $invoices[$change->id]);
                if ($change->status === 'review') {
                    $this->orders->log($locked, $this->apply($locked, $change), $actor);
                }
                $change->update(['accepted' => true]);
            }
            if ($locked->channel === 'direct' && ! $this->orders->firstIsOver($locked) && ! $this->orders->firstFits($locked)) {
                self::mustBePaid($locked, $locked->invoice_id === null ? null : $this->invoices->state($locked->invoice_id));
                $locked->update(['accepted' => true]);
            }
            $this->orders->log($locked, 'checked', $actor);
            $this->orders->due($locked, 'paid');
        }, 3);
    }

    /** @param array{paid: bool, ...}|null $invoice */
    private static function mustBePaid(LicenseOrder $order, ?array $invoice): void
    {
        if ($order->channel === 'direct' && ($invoice['paid'] ?? false) !== true) {
            throw ValidationException::withMessages(['order' => __('licensing:errors.not_paid')]);
        }
    }

    /** Daily: payments nobody told about, licenses that end soon, and the invoice of their next term. */
    public function check(): void
    {
        foreach (LicenseOrderChange::query()->where('status', 'open')->whereNotNull('invoice_id')->orderBy('id')->get() as $change) {
            if ($change->invoice_id !== null && ($this->invoices->state($change->invoice_id)['paid'] ?? false)) {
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
        return LicenseOrderChange::query()->where('license_order_id', $order->id)->whereIn('status', ['open', 'review'])->exists();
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
     * @param  array{invoice_id: string|null, net_minor: int}  $bill
     * @param  array<string, int|string|bool>  $result
     */
    private function open(LicenseOrder $order, string $kind, array $bill, array $result, User $actor): LicenseOrderChange
    {
        $change = LicenseOrderChange::query()->create([...$bill, ...$result, 'license_order_id' => $order->id, 'kind' => $kind, 'status' => 'open']);
        $this->orders->log($order, $kind === 'renewal' ? 'renewal_ordered' : 'seats_ordered', $actor);

        return $change;
    }

    /**
     * The terms of the order that were paid, each with its prices for one user.
     *
     * @return list<array{from: string, to: string, full: string, light: string}>
     */
    private function terms(LicenseOrder $order, LicensePlan $plan): array
    {
        $start = CarbonImmutable::parse($order->starts_on->toDateString(), 'UTC');
        $terms = [['from' => $start->toDateString(), 'to' => Orders::lastDay($start, $plan->term_months), 'full' => $order->full_price, 'light' => $order->light_price]];
        foreach (LicenseOrderChange::query()->where('license_order_id', $order->id)->where('kind', 'renewal')->where('status', 'applied')->orderBy('id')->get() as $renewal) {
            $terms[] = ['from' => $renewal->starts_on->toDateString(), 'to' => $renewal->ends_on->toDateString(), 'full' => $renewal->full_price, 'light' => $renewal->light_price];
        }

        return $terms;
    }

    /**
     * What one more full and one more light user cost from today: the share of
     * days of the running term, and every later term that is paid already.
     *
     * @param  list<array{from: string, to: string, full: string, light: string}>  $terms
     * @return array{string, string} with four decimals
     */
    public static function share(array $terms, string $today): array
    {
        [$full, $light] = [BigRational::zero(), BigRational::zero()];
        foreach ($terms as $term) {
            if ($term['to'] < $today) {
                continue;
            }
            $after = CarbonImmutable::parse($term['to'], 'UTC')->addDay();
            $days = (int) CarbonImmutable::parse($term['from'], 'UTC')->diffInDays($after);
            $left = (int) CarbonImmutable::parse(max($today, $term['from']), 'UTC')->diffInDays($after);
            $full = $full->plus(BigRational::of($term['full'])->multipliedBy($left)->dividedBy($days));
            $light = $light->plus(BigRational::of($term['light'])->multipliedBy($left)->dividedBy($days));
        }

        return [(string) $full->toScale(4, RoundingMode::HalfUp), (string) $light->toScale(4, RoundingMode::HalfUp)];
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
        // Under review and never signed: a test payment or a second purchase brings nothing yet.
        $orders = LicenseOrder::query()->whereIn('status', ['paid', 'active', 'review'])->whereNot(fn (Builder $q) => $q->where('status', 'review')->whereNull('issued_serial'))->where('ends_on', '>=', $today->subYear()->toDateString())->orderBy('id')->get();
        // Sold anew for the same installation: not lost.
        $live = $orders->filter(fn (LicenseOrder $o): bool => $o->ends_on->toDateString() >= $day)->map(fn (LicenseOrder $o): string => $o->instance_id)->all();
        // Of an installation only the license sold last can be lost.
        $last = $orders->keyBy('instance_id');
        $renewals = LicenseOrderChange::query()->whereIn('license_order_id', $orders->pluck('id'))->where('kind', 'renewal')->where('status', 'applied')->where('starts_on', '<', $today->addDay()->toDateString())->orderBy('id')->get()->keyBy('license_order_id');
        $sums = [];
        foreach ($orders as $order) {
            $yearly = self::yearly($order, $renewals->get($order->id) ?? $order, $terms->get($order->license_plan_id)->term_months ?? 12);
            $sum = $sums[$order->currency] ?? ['yearly' => 0, 'licenses' => 0, 'ending' => 0, 'ending_yearly' => 0, 'lost' => 0, 'lost_yearly' => 0];
            $end = $order->ends_on->toDateString();
            if ($end >= $day) {
                $sum['yearly'] += $yearly;
                $sum['licenses']++;
                if ($end <= $today->addDays(90)->toDateString()) {
                    $sum['ending']++;
                    $sum['ending_yearly'] += $yearly;
                }
            } elseif (! in_array($order->instance_id, $live, true) && $last->get($order->instance_id)?->id === $order->id) {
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

    private static function yearly(LicenseOrder $order, LicenseOrder|LicenseOrderChange $prices, int $months): int
    {
        $term = BigDecimal::of($prices->full_price)->multipliedBy($order->full_seats)->plus(BigDecimal::of($prices->light_price)->multipliedBy($order->light_seats));

        return Amount::line('12', (string) $term->dividedBy(max(1, $months), 10, RoundingMode::HalfUp), $order->currency);
    }
}
