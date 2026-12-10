<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Audit\AuditLog;
use App\Audit\CanonicalJson;
use App\Documents\Numbers;
use App\Documents\Pdf;
use App\Domain\Money\Amount;
use App\Models\User;
use App\Settings\Settings;
use App\SharedLinks\SharedLinks;
use App\Tenancy\TenantContext;
use Brick\Math\BigInteger;
use Brick\Math\BigRational;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Invoices\Contracts\DocumentBasis;
use Modules\Projects\Contracts\ProjectStarter;
use Modules\Rates\Contracts\RoleRates;

/**
 * Quotes: writing, sending, the decision of the customer and the project that
 * follows (S-0995, S-0997). A sent version is sealed; changing it makes the
 * next one.
 *
 * @phpstan-type LineData array{id: string|null, kind: string, job_role_id: string|null, description: string, quantity: string, unit: string, unit_price: string, unit_cost: string|null, discount_ppm: int, rate_class: string, choice: string}
 * @phpstan-type QuoteData array{title: string, valid_until: string, discount_ppm: int, intro: string|null, closing: string|null, lines: list<LineData>}
 */
final class Quotes
{
    /** Texts sealed with a sent quote. */
    private const array LABELS = ['quotes:document.', 'invoices:unit.', 'invoices:legal_notice.'];

    public function __construct(
        private readonly CompanyDirectory $companies,
        private readonly RoleRates $rates,
        private readonly DocumentBasis $basis,
        private readonly ProjectStarter $projects,
        private readonly Numbers $numbers,
        private readonly TenantContext $tenant,
        private readonly Settings $settings,
        private readonly SharedLinks $links,
        private readonly Pdf $pdf,
        private readonly AuditLog $audit,
    ) {}

    public function today(): string
    {
        return now($this->tenant->current()->timezone)->toDateString();
    }

    public function create(string $companyId, string $title, User $actor): Quote
    {
        $company = $this->companies->billing($companyId, $this->today());
        abort_if($company === null || ! $this->companies->isActive($companyId), 404);
        $days = $this->settings->get('quotes.valid_days');
        $closing = $this->settings->get('quotes.closing');

        return DB::transaction(function () use ($company, $title, $actor, $days, $closing): Quote {
            $quote = Quote::query()->create(['number' => $this->numbers->next('quote', 'Q'), 'title' => $title, 'company_id' => $company['id'], 'currency' => $company['currency'], 'created_by' => $actor->id]);
            QuoteVersion::query()->create(['quote_id' => $quote->id, 'version' => 1, 'status' => 'draft', 'valid_until' => now($this->tenant->current()->timezone)->addDays(is_int($days) ? $days : 30)->toDateString(), 'closing' => is_string($closing) ? $closing : null]);
            $this->audit->record('quotes.created', $quote, ['number' => $quote->number], $actor);

            return $quote;
        }, 3);
    }

    /**
     * Saves the draft, or starts the next version from a sent one.
     *
     * @param  QuoteData  $data
     * @param  bool  $costs  whether the person may see and set costs; otherwise they stay as they were
     */
    public function save(Quote $quote, array $data, User $actor, bool $costs): QuoteVersion
    {
        return DB::transaction(function () use ($quote, $data, $actor, $costs): QuoteVersion {
            $locked = $this->lock($quote);
            $this->ensureOpen($locked);
            $latest = $locked->latest();
            $known = $latest->lines()->get()->keyBy('id');
            $values = ['valid_until' => $data['valid_until'], 'discount_ppm' => $data['discount_ppm'], 'intro' => $data['intro'], 'closing' => $data['closing']];
            if ($latest->isDraft()) {
                foreach ($known as $line) {
                    $line->delete();
                }
                $latest->update($values);
                $version = $latest;
            } else {
                $version = QuoteVersion::query()->create([...$values, 'quote_id' => $locked->id, 'version' => $latest->version + 1, 'status' => 'draft']);
            }
            $locked->update(['title' => $data['title']]);
            $this->write($locked, $version, $data['lines'], $known->all(), $costs);
            $this->audit->record('quotes.saved', $locked, ['number' => $locked->number, 'version' => $version->version], $actor);

            return $version->refresh();
        }, 3);
    }

    /** A quote nobody got can go; its number is not used again. */
    public function discard(Quote $quote, User $actor): void
    {
        DB::transaction(function () use ($quote, $actor): void {
            $locked = $this->lock($quote);
            if ($locked->versions()->where('status', '!=', 'draft')->exists()) {
                throw ValidationException::withMessages(['quote' => __('quotes:errors.sent')]);
            }
            $this->audit->record('quotes.discarded', $locked, ['number' => $locked->number], $actor);
            $locked->delete();
        }, 3);
    }

    /**
     * The quote as it would be sent today, and what keeps it from being sent.
     *
     * @return array{problems: list<string>, content: array<string, mixed>|null}
     */
    public function preview(Quote $quote, QuoteVersion $version): array
    {
        $today = $this->today();
        $seller = $this->basis->seller();
        $company = $this->companies->billing($quote->company_id, $today);
        $lines = $version->lines()->get();
        $problems = [];
        if (array_any(['name', 'street', 'postal_code', 'city'], fn (string $f): bool => $seller[$f] === '')) {
            $problems[] = 'seller';
        }
        if ($company === null || $company['address'] === null) {
            $problems[] = 'customer_address';
        }
        if ($version->valid_until->toDateString() < $today) {
            $problems[] = 'valid_until';
        }
        $included = $lines->filter(fn (QuoteLine $l): bool => $l->choice === 'included');
        if ($included->isEmpty()) {
            $problems[] = 'no_lines';
        }
        $locale = $company['document_locale'] ?? 'bs';
        if (! $this->pdf->speaks(self::LABELS, $locale)) {
            $problems[] = 'language';
        }
        if ($company === null) {
            return ['problems' => $problems, 'content' => null];
        }
        $tax = $this->tax($company['tax'], $included, $version->discount_ppm, $today);
        // A consumer must be told the price with tax.
        if ($tax === null && ($company['tax']['tax_status'] ?? 'private') === 'private') {
            $problems[] = 'customer_tax';
        }
        $sums = self::sums($included, $version->discount_ppm);
        $labels = $this->pdf->labels(self::LABELS, $locale);

        return ['problems' => $problems, 'content' => [
            'number' => $quote->number, 'version' => $version->version, 'title' => $quote->title, 'date' => $today, 'valid_until' => $version->valid_until->toDateString(),
            'locale' => $locale, 'format' => $this->pdf->format($locale)->locale, 'currency' => $quote->currency,
            'seller' => $seller, 'buyer' => ['name' => $company['name'], 'number' => $company['number'], 'address' => $company['address'], 'tax' => $company['tax']],
            // Never the costs.
            'lines' => array_values($lines->map(fn (QuoteLine $l): array => $l->only(['position', 'kind', 'description', 'quantity', 'unit', 'unit_price', 'discount_ppm', 'choice', 'net_minor']))->all()),
            'subtotal_minor' => $sums['subtotal'], 'discount_ppm' => $version->discount_ppm, 'discount_minor' => $sums['discount'], 'net_minor' => $sums['net'],
            'groups' => $tax['groups'] ?? null, 'gross_minor' => $tax === null ? null : $tax['net_minor'] + $tax['tax_minor'],
            'notices' => array_map(fn (string $n): string => $labels[$n] ?? '', $tax['notices'] ?? []),
            'intro' => $version->intro, 'closing' => $version->closing, 'colors' => $this->basis->colors(), 'labels' => $labels,
        ]];
    }

    /**
     * Seals the draft and offers it. Links to earlier versions end, so the
     * customer cannot accept what was replaced.
     *
     * @param  list<string>  $recipients  addresses that get it as a mail
     */
    public function send(Quote $quote, array $recipients, User $actor): QuoteVersion
    {
        return DB::transaction(function () use ($quote, $recipients, $actor): QuoteVersion {
            $locked = $this->lock($quote);
            $this->ensureOpen($locked);
            $version = $locked->latest();
            if ($version->isDraft()) {
                $preview = $this->preview($locked, $version);
                if ($preview['problems'] !== [] || $preview['content'] === null) {
                    throw ValidationException::withMessages(['quote' => array_map(fn (string $p): string => __("quotes:problem.{$p}"), $preview['problems'])]);
                }
                $snapshot = CanonicalJson::encode($preview['content']);
                $version->update(['status' => 'sent', 'snapshot' => $snapshot, 'content_hash' => hash('sha256', $snapshot), 'sent_at' => now(), 'sent_by' => $actor->id]);
                foreach ($locked->versions()->whereKeyNot($version->id)->get() as $old) {
                    $this->links->revokeAllFor(QuoteLink::TYPE, $old->id, $actor);
                }
                $this->audit->record('quotes.sent', $locked, ['number' => $locked->number, 'version' => $version->version, 'net_minor' => $version->net_minor], $actor);
            } elseif ($version->shownStatus($this->today()) !== 'sent') {
                throw ValidationException::withMessages(['quote' => __('quotes:errors.not_open')]);
            }
            foreach ($recipients as $address) {
                $delivery = QuoteDelivery::query()->create(['quote_version_id' => $version->id, 'recipient' => $address, 'status' => 'queued', 'sent_by' => $actor->id]);
                SendQuote::dispatch($version->tenant_id, $delivery->id);
            }
            if ($recipients !== []) {
                $this->audit->record('quotes.mailed', $locked, ['number' => $locked->number, 'version' => $version->version, 'recipients' => count($recipients)], $actor);
            }

            return $version;
        }, 3);
    }

    /**
     * The decision of the customer: entered by a user for a day, or made by the
     * customer through the link ($actor null).
     *
     * @param  list<int>  $positions  optional and alternative lines the customer takes
     */
    public function decide(QuoteVersion $version, bool $accept, array $positions, ?string $name, ?string $note, string $on, ?User $actor): QuoteVersion
    {
        $decided = DB::transaction(function () use ($version, $accept, $positions, $name, $note, $on, $actor): QuoteVersion {
            $quote = $this->lock(Quote::query()->findOrFail($version->quote_id));
            $this->ensureOpen($quote);
            $sent = QuoteVersion::query()->where('quote_id', $quote->id)->where('status', '!=', 'draft')->orderByDesc('version')->lockForUpdate()->first();
            // Only the newest version the customer got can be decided on.
            if ($sent === null || $sent->id !== $version->id || $sent->status !== 'sent') {
                throw ValidationException::withMessages(['quote' => __('quotes:errors.not_open')]);
            }
            if ($on > $this->today() || $on < (string) $sent->sent_at?->setTimezone($this->tenant->current()->timezone)->toDateString()) {
                throw ValidationException::withMessages(['decided_on' => __('quotes:errors.decided_on')]);
            }
            if ($accept && $on > $sent->valid_until->toDateString()) {
                throw ValidationException::withMessages(['decided_on' => __('quotes:errors.expired')]);
            }
            if ($accept) {
                $open = $sent->lines()->where('choice', '!=', 'included')->whereIn('position', $positions)->get();
                if ($open->count() !== count(array_unique($positions))) {
                    throw ValidationException::withMessages(['positions' => __('quotes:errors.positions')]);
                }
                foreach ($open as $line) {
                    $line->update(['chosen' => true]);
                }
            }
            $net = $accept ? self::sums($sent->lines()->get()->filter(fn (QuoteLine $l): bool => $l->counts()), $sent->discount_ppm)['net'] : $sent->net_minor;
            $sent->update(['status' => $accept ? 'accepted' : 'declined', 'net_minor' => $net, 'decided_on' => $on, 'decided_by' => $actor?->id, 'decided_name' => $name, 'decision_note' => $note]);
            if ($accept) {
                // A newer draft would offer again what is agreed.
                foreach ($quote->versions()->where('status', 'draft')->get() as $draft) {
                    foreach ($draft->lines()->get() as $line) {
                        $line->delete();
                    }
                    $draft->delete();
                }
            }
            $this->audit->record($accept ? 'quotes.accepted' : 'quotes.declined', $quote, ['number' => $quote->number, 'version' => $sent->version, 'net_minor' => $net, 'online' => $actor === null], $actor);

            return $sent;
        }, 3);

        if ($actor === null) {
            $quote = $decided->quote;
            User::query()->whereIn('id', array_filter([$quote->created_by, $decided->sent_by]))->whereNull('deactivated_at')->get()
                ->each(fn (User $u) => $u->notify(new QuoteNotice($accept, $quote->id, "{$quote->number} v{$decided->version}", $name ?? '')));
        }

        return $decided;
    }

    /**
     * A project with its contract, budget, work packages and agreed rates from
     * the accepted version (PRD-QUO-06). Hours are billed by time at the agreed
     * rate after all discounts; fixed items are not billed by time.
     */
    public function toProject(Quote $quote, string $name, string $start, User $actor): Quote
    {
        return DB::transaction(function () use ($quote, $name, $start, $actor): Quote {
            $locked = $this->lock($quote);
            $version = $locked->versions()->where('status', 'accepted')->first();
            if ($version === null || $locked->project_id !== null) {
                throw ValidationException::withMessages(['quote' => __($version === null ? 'quotes:errors.not_accepted' : 'quotes:errors.has_project')]);
            }
            $lines = $version->lines()->get()->filter(fn (QuoteLine $l): bool => $l->counts())->values();
            $work = $lines->filter(fn (QuoteLine $l): bool => in_array($l->kind, ['hours', 'fixed'], true))->values();
            $minutes = fn (QuoteLine $l): int => $l->kind === 'hours' ? BigRational::of($l->quantity)->multipliedBy(60)->toScale(0, RoundingMode::HalfUp)->toInt() : 0;
            $hours = array_sum($work->map($minutes)->all());
            $project = $this->projects->start([
                'name' => $name, 'company_id' => $locked->company_id, 'currency' => $locked->currency,
                'billing_model' => $hours === 0 ? 'fixed_price' : ($lines->every(fn (QuoteLine $l): bool => $l->kind === 'hours') ? 'time_and_material' : 'mixed'),
                'contract_number' => $locked->number, 'start_date' => $start, 'budget_minutes' => $hours === 0 ? null : $hours, 'budget_minor' => $version->net_minor,
            ], array_values($work->map(fn (QuoteLine $l): array => [
                'name' => mb_substr($l->description, 0, 191), 'planned_minutes' => $l->kind === 'hours' ? $minutes($l) : null, 'planned_cost_minor' => $l->cost_minor, 'billable' => $l->kind === 'hours',
            ])->all()), $actor);
            foreach ($work as $i => $line) {
                if ($line->kind === 'hours') {
                    $rate = BigRational::of($line->unit_price)->multipliedBy(1_000_000 - $line->discount_ppm)->multipliedBy(1_000_000 - $version->discount_ppm)->dividedBy(1_000_000_000_000);
                    $this->rates->agree($project['packages'][$i], (string) $rate->toScale(4, RoundingMode::HalfUp), $locked->currency, $start, $actor);
                }
            }
            $locked->update(['project_id' => $project['id']]);
            $this->audit->record('quotes.project_created', $locked, ['number' => $locked->number, 'project' => $project['number']], $actor);

            return $locked;
        }, 3);
    }

    /**
     * Sums in minor units. The discount is rounded once on the sum of the lines.
     *
     * @param  Collection<int, QuoteLine>  $lines
     * @return array{subtotal: int, discount: int, net: int, cost: int, cost_missing: bool}
     */
    public static function sums(Collection $lines, int $discountPpm): array
    {
        $add = function (Collection $values): int {
            $sum = BigInteger::zero();
            foreach ($values as $value) {
                $sum = $sum->plus(is_int($value) ? $value : 0);
            }
            if ($sum->isGreaterThan(Amount::MAX_MINOR)) {
                throw ValidationException::withMessages(['lines' => __('quotes:errors.too_large')]);
            }

            return $sum->toInt();
        };
        $subtotal = $add($lines->map(fn (QuoteLine $l): int => $l->net_minor));
        $discount = Amount::share($subtotal, $discountPpm);

        return [
            'subtotal' => $subtotal, 'discount' => $discount, 'net' => $subtotal - $discount, 'cost' => $add($lines->map(fn (QuoteLine $l): int => $l->cost_minor ?? 0)),
            'cost_missing' => $lines->contains(fn (QuoteLine $l): bool => $l->cost_minor === null),
        ];
    }

    /**
     * @param  array{tax_status: string, country_code: string, vat_id: string|null, tax_number: string|null}|null  $customer
     * @param  Collection<int, QuoteLine>  $lines
     * @return array{groups: list<array{case: string, category: string, rate_ppm: int, net_minor: int, tax_minor: int}>, net_minor: int, tax_minor: int, notices: list<string>}|null
     */
    public function tax(?array $customer, Collection $lines, int $discountPpm, string $date): ?array
    {
        return $this->basis->tax($customer, array_values($lines->map(fn (QuoteLine $l): array => ['net_minor' => $l->net_minor, 'rate_class' => $l->rate_class])->all()), $discountPpm, $date);
    }

    /**
     * @param  list<LineData>  $lines
     * @param  array<array-key, QuoteLine>  $known  the lines of the version it starts from, by id
     */
    private function write(Quote $quote, QuoteVersion $version, array $lines, array $known, bool $costs): void
    {
        $roles = array_column($this->rates->roles($quote->currency, $this->today()), null, 'id');
        foreach ($lines as $i => $line) {
            $old = $known[$line['id'] ?? ''] ?? null;
            $role = $line['kind'] === 'hours' ? $line['job_role_id'] : null;
            if ($role !== null && ! isset($roles[$role]) && $role !== $old?->job_role_id) {
                throw ValidationException::withMessages(["lines.{$i}.job_role_id" => __('quotes:errors.job_role')]);
            }
            // Who may not see costs neither sets nor loses them.
            $cost = $costs ? $line['unit_cost'] : ($old !== null && $old->job_role_id === $role && $old->kind === $line['kind'] ? $old->unit_cost : null);
            $cost ??= $role === null ? null : ($roles[$role]['cost'] ?? null);
            unset($line['id']);
            QuoteLine::query()->create([
                ...$line, 'quote_version_id' => $version->id, 'position' => $i + 1, 'job_role_id' => $role, 'unit' => $line['kind'] === 'hours' ? 'hour' : $line['unit'], 'unit_cost' => $cost,
                'net_minor' => self::amount($line['quantity'], $line['unit_price'], $line['discount_ppm'], $quote->currency),
                'cost_minor' => $cost === null ? null : self::amount($line['quantity'], $cost, 0, $quote->currency),
            ]);
        }
        $version->update(['net_minor' => self::sums($version->lines()->get()->filter(fn (QuoteLine $l): bool => $l->choice === 'included'), $version->discount_ppm)['net']]);
    }

    /** Quantity times price less the discount of the line, rounded once. */
    private static function amount(string $quantity, string $price, int $discountPpm, string $currency): int
    {
        try {
            $minor = Amount::line((string) BigRational::of($quantity)->multipliedBy(1_000_000 - $discountPpm)->dividedBy(1_000_000), $price, $currency);
        } catch (MathException) {
            $minor = PHP_INT_MAX;
        }
        if ($minor > Amount::MAX_MINOR) {
            throw ValidationException::withMessages(['lines' => __('quotes:errors.too_large')]);
        }

        return $minor;
    }

    private function lock(Quote $quote): Quote
    {
        return Quote::query()->whereKey($quote->id)->lockForUpdate()->firstOrFail();
    }

    private function ensureOpen(Quote $quote): void
    {
        if ($quote->versions()->where('status', 'accepted')->exists()) {
            throw ValidationException::withMessages(['quote' => __('quotes:errors.accepted')]);
        }
    }
}
