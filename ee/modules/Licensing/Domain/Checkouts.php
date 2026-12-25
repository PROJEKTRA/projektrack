<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Licensing\Domain;

use App\Documents\Numbers;
use App\Domain\Money\Amount;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Licensing\Contracts\MerchantOfRecord;
use Modules\Licensing\Contracts\PaymentMessage;

/**
 * Licenses bought online (PRD-LIC-09). The merchant of record takes the money
 * and tells about it; its message, never the return of the buyer, makes the
 * order. What was agreed is kept here, and an amount that differs is for a person.
 */
final class Checkouts
{
    public function __construct(
        private readonly MerchantOfRecord $provider,
        private readonly Orders $orders,
        private readonly Numbers $numbers,
        private readonly TenantContext $tenant,
    ) {}

    /** @return Collection<int, LicensePlan> empty when nothing is sold online */
    public function plans(): Collection
    {
        return $this->provider->configured()
            ? LicensePlan::query()->where('active', true)->whereNotNull('provider_product')->orderBy('name')->get()
            : new Collection;
    }

    /**
     * @param  array{full_seats: int, light_seats: int, instance_id: string, domain: string, customer_name: string, email: string}  $data
     * @param  callable(string): string  $page  the page of the buyer for a secret
     * @return string address of the payment page
     *
     * @throws ProviderUnavailable
     */
    public function start(LicensePlan $plan, array $data, string $locale, callable $page): string
    {
        if ($this->running($data['instance_id'])) {
            throw ValidationException::withMessages(['instance_id' => __('licensing:errors.open_order')]);
        }
        $price = BigDecimal::of($plan->full_price)->multipliedBy($data['full_seats'])->plus(BigDecimal::of($plan->light_price)->multipliedBy($data['light_seats']));
        $secret = Str::random(43);
        $checkout = LicenseCheckout::query()->create([
            ...$data, ...$plan->only(['full_price', 'light_price', 'currency']), 'license_plan_id' => $plan->id, 'locale' => $locale,
            'secret_hash' => hash('sha256', $secret), 'net_minor' => Amount::line('1', (string) $price, $plan->currency),
        ]);

        return $this->provider->checkout($checkout, (string) $plan->provider_product, $page($secret));
    }

    private function running(string $instance): bool
    {
        return LicenseOrder::query()->where('instance_id', $instance)->whereIn('status', ['pending_payment', 'paid', 'active', 'review'])->where('ends_on', '>=', $this->orders->today())->exists();
    }

    /** Daily: what nobody paid for is forgotten after a month. */
    public function prune(): void
    {
        LicenseCheckout::query()->whereNull('license_order_id')->where('created_at', '<', now()->subDays(30))->delete();
    }

    public function find(string $secret): ?LicenseCheckout
    {
        return LicenseCheckout::query()->where('secret_hash', hash('sha256', $secret))->first();
    }

    /** False when an earlier message is still missing: the provider sends this one again. */
    public function take(PaymentMessage $message): bool
    {
        return DB::transaction(function () use ($message): bool {
            $checkout = LicenseCheckout::query()->whereKey($message->checkoutId)->lockForUpdate()->first();
            if ($checkout === null) {
                Log::warning('A payment message names a checkout that is not known', ['event' => $message->id]);

                return true;
            }
            $order = $checkout->license_order_id === null ? null : $this->orders->locked($checkout->license_order_id);
            if ($order === null && $message->type !== PaymentMessage::BOUGHT) {
                return false;
            }
            $new = DB::table('license_provider_events')->insertOrIgnore(['tenant_id' => $this->tenant->id(), 'event_id' => $message->id, 'type' => $message->type, 'created_at' => now()]);
            if ($new === 0) {
                return true;
            }
            if ($order === null) {
                $this->buy($checkout, $message);
            } elseif ($order->status !== 'cancelled') {
                $this->apply($order, $message);
            } elseif ($message->type !== PaymentMessage::STOPPED) {
                // Paid again after the order was cancelled here: somebody has to look.
                $this->orders->log($order, $message->type, null);
                $this->orders->tell('licensing:notice.review', $order);
            }

            return true;
        }, 3);
    }

    private function buy(LicenseCheckout $checkout, PaymentMessage $message): void
    {
        $plan = LicensePlan::query()->findOrFail($checkout->license_plan_id);
        // A license is read by the day in UTC: from tomorrow it would be refused until then.
        $start = CarbonImmutable::parse(min($this->orders->today(), now()->utc()->toDateString()), 'UTC');
        $order = new LicenseOrder([
            ...$checkout->only(['license_plan_id', 'full_seats', 'light_seats', 'instance_id', 'domain', 'customer_name', 'full_price', 'light_price', 'currency', 'net_minor']),
            'channel' => 'checkout', 'onboarding_price' => '0', 'buyer_email' => $checkout->email, 'buyer_locale' => $checkout->locale, 'provider_subscription' => $message->subscription,
            'license_id' => 'lic_'.strtoupper((string) Str::ulid()), 'serial' => 0, 'status' => 'paid', 'renews' => $message->subscription !== null,
            'starts_on' => $start->toDateString(), 'ends_on' => Orders::lastDay($start, $plan->term_months),
            'price_locked_until' => $plan->price_lock_months === 0 ? $start->toDateString() : Orders::lastDay($start, $plan->price_lock_months),
        ]);
        // Two payments for one installation wait for each other: the second one is for a person, as is one beside a direct order.
        Tenant::query()->whereKey($this->tenant->id())->lockForUpdate()->firstOrFail();
        $why = match (true) {
            $this->provider->test() => 'test_payment',
            $this->running($checkout->instance_id) => 'second_license',
            ! $this->agreed($order, $message) => 'amount_differs',
            default => null,
        };
        $order->number = $this->numbers->next('license_order', 'LO');
        $order->save();
        $checkout->update(['license_order_id' => $order->id]);
        $this->orders->log($order, 'bought', null);
        if ($why === null) {
            $this->orders->due($order, 'paid');
        } else {
            $this->orders->review($order, $why);
        }
    }

    private function apply(LicenseOrder $order, PaymentMessage $message): void
    {
        if ($message->type === PaymentMessage::STOPPED || $message->type === PaymentMessage::RESUMED) {
            $renews = $message->type === PaymentMessage::RESUMED;
            if ($order->renews !== $renews) {
                $order->update(['renews' => $renews]);
                $this->orders->log($order, $renews ? 'renewal_on' : 'renewal_off', null);
            }

            return;
        }
        if ($message->type !== PaymentMessage::RENEWED || $this->provider->test()) {
            $this->orders->review($order, $message->type === PaymentMessage::RENEWED ? 'test_payment' : $message->type);

            return;
        }
        // A term that waits for a person comes first.
        $waits = LicenseOrderChange::query()->where('license_order_id', $order->id)->where('status', 'review')->orderByDesc('id')->first();
        $start = CarbonImmutable::parse(($waits ?? $order)->ends_on->toDateString(), 'UTC')->addDay();
        $end = Orders::lastDay($start, LicensePlan::query()->findOrFail($order->license_plan_id)->term_months);
        if ($waits !== null || ! $this->agreed($order, $message)) {
            LicenseOrderChange::query()->create([
                ...$order->only(['full_seats', 'light_seats', 'full_price', 'light_price']), 'license_order_id' => $order->id, 'kind' => 'renewal', 'status' => 'review',
                'starts_on' => $start->toDateString(), 'ends_on' => $end, 'net_minor' => $message->netMinor,
            ]);
            $this->orders->review($order, 'amount_differs');

            return;
        }
        $order->update(['ends_on' => $end]);
        if ($order->status === 'review') {
            $this->orders->log($order, 'renewed', null);
        } else {
            $this->orders->due($order, 'renewed');
        }
    }

    private function agreed(LicenseOrder $order, PaymentMessage $message): bool
    {
        return $message->netMinor === $order->net_minor && $message->currency === $order->currency;
    }
}
