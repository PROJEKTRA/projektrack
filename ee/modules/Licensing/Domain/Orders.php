<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Licensing\Domain;

use App\Audit\AuditLog;
use App\Audit\CanonicalJson;
use App\Authorization\Permissions;
use App\Documents\Numbers;
use App\Documents\Pdf;
use App\I18n\Strings;
use App\Licensing\InvalidLicense;
use App\Licensing\License;
use App\Licensing\LicenseKeys;
use App\Licensing\LicenseToken;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Invoices\Contracts\InvoiceDrafts;
use Throwable;

/**
 * From an accepted order to an active license. The payload is signed offline
 * (ee/licensing/issue.php) and the license is entered here again.
 */
final class Orders
{
    private const int PENDING_DAYS = 14;

    public function __construct(
        private readonly InvoiceDrafts $invoices,
        private readonly Numbers $numbers,
        private readonly TenantContext $tenant,
        private readonly AuditLog $audit,
        private readonly Permissions $permissions,
        private readonly LicenseKeys $keys,
        private readonly CompanyDirectory $companies,
        private readonly Pdf $pdf,
        private readonly Strings $strings,
        private readonly Signer $signer,
    ) {}

    /** @param array{full_seats: int, light_seats: int, instance_id: string, domain: string, starts_on: string, customer_name: string} $data */
    public function confirm(LicensePlan $plan, string $companyId, array $data, User $actor): LicenseOrder
    {
        return DB::transaction(function () use ($plan, $companyId, $data, $actor): LicenseOrder {
            // Two confirmations of one instance wait for each other.
            Tenant::query()->whereKey($this->tenant->id())->lockForUpdate()->first();
            if (LicenseOrder::query()->where('instance_id', $data['instance_id'])->whereIn('status', ['pending_payment', 'paid', 'review'])->exists()) {
                throw ValidationException::withMessages(['instance_id' => __('licensing:errors.open_order')]);
            }
            $start = CarbonImmutable::parse($data['starts_on'], 'UTC');
            $order = new LicenseOrder([
                ...$data, 'license_plan_id' => $plan->id, 'company_id' => $companyId, 'status' => 'pending_payment', 'serial' => 1,
                'license_id' => 'lic_'.strtoupper((string) Str::ulid()), 'ends_on' => self::lastDay($start, $plan->term_months), 'pending_until' => now()->addDays(self::PENDING_DAYS)->endOfDay(),
                ...$plan->only(['full_price', 'light_price', 'onboarding_price', 'currency']), 'price_locked_until' => $plan->price_lock_months === 0 ? $start->toDateString() : self::lastDay($start, $plan->price_lock_months),
            ]);
            $order->fill($this->invoice($order, $plan, $actor));
            $order->number = $this->numbers->next('license_order', 'LO');
            $order->save();
            $this->log($order, 'confirmed', $actor);

            return $order;
        }, 3);
    }

    /** The last day of a term: a term from the 31st ends with a shorter month. */
    public static function lastDay(CarbonImmutable $start, int $months): string
    {
        $end = $start->addMonthsNoOverflow($months);

        return ($end->day === $start->day ? $end->subDay() : $end)->toDateString();
    }

    /** A new draft at the agreed prices after the invoice was cancelled, or credited and refunded in full. */
    public function invoiceAgain(LicenseOrder $order, User $actor): void
    {
        DB::transaction(function () use ($order, $actor): void {
            $locked = $this->locked($order->id);
            // After a change or another term the first invoice no longer says what was sold.
            $changed = LicenseOrderChange::query()->where('license_order_id', $locked->id)->where('status', 'applied')->exists();
            if ($changed || ! in_array($locked->status, ['pending_payment', 'review'], true) || ($this->state($locked)['void'] ?? false) !== true) {
                throw ValidationException::withMessages(['order' => __('licensing:errors.state')]);
            }
            $locked->update([...$this->invoice($locked, LicensePlan::query()->findOrFail($locked->license_plan_id), $actor), 'status' => 'pending_payment', 'accepted' => false, 'serial' => $locked->serial + 1, 'pending_until' => now()->addDays(self::PENDING_DAYS)->endOfDay(), 'reminded_at' => null]);
            $this->log($locked, 'invoiced', $actor);
        }, 3);
    }

    /** An issued invoice is cancelled first; a draft is thrown away. */
    public function cancel(LicenseOrder $order, User $actor): void
    {
        DB::transaction(function () use ($order, $actor): void {
            $locked = $this->locked($order->id);
            if (LicenseOrderChange::query()->where('license_order_id', $locked->id)->where('status', 'open')->exists()) {
                throw ValidationException::withMessages(['order' => __('licensing:errors.open_change')]);
            }
            $invoice = $this->state($locked);
            $draft = ($invoice['status'] ?? '') === 'draft' ? $locked->invoice_id : null;
            if ($locked->status === 'cancelled' || ($invoice !== null && $draft === null && ! $invoice['void'])) {
                throw ValidationException::withMessages(['order' => __('licensing:errors.cancel_invoice')]);
            }
            foreach (LicenseOrderChange::query()->where('license_order_id', $locked->id)->where('status', 'applied')->whereNotNull('invoice_id')->where('ends_on', '>=', $this->today())->get() as $change) {
                if ($this->stands($change->invoice_id)) {
                    throw ValidationException::withMessages(['order' => __('licensing:errors.later_change')]);
                }
            }
            $locked->update(['status' => 'cancelled', ...($draft !== null ? ['invoice_id' => null] : [])]);
            if ($draft !== null) {
                // Fails when it was issued meanwhile: then nothing is cancelled.
                $this->invoices->discard($draft, $actor);
            }
            $this->log($locked, 'cancelled', $actor);
        }, 3);
    }

    /**
     * What is signed offline (ADR-0003 section 3).
     *
     * @return array<string, mixed>
     */
    public function payload(LicenseOrder $order): array
    {
        $active = in_array($order->status, ['paid', 'active'], true);
        if (in_array($order->status, ['cancelled', 'review'], true) || ($active && ! $this->matches($order))) {
            throw ValidationException::withMessages(['order' => __('licensing:errors.review')]);
        }
        $plan = LicensePlan::query()->findOrFail($order->license_plan_id);

        return [
            'v' => 1, 'iss' => 'projektra-licensing', 'license_id' => $order->license_id, 'serial' => $order->serial,
            'customer' => ['id' => $order->number, 'name' => $order->customer_name],
            'edition' => $plan->edition, 'plan' => $plan->key, 'seats' => ['full' => $order->full_seats, 'light' => $order->light_seats],
            'binding' => ['instance_id' => $order->instance_id, 'domains' => [$order->domain]], 'features' => [], 'addons' => [],
            'status' => $active ? 'active' : 'pending_payment', ...($active ? [] : ['status_until' => $order->pending_until?->toIso8601ZuluString()]),
            'not_before' => $order->starts_on->format('Y-m-d').'T00:00:00Z', 'expires_at' => $order->ends_on->copy()->addDay()->format('Y-m-d').'T00:00:00Z',
            'grace' => ['expiry_days' => 14, 'over_seat_days' => 30, 'pending_payment_days' => self::PENDING_DAYS], 'check_in' => ['interval_hours' => 24, 'required' => false],
        ];
    }

    /** The signed license comes back; it must be exactly the one of the order. */
    public function enter(LicenseOrder $order, string $token, ?User $actor): void
    {
        try {
            $license = LicenseToken::decode($token, $this->keys);
        } catch (InvalidLicense) {
            $this->refused($order, $actor);

            throw ValidationException::withMessages(['token' => __('licensing:errors.token')]);
        }
        try {
            $this->accept($order, $token, $license, $actor);
        } catch (ValidationException $e) {
            // Recorded after the rollback, so the refusal stays in the audit log.
            $this->refused($order, $actor);

            throw $e;
        }
    }

    private function accept(LicenseOrder $order, string $token, License $license, ?User $actor): void
    {
        DB::transaction(function () use ($order, $token, $license, $actor): void {
            $locked = $this->locked($order->id);
            $w = $this->payload($locked);
            $has = [
                $license->id, $license->serial, $license->customer, $license->edition->value, $license->plan, $license->fullSeats, $license->lightSeats, $license->instanceId, $license->domains, $license->features, $license->addons,
                $license->declaredStatus, $license->statusUntil?->toIso8601ZuluString(), $license->notBefore->toIso8601ZuluString(), $license->expiresAt->toIso8601ZuluString(), $license->expiryGraceDays,
            ];
            $wanted = [
                $locked->license_id, $locked->serial, $locked->customer_name, $w['edition'], $w['plan'], $locked->full_seats, $locked->light_seats, $locked->instance_id, [$locked->domain], [], [],
                $w['status'], $w['status_until'] ?? null, $w['not_before'], $w['expires_at'], 14,
            ];
            // One license per serial: the customer's instance refuses a second one too.
            // Every signed field, not only those read above: nothing else may differ.
            $signed = json_decode((string) base64_decode(strtr(explode('.', trim($token))[1] ?? '', '-_', '+/'), true), true);
            $same = is_array($signed) && CanonicalJson::encode(array_diff_key($signed, ['kid' => true, 'issued_at' => true])) === CanonicalJson::encode($w);
            if ($has !== $wanted || ! $same || ($locked->issued_serial === $locked->serial && $locked->token !== trim($token))) {
                throw ValidationException::withMessages(['token' => __('licensing:errors.other')]);
            }
            $locked->update(['token' => trim($token), 'issued_serial' => $locked->serial, 'status' => $locked->status === 'paid' ? 'active' : $locked->status]);
            $this->log($locked, $locked->status === 'active' ? 'activated' : 'issued', $actor);
            if ($locked->status === 'active' && $locked->buyer_email !== null) {
                SendLicense::dispatch($locked->tenant_id, $locked->id);
            }
        }, 3);
    }

    /** Who tried to enter a license that was refused; never the license itself. */
    private function refused(LicenseOrder $order, ?User $actor): void
    {
        $this->audit->record('licensing.order.refused', $order, ['number' => $order->number, 'serial' => $order->serial], $actor);
    }

    public function downloaded(LicenseOrder $order, User $actor): void
    {
        $this->log($order, 'downloaded', $actor);
    }

    /**
     * Payment arrived: a new issue with the next serial is due. Safe to be told
     * twice. Anything but the agreed invoice, paid in full, is for a person.
     */
    public function paid(string $invoiceId): void
    {
        DB::transaction(function () use ($invoiceId): void {
            $order = LicenseOrder::query()->where('invoice_id', $invoiceId)->whereIn('status', ['pending_payment', 'review'])->lockForUpdate()->first();
            if ($order === null) {
                return;
            }
            if (! $this->matches($order)) {
                $this->review($order);

                return;
            }
            $this->due($order, 'paid');
        }, 3);
    }

    /** A new issue with the next serial: signed here when that is switched on, otherwise by a person. */
    public function due(LicenseOrder $order, string $event): void
    {
        $order->update(['status' => 'paid', 'serial' => $order->serial + 1]);
        $this->log($order, $event, null);
        if ($this->signer->configured()) {
            IssueLicense::dispatch($order->tenant_id, $order->id);
        } else {
            DB::afterCommit(fn () => $this->tell('licensing:notice.paid', $order));
        }
    }

    public function renews(LicenseOrder $order, User $actor): void
    {
        DB::transaction(function () use ($order, $actor): void {
            $locked = $this->locked($order->id);
            if ($locked->channel !== 'direct') {
                throw ValidationException::withMessages(['order' => __('licensing:errors.not_active')]);
            }
            $locked->update(['renews' => ! $locked->renews]);
            $this->log($locked, $locked->renews ? 'renewal_on' : 'renewal_off', $actor);
        }, 3);
    }

    /** Only a paid order, and only once per serial: the job may run twice. */
    public function issue(string $orderId): void
    {
        $order = LicenseOrder::query()->find($orderId);
        if ($order === null || $order->status !== 'paid' || ! $this->signer->configured()) {
            return;
        }
        $this->enter($order, $this->signer->sign($this->payload($order)), null);
    }

    /** The license could not be signed here: a person does it. */
    public function notSigned(string $orderId): void
    {
        $order = LicenseOrder::query()->find($orderId);
        if ($order !== null && $order->status === 'paid') {
            $this->tell('licensing:notice.paid', $order);
        }
    }

    /**
     * Daily: payments nobody told about, money that was given back, and orders
     * whose grace ended unpaid (told once).
     */
    public function check(): int
    {
        $told = 0;
        foreach (LicenseOrder::query()->whereIn('status', ['pending_payment', 'paid', 'active', 'review'])->get() as $row) {
            // Everything is decided on the locked order.
            $told += DB::transaction(function () use ($row): int {
                $order = $this->locked($row->id);
                if ($order->channel !== 'direct') {
                    // The merchant of record tells about payments, there is no invoice here.
                    return 0;
                }
                $invoice = $this->state($order);
                if (in_array($order->status, ['paid', 'active'], true)) {
                    // A term that ended is history.
                    return $order->ends_on->toDateString() >= $this->today() && ! $this->matches($order) ? $this->review($order) : 0;
                }
                if ($order->status === 'review' ? $this->matches($order) : ($order->status === 'pending_payment' && $invoice !== null && $invoice['settled'])) {
                    $this->paid((string) $order->invoice_id);

                    return 1;
                }
                if ($order->status !== 'pending_payment' || $order->reminded_at !== null || $order->pending_until?->isPast() !== true || ($invoice['due_date'] ?? '') >= $this->today()) {
                    return 0;
                }
                $order->update(['reminded_at' => now()]);
                $this->log($order, 'overdue', null);
                DB::afterCommit(fn () => $this->tell('licensing:notice.overdue', $order));

                return 1;
            }, 3);
        }

        return $told;
    }

    /** @return array{status: string, currency: string, net_minor: int, settled: bool, void: bool, due_date: string|null}|null */
    private function state(LicenseOrder $order): ?array
    {
        return $order->invoice_id === null ? null : $this->invoices->state($order->invoice_id);
    }

    /** What counts today was invoiced and paid as agreed, or a person accepted it, and nothing waits for one. */
    private function matches(LicenseOrder $order): bool
    {
        $changes = LicenseOrderChange::query()->where('license_order_id', $order->id)->whereIn('status', ['applied', 'review'])->orderBy('id')->get();
        if ($changes->contains('status', 'review')) {
            return false;
        }

        return $order->channel !== 'direct'
            || ($changes->every(fn (LicenseOrderChange $c): bool => $this->fits($c, $order->currency)) && ($this->firstIsOver($order) || $this->firstFits($order)));
    }

    /** The invoice of a change is as agreed or was accepted; one for a term that ended is history. */
    public function fits(LicenseOrderChange $change, string $currency): bool
    {
        return $change->ends_on->toDateString() < $this->today()
            || ($change->accepted ? $change->invoice_id === null || $this->stands($change->invoice_id) : $this->settles($change->invoice_id, $change->net_minor, $currency));
    }

    public function firstFits(LicenseOrder $order): bool
    {
        return $order->accepted ? $this->stands($order->invoice_id) : $this->settles($order->invoice_id, $order->net_minor, $order->currency);
    }

    /** Another term has begun: the first invoice is history. */
    public function firstIsOver(LicenseOrder $order): bool
    {
        return LicenseOrderChange::query()->where('license_order_id', $order->id)->where('kind', 'renewal')->where('status', 'applied')->where('starts_on', '<', CarbonImmutable::parse($this->today(), 'UTC')->addDay()->toDateString())->exists();
    }

    /** Accepted as it is, as long as nothing of it is open again. */
    private function stands(?string $invoiceId): bool
    {
        $invoice = $invoiceId === null ? null : $this->invoices->state($invoiceId);

        return $invoice !== null && $invoice['paid'] && ! $invoice['void'];
    }

    public function settles(?string $invoiceId, int $net, string $currency): bool
    {
        $invoice = $invoiceId === null ? null : $this->invoices->state($invoiceId);

        return $invoice !== null && $invoice['settled'] && $invoice['net_minor'] === $net && $invoice['currency'] === $currency;
    }

    /** Something is not as agreed: nothing is signed until a person looked. The event says what; news are told also while one is at it. */
    public function review(LicenseOrder $order, string $event = 'review'): int
    {
        if ($order->status === 'review' && $event === 'review') {
            return 0;
        }
        $order->update(['status' => 'review']);
        $this->log($order, $event, null);
        DB::afterCommit(fn () => $this->tell('licensing:notice.review', $order));

        return 1;
    }

    /** @return array{invoice_id: string, net_minor: int} */
    private function invoice(LicenseOrder $order, LicensePlan $plan, User $actor): array
    {
        return $this->bill($order, $plan->name, [['full', $order->full_seats, $order->full_price], ['light', $order->light_seats, $order->light_price], ['onboarding', 1, $order->onboarding_price]], $order->starts_on->toDateString(), $order->ends_on->toDateString(), $actor);
    }

    /**
     * An invoice draft for users and a period; a person checks and issues it.
     *
     * @param  list<array{string, int, string}>  $items  full, light or onboarding, the quantity and the price
     * @return array{invoice_id: string, net_minor: int}
     */
    public function bill(LicenseOrder $order, string $plan, array $items, string $from, string $to, User $actor, bool $inAdvance = false): array
    {
        $today = $this->today();
        $company = $order->company_id === null ? null : $this->companies->billing($order->company_id, $today);
        if ($order->company_id === null || $company === null) {
            throw ValidationException::withMessages(['order' => __('licensing:errors.state')]);
        }
        if ($company['currency'] !== $order->currency) {
            throw ValidationException::withMessages(['company_id' => $text = __('licensing:errors.company_currency', ['currency' => $order->currency]), 'order' => $text]);
        }
        $locale = $company['document_locale'];
        if (! $this->pdf->speaks(['licensing:line.'], $locale)) {
            throw ValidationException::withMessages(['company_id' => $text = __('licensing:errors.language'), 'order' => $text]);
        }
        $format = $this->pdf->format($locale);
        $args = ['from' => $format->day($from), 'to' => $format->day($to)];
        $lines = [];
        foreach ($items as [$key, $quantity, $price]) {
            if ($quantity > 0 && BigDecimal::of($price)->isPositive()) {
                $text = $this->strings->get("licensing:line.{$key}", $args, $locale);
                $lines[] = ['description' => "{$plan}: {$text}", 'quantity' => (string) $quantity, 'unit' => 'piece', 'unit_price' => $price, 'rate_class' => 'standard'];
            }
        }
        // Delivered today: that is the day of supply on the invoice. The next term is billed in advance, so its invoice names the period.
        $id = $inAdvance ? $this->invoices->draft($order->company_id, $from, $to, $lines, $actor, true) : $this->invoices->draft($order->company_id, $today, $today, $lines, $actor);
        // An order whose invoice could never be issued is not confirmed.
        $never = array_filter($this->invoices->problems($id), fn (string $key): bool => preg_match('/^(tax_|customer_|language|negative_total)/', $key) === 1, ARRAY_FILTER_USE_KEY);
        if ($never !== []) {
            throw ValidationException::withMessages(['company_id' => array_values($never), 'order' => array_values($never)]);
        }

        return ['invoice_id' => $id, 'net_minor' => $this->invoices->state($id)['net_minor'] ?? 0];
    }

    public function today(): string
    {
        return now($this->tenant->current()->timezone)->toDateString();
    }

    /** Whoever decides about an order locks it here. A corrected invoice was replaced: the one that stands counts. */
    public function locked(string $id): LicenseOrder
    {
        $order = LicenseOrder::query()->whereKey($id)->lockForUpdate()->firstOrFail();
        foreach ([$order, ...LicenseOrderChange::query()->where('license_order_id', $id)->whereIn('status', ['open', 'review', 'applied'])->get()] as $billed) {
            $standing = $billed->invoice_id === null ? null : $this->invoices->standing($billed->invoice_id);
            if ($standing !== null && $standing !== $billed->invoice_id) {
                $billed->update(['invoice_id' => $standing]);
            }
        }

        return $order;
    }

    /** A mail server that is down never breaks a payment or the daily check. */
    public function tell(string $message, LicenseOrder $order): void
    {
        foreach ($this->managers() as $user) {
            try {
                $user->notify(new OrderNotice($message, $order->number, $order->id));
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /** @return list<User> who may sell licenses, the longest here first */
    public function managers(): array
    {
        return array_values(User::query()->whereNotIn('user_type', ['portal', 'service'])->whereNull('deactivated_at')->orderBy('id')->get()->filter(fn (User $u): bool => $this->permissions->allows($u, 'licensing.subscriptions.manage'))->all());
    }

    public function log(LicenseOrder $order, string $event, ?User $actor): void
    {
        LicenseOrderEvent::query()->create(['license_order_id' => $order->id, 'event' => $event, 'actor_id' => $actor?->id]);
        $this->audit->record("licensing.order.{$event}", $order, ['number' => $order->number, 'serial' => $order->serial], $actor);
    }
}
