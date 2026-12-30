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
use App\Domain\Tax\TaxEngine;
use App\I18n\TenantLanguages;
use App\Models\SharedLink;
use App\Models\User;
use App\SecondLook\SecondLook;
use App\SecondLook\SecondLooks;
use App\SecondLook\Subject;
use App\Settings\Settings;
use App\SharedLinks\SharedLinks;
use App\Tenancy\TenantContext;
use Brick\Math\BigInteger;
use Brick\Math\BigRational;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Invoices\Contracts\CatalogItems;
use Modules\Invoices\Contracts\DocumentBasis;
use Modules\Invoices\Contracts\InvoiceDrafts;
use Modules\Projects\Contracts\ProjectStarter;
use Modules\Quotes\Contracts\DraftsQuotes;
use Modules\Rates\Contracts\CurrencyRates;
use Modules\Rates\Contracts\RoleRates;

/**
 * Quotes: writing, sending, the decision of the customer and the project that
 * follows (S-0995, S-0997). A sent version is sealed; changing it makes the
 * next one.
 *
 * @phpstan-type LineData array{id: string|null, kind: string, job_role_id: string|null, catalog_item_id?: string|null, description: string, quantity: string, unit: string, unit_price: string, unit_cost: string|null, discount_ppm: int, rate_class: string, choice: string}
 * @phpstan-type QuoteData array{title: string, valid_until: string, discount_ppm: int, intro: string|null, closing: string|null, lines: list<LineData>}
 */
final class Quotes implements DraftsQuotes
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
        private readonly InvoiceDrafts $invoices,
        private readonly CatalogItems $catalog,
        private readonly QuoteFiles $files,
        private readonly CurrencyRates $exchange,
        private readonly SecondLooks $looks,
    ) {}

    /**
     * The own fields of projects the user is asked for when a project starts from a quote (BL-104).
     *
     * @return list<array{id: string, name: string, type: string, options: list<string>, required: bool, restricted: bool, in_list: bool}>
     */
    public function projectFields(User $user): array
    {
        return $this->projects->fields($user);
    }

    public function today(): string
    {
        return now($this->tenant->current()->timezone)->toDateString();
    }

    /** How long before an offer runs out its people are told. */
    private const int REMIND_DAYS = 5;

    /** The daily run: tells once about offers that run out soon without a decision. */
    public function remind(): int
    {
        $today = $this->today();
        $until = CarbonImmutable::parse($today, 'UTC')->addDays(self::REMIND_DAYS)->toDateString();
        $due = self::unanswered($today, $until)->whereNull('reminded_on')->get();
        $told = 0;
        foreach ($due as $version) {
            // Marked first: a reminder that cannot be marked would go out every day.
            $version->forceFill(['reminded_on' => $today])->save();
            $quote = $version->quote;
            $notice = new QuoteExpiring($quote->id, "{$quote->number} v{$version->version}", $version->valid_until->toDateString());
            foreach (User::query()->whereIn('id', array_filter([$quote->created_by, $version->sent_by]))->whereNull('deactivated_at')->get()->filter(fn (User $u): bool => $u->can('quotes.view')) as $person) {
                try {
                    $person->notify($notice);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
            $told++;
        }

        return $told;
    }

    /**
     * Sent versions nobody has decided on that end between two days, without those a newer version has replaced.
     *
     * @return \Illuminate\Database\Eloquent\Builder<QuoteVersion>
     */
    public static function unanswered(string $from, string $to): \Illuminate\Database\Eloquent\Builder
    {
        return QuoteVersion::query()->where('status', 'sent')->whereDate('valid_until', '>=', $from)->whereDate('valid_until', '<=', $to)
            ->whereNotExists(fn (Builder $query) => $query->from('quote_versions as newer')->whereColumn('newer.quote_id', 'quote_versions.quote_id')->whereColumn('newer.version', '>', 'quote_versions.version')->where('newer.status', '!=', 'draft'))
            ->with('quote')->orderBy('id');
    }

    /** The next quote number in the format of the settings (S-1711). */
    private function number(): string
    {
        [$prefix, $start, $year, $pattern] = array_map(fn (string $name): mixed => $this->settings->get("quotes.{$name}"), ['number_prefix', 'number_start', 'number_start_year', 'number_pattern']);

        return $this->numbers->next('quote', is_string($prefix) && $prefix !== '' ? $prefix : 'Q', is_int($start) ? $start : 1, is_int($year) ? $year : null, is_string($pattern) && $pattern !== '' ? $pattern : null);
    }

    public function create(string $companyId, string $title, User $actor): Quote
    {
        $company = $this->companies->billing($companyId, $this->today());
        abort_if($company === null || ! $this->companies->isActive($companyId), 404);
        $days = $this->settings->get('quotes.valid_days');
        $closing = $this->settings->get('quotes.closing');

        return DB::transaction(function () use ($company, $title, $actor, $days, $closing): Quote {
            $quote = Quote::query()->create(['number' => $this->number(), 'title' => $title, 'company_id' => $company['id'], 'currency' => $company['currency'], 'created_by' => $actor->id]);
            QuoteVersion::query()->create(['quote_id' => $quote->id, 'version' => 1, 'status' => 'draft', 'valid_until' => now($this->tenant->current()->timezone)->addDays(is_int($days) ? $days : 30)->toDateString(), 'closing' => is_string($closing) ? $closing : null]);
            $this->audit->record('quotes.created', $quote, ['number' => $quote->number], $actor);

            return $quote;
        }, 3);
    }

    public function draft(string $companyId, string $title, array $lines, User $actor): string
    {
        return DB::transaction(function () use ($companyId, $title, $lines, $actor): string {
            $quote = $this->create($companyId, $title, $actor);
            $version = $quote->latest();
            $this->save($quote, ['title' => $title, 'valid_until' => $version->valid_until->toDateString(), 'discount_ppm' => 0, 'intro' => $version->intro, 'closing' => $version->closing, 'lines' => array_map(fn (array $l): array => [
                'id' => null, 'kind' => 'fixed', 'job_role_id' => null, 'description' => $l['description'], 'quantity' => $l['quantity'], 'unit' => $l['unit'], 'unit_price' => $l['unit_price'], 'unit_cost' => null, 'discount_ppm' => 0, 'rate_class' => 'standard', 'choice' => 'included',
            ], $lines)], $actor, false);

            return $quote->id;
        }, 3);
    }

    /**
     * A new draft with the lines, texts and discounts of the latest version, for
     * the same or another customer of the same currency (GS-04). What the
     * customer chose or decided is not copied.
     */
    public function duplicate(Quote $source, ?string $companyId, User $actor): Quote
    {
        return DB::transaction(function () use ($source, $companyId, $actor): Quote {
            $locked = $this->lock($source);
            $from = $locked->latest();
            $companyId ??= $locked->company_id;
            $title = $locked->title;
            if ($companyId !== $locked->company_id && in_array($title, array_map(fn (string $locale): string => $this->titleFor($locked->company_id, $locale), app(TenantLanguages::class)->locales()->known()), true)) {
                // The default title names the customer, in whatever language it was made.
                $title = $this->titleFor($companyId);
            }
            // Of an erased record no text is carried on.
            $erased = $this->companies->erased($locked->company_id);
            $copy = $this->create($companyId, $title, $actor);
            if ($copy->currency !== $locked->currency) {
                throw ValidationException::withMessages(['company_id' => __('quotes:errors.currency_differs')]);
            }
            // Another customer has a look of its own.
            $copy->update(['document_look_id' => $companyId === $locked->company_id ? $locked->document_look_id : null]);
            $version = $copy->latest();
            $version->update(['discount_ppm' => $from->discount_ppm, 'intro' => $erased ? null : $from->intro, 'closing' => $erased ? null : $from->closing]);
            $known = $from->lines()->get()->keyBy('id');
            $lines = array_values($known->map(fn (QuoteLine $l): array => [
                'id' => $l->id, 'kind' => $l->kind, 'job_role_id' => $l->job_role_id, 'catalog_item_id' => $l->catalog_item_id, 'description' => $l->description, 'quantity' => (string) $l->quantity, 'unit' => $l->unit,
                'unit_price' => (string) $l->unit_price, 'unit_cost' => null, 'discount_ppm' => $l->discount_ppm, 'rate_class' => $l->rate_class, 'choice' => $l->choice,
            ])->all());
            // As for a person who sees no costs: each line keeps the cost it had.
            $this->write($copy, $version, $lines, $known->all(), false);

            return $copy;
        }, 3);
    }

    /** The look of a quote whose latest version is a draft (S-1853); null for that of its customer. */
    public function setLook(Quote $quote, ?string $lookId, User $actor): void
    {
        DB::transaction(function () use ($quote, $lookId, $actor): void {
            $locked = $this->lock($quote);
            if (! $locked->latest()->isDraft()) {
                throw ValidationException::withMessages(['look' => __('quotes:errors.look_sent')]);
            }
            $before = $locked->document_look_id;
            if ($before !== $lookId) {
                $locked->update(['document_look_id' => $lookId]);
                $this->audit->record('quotes.look_changed', $locked, ['number' => $locked->number, 'from' => $before, 'to' => $lookId], $actor);
            }
        }, 3);
    }

    /** The title a quote gets when none is entered, in the language of the customer: it is printed on the quote. */
    public function titleFor(string $companyId, ?string $locale = null): string
    {
        $locale ??= app(TenantLanguages::class)->official($this->companies->billing($companyId, $this->today())['document_locale'] ?? null);
        $name = $this->companies->names([$companyId])[$companyId] ?? '';

        return mb_substr(__('quotes:new_for', ['name' => $name], $locale), 0, 191);
    }

    /**
     * Saves the draft, or starts the next version from a sent one.
     *
     * @param  QuoteData  $data
     * @param  bool  $costs  whether the person may see and set costs; otherwise they stay as they were
     * @param  string|null  $seen  seen() of the version the person started from; refused when it changed since
     */
    public function save(Quote $quote, array $data, User $actor, bool $costs, ?string $seen = null): QuoteVersion
    {
        return DB::transaction(function () use ($quote, $data, $actor, $costs, $seen): QuoteVersion {
            $locked = $this->lock($quote);
            $this->ensureOpen($locked);
            $latest = $locked->latest();
            // Only the quote itself: a new address of the customer is no reason to lose what was typed.
            if ($seen !== null && ! hash_equals($this->own($locked, $latest), substr($seen, 0, 64))) {
                throw ValidationException::withMessages(['quote' => __('quotes:errors.changed')]);
            }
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
                $this->files->carry($latest, $version);
            }
            $locked->update(['title' => $data['title']]);
            $this->write($locked, $version, $data['lines'], $known->all(), $costs);
            $this->audit->record('quotes.saved', $locked, ['number' => $locked->number, 'version' => $version->version], $actor);

            return $version->refresh();
        }, 3);
    }

    /**
     * A quote nobody got can go; its number is not used again. Of a sent one
     * only the draft of the next version goes.
     *
     * @return bool whether the quote is still there
     */
    public function discard(Quote $quote, User $actor): bool
    {
        return DB::transaction(function () use ($quote, $actor): bool {
            $locked = $this->lock($quote);
            $latest = $locked->latest();
            if (! $latest->isDraft()) {
                throw ValidationException::withMessages(['quote' => __('quotes:errors.sent')]);
            }
            $this->audit->record('quotes.discarded', $locked, ['number' => $locked->number, 'version' => $latest->version], $actor);
            $this->files->clear($latest, $actor);
            $this->looks->forget($locked);
            if ($latest->version === 1) {
                $locked->delete();

                return false;
            }
            $this->dropDraft($latest);

            return true;
        }, 3);
    }

    /** Ends every link to the quote, for example when one went to the wrong person. */
    public function endLinks(Quote $quote, User $actor): int
    {
        $count = 0;
        foreach ($quote->versions()->get() as $version) {
            $count += $this->links->revokeAllFor(QuoteLink::TYPE, $version->id, $actor);
        }

        return $count;
    }

    public function hasLinks(Quote $quote): bool
    {
        return SharedLink::query()->where('target_type', QuoteLink::TYPE)->whereIn('target_id', $quote->versions()->pluck('id'))->whereNull('revoked_at')->where('expires_at', '>', now())->exists();
    }

    /** What sending seals beside the quote itself, by the part a person is told about; the day counts through the tax. */
    private const array SEALED = [
        'customer' => ['buyer'], 'seller' => ['seller'], 'tax' => ['groups', 'notices'], 'total' => ['subtotal_minor', 'discount_minor', 'net_minor', 'gross_minor'],
        'document' => ['locale', 'format', 'currency', 'colors', 'design', 'labels'],
    ];

    /**
     * What a person saw of a version. The first 64 characters are the quote itself (own()), all that saving asks for;
     * a draft adds 16 for each part of SEALED, so that sending can say what changed (S-1946).
     *
     * @param  array<mixed>|null  $content  of preview(), where it is known already
     */
    public function seen(Quote $quote, QuoteVersion $version, ?array $content = null): string
    {
        $mark = $this->own($quote, $version);
        if ($version->isDraft()) {
            $content ??= $this->preview($quote, $version)['content'] ?? [];
            foreach (self::SEALED as $keys) {
                $mark .= substr(hash('sha256', CanonicalJson::encode(array_map(fn (string $key): mixed => $content[$key] ?? null, $keys))), 0, 16);
            }
        }

        return $mark;
    }

    /** The quote itself: every save gives the lines new ids. */
    private function own(Quote $quote, QuoteVersion $version): string
    {
        return hash('sha256', CanonicalJson::encode([
            $quote->title, $version->id, $version->status, $version->valid_until->toDateString(), $version->discount_ppm, $version->intro, $version->closing, $version->lines()->pluck('id')->all(),
            ...array_column($this->files->content($version), 'id'),
            // With its look go the texts of the header and the footer; what was sent keeps its own.
            ...($version->isDraft() ? [$this->basis->design(DocumentBasis::QUOTES, $quote->company_id, $quote->document_look_id), $this->basis->colors(DocumentBasis::QUOTES, $quote->company_id, $quote->document_look_id)] : []),
        ]));
    }

    /**
     * The legal notes in the languages an invoice of the same quote would carry them.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function noticeWords(array $ids, string $country, string $locale): array
    {
        $notices = [];
        foreach (TaxEngine::noticeLanguages($country, $locale) as $language) {
            $words = $this->pdf->labels(['invoices:legal_notice.'], $language);
            foreach (TaxEngine::noticesIn($ids, $country, $locale) as $id) {
                $notices[] = $words[$id] ?? '';
            }
        }

        return array_values(array_unique(array_filter($notices)));
    }

    /** Whether another VAT status of the company is already known for a later day. */
    public function taxChanges(): bool
    {
        return $this->basis->seller()['vat_status'] !== $this->basis->seller('9999-12-31')['vat_status'];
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
        $included = self::counting($lines, []);
        if ($included->isEmpty()) {
            $problems[] = 'no_lines';
        }
        $replaces = self::replaces($lines);
        if (in_array(null, $replaces, true)) {
            $problems[] = 'alternative';
        }
        $locale = $company['document_locale'] ?? 'bs';
        if (! $this->pdf->speaks(self::LABELS, $locale)) {
            $problems[] = 'language';
        }
        if ($company === null) {
            return ['problems' => $problems, 'content' => null];
        }
        $tax = $this->tax($company['tax'], $included, $version->discount_ppm, $today, $company['address'], $company['id']);
        // A consumer must be told the price with tax.
        if ($tax === null && ($company['tax']['tax_status'] ?? 'private') === 'private') {
            $problems[] = 'customer_tax';
        }
        // Nor may the customer order something whose price with tax the document does not say.
        if (($company['tax']['tax_status'] ?? '') === 'private' && $included->count() < $lines->count()) {
            $problems[] = 'private_options';
        }
        // The invoice that follows could not be issued (Invoices::preview()).
        if (($tax['tax_minor'] ?? 0) !== 0 && $quote->currency !== TaxEngine::taxCurrency($seller['country'])) {
            $problems[] = 'tax_currency';
        }
        $files = $this->files->content($version);
        if ($this->files->of($version)->contains(fn (QuoteFile $f): bool => $f->file->isInfected())) {
            $problems[] = 'file_infected';
        }
        $sums = self::sums($included, $version->discount_ppm);
        $labels = $this->pdf->labels(self::LABELS, $locale);
        if ($seller['country'] === 'US') {
            foreach ($this->pdf->labels(['quotes:document_us.'], $locale) as $id => $label) {
                $labels[str_replace('document_us.', 'document.', $id)] = $label;
            }
        }

        return ['problems' => $problems, 'content' => [
            'number' => $quote->number, 'version' => $version->version, 'title' => $quote->title, 'date' => $today, 'valid_until' => $version->valid_until->toDateString(),
            'locale' => $locale, 'format' => $this->pdf->format($locale)->locale, 'currency' => $quote->currency,
            'seller' => $seller, 'buyer' => ['name' => $company['name'], 'number' => $company['number'], 'address' => $company['address'], 'tax' => $company['tax']],
            // Never the costs.
            'lines' => array_values($lines->map(fn (QuoteLine $l): array => [...$l->only(['position', 'kind', 'description', 'quantity', 'unit', 'unit_price', 'discount_ppm', 'choice', 'net_minor']), 'replaces' => $replaces[$l->position] ?? null])->all()),
            'subtotal_minor' => $sums['subtotal'], 'discount_ppm' => $version->discount_ppm, 'discount_minor' => $sums['discount'], 'net_minor' => $sums['net'],
            'groups' => $tax['groups'] ?? null, 'gross_minor' => $tax === null ? null : $tax['net_minor'] + $tax['tax_minor'],
            'notices' => $this->noticeWords($tax['notices'] ?? [], (string) $seller['country'], $locale),
            // Which files go with it, so nobody can say later that another one was meant (S-1835).
            ...($files === [] ? [] : ['files' => $files]),
            'intro' => $version->intro, 'closing' => $version->closing, 'colors' => $this->basis->colors(DocumentBasis::QUOTES, $quote->company_id, $quote->document_look_id), 'design' => $this->basis->design(DocumentBasis::QUOTES, $quote->company_id, $quote->document_look_id), 'labels' => [...$labels, ...($files === [] ? [] : $this->pdf->labels(['quotes:files.on_document'], $locale)), ...$this->basis->footerLabels($locale)],
        ]];
    }

    /**
     * Seals the draft and offers it. Links to earlier versions end, so the
     * customer cannot accept what was replaced.
     *
     * @param  list<string>  $recipients  addresses that get it as a mail
     * @param  string|null  $seen  seen() of what the person sends; refused with what changed since
     * @param  list<string>  $cc  get the PDF without a link to accept, as $bcc do
     * @param  list<string>  $bcc
     */
    public function send(Quote $quote, array $recipients, User $actor, ?string $seen = null, array $cc = [], array $bcc = [], ?string $subject = null, ?string $message = null): QuoteVersion
    {
        return DB::transaction(function () use ($quote, $recipients, $actor, $seen, $cc, $bcc, $subject, $message): QuoteVersion {
            $locked = $this->lock($quote);
            $this->ensureOpen($locked);
            $version = $locked->latest();
            // Read once: what is compared is what is sealed.
            $preview = $version->isDraft() ? $this->preview($locked, $version) : null;
            $this->ensureSeen($this->seen($locked, $version, $preview['content'] ?? []), $seen);
            if ($preview !== null) {
                if ($preview['problems'] !== [] || $preview['content'] === null) {
                    throw ValidationException::withMessages(['quote' => array_map(fn (string $p): string => __("quotes:problem.{$p}"), $preview['problems'])]);
                }
                $look = $this->secondLook($locked, $version);
                $snapshot = CanonicalJson::encode($preview['content']);
                $version->update(['status' => 'sent', 'snapshot' => $snapshot, 'content_hash' => hash('sha256', $snapshot), 'sent_at' => now(), 'sent_by' => $actor->id]);
                foreach ($locked->versions()->whereKeyNot($version->id)->get() as $old) {
                    $this->links->revokeAllFor(QuoteLink::TYPE, $old->id, $actor);
                }
                $this->audit->record('quotes.sent', $locked, ['number' => $locked->number, 'version' => $version->version, 'net_minor' => $version->net_minor, ...$look], $actor);
                $this->companies->touchProspect($locked->company_id);
                app(QuoteAutomation::class)->raise('sent', $locked, $version, $actor->id);
            } elseif ($version->shownStatus($this->today()) !== 'sent') {
                throw ValidationException::withMessages(['quote' => __('quotes:errors.not_open')]);
            }
            foreach (['to' => $recipients, 'cc' => $cc, 'bcc' => $bcc] as $kind => $addresses) {
                foreach ($addresses as $address) {
                    $delivery = QuoteDelivery::query()->create(['quote_version_id' => $version->id, 'recipient' => $address, 'kind' => $kind, 'subject' => $subject, 'message' => $message, 'status' => 'queued', 'sent_by' => $actor->id]);
                    SendQuote::dispatch($version->tenant_id, $delivery->id);
                }
            }
            $count = count($recipients) + count($cc) + count($bcc);
            if ($count > 0) {
                $this->audit->record('quotes.mailed', $locked, ['number' => $locked->number, 'version' => $version->version, 'recipients' => $count], $actor);
            }

            return $version;
        }, 3);
    }

    /**
     * From the amount of the company on, somebody else says yes before a quote goes out (S-1890).
     *
     * @return array{look?: string}
     */
    private function secondLook(Quote $quote, QuoteVersion $version): array
    {
        if (! $this->looks->on('quotes')) {
            return [];
        }

        return $this->looks->ensure(new Subject('quotes', $quote, 'send', $this->markOf($quote, $version), self::most($version), $quote->currency, $quote->number, "/quotes/{$quote->id}", $this->authors($quote), version: $version->version), $this->rate(...));
    }

    /** What a second person looked at: all that sending compares, as one hash. */
    public function markOf(Quote $quote, QuoteVersion $version): string
    {
        return hash('sha256', $this->seen($quote, $version));
    }

    /** Whether the draft goes out only with the yes of somebody else. */
    public function needsLook(Quote $quote, QuoteVersion $version): bool
    {
        return $version->isDraft() && $this->looks->needs('quotes', self::most($version), $quote->currency, $this->rate(...));
    }

    public function askLook(Quote $quote, User $actor, string $seen): SecondLook
    {
        return $this->looks->ask('quotes', fn (): QuoteVersion => $this->send($quote, [], $actor, $seen), $actor, $this->rate(...));
    }

    public function decideLook(Quote $quote, string $id, bool $yes, ?string $reason, User $actor): SecondLook
    {
        return $this->looks->decide('quotes', $quote, $id, $yes, $reason, $actor, ['name' => $quote->number, 'url' => "/quotes/{$quote->id}", 'authors' => $this->authors($quote), 'rate' => $this->rate(...)], fn (): QuoteVersion => $this->send($quote, [], $actor));
    }

    /**
     * Everybody who wrote on the quote, in any of its versions: the next one starts from the prices of the one before.
     *
     * @return list<string>
     */
    public function authors(Quote $quote): array
    {
        // Reading it, and what happens with a version that is out already, changes nothing of the next one.
        $besides = ['downloaded', 'costing_read', 'mailed', 'sent', 'accepted', 'declined', 'project_created', 'invoiced', 'down_payment', 'confirmed', 'delivered', 'delivery_cancelled'];

        return array_values(array_unique([$quote->created_by, ...$this->looks->authors('quotes', $quote, array_map(fn (string $did): string => "quotes.{$did}", $besides))]));
    }

    /** The most the customer could take: every optional line, and an alternative where it costs more. In minor units, without tax. */
    private static function most(QuoteVersion $version): int
    {
        $lines = $version->lines()->get();
        $replaces = self::replaces($lines);
        $net = $lines->pluck('net_minor', 'position');
        $taken = array_values($lines->where('choice', 'optional')->map(fn (QuoteLine $l): int => $l->position)->all());
        foreach ($lines->where('choice', 'alternative')->groupBy(fn (QuoteLine $l): int => $replaces[$l->position] ?? 0) as $above => $others) {
            $dearest = $others->sortByDesc('net_minor')->first();
            if ($dearest !== null && ($above === 0 || $dearest->net_minor > $net[$above])) {
                $taken[] = $dearest->position;
            }
        }

        return self::sums(self::counting($lines, $taken), $version->discount_ppm)['net'];
    }

    private function rate(string $from, string $to): ?BigRational
    {
        return $this->exchange->on($from, $to, $this->today());
    }

    /**
     * The decision of the customer: entered by a user for a day, or made by the
     * customer through a link ($actor null).
     *
     * @param  list<int>  $positions  optional and alternative lines the customer takes
     */
    public function decide(QuoteVersion $version, bool $accept, array $positions, ?string $name, ?string $note, string $on, ?User $actor, ?SharedLink $link = null): QuoteVersion
    {
        $decided = DB::transaction(function () use ($version, $accept, $positions, $name, $note, $on, $actor, $link): QuoteVersion {
            $quote = $this->lock(Quote::query()->findOrFail($version->quote_id));
            $this->ensureOpen($quote);
            $sent = QuoteVersion::query()->where('quote_id', $quote->id)->where('status', '!=', 'draft')->orderByDesc('version')->lockForUpdate()->first();
            // Only the newest version the customer got can be decided on.
            if ($sent === null || $sent->id !== $version->id || $sent->status !== 'sent' || $this->companies->erased($quote->company_id)) {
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
                $instead = array_filter(array_intersect_key(self::replaces($sent->lines()->get()), array_flip($positions)));
                if (count($instead) !== count(array_unique($instead))) {
                    throw ValidationException::withMessages(['positions' => __('quotes:errors.positions_twice')]);
                }
                foreach ($open as $line) {
                    $line->update(['chosen' => true]);
                }
            }
            $net = $accept ? self::sums(self::counting($sent->lines()->get()), $sent->discount_ppm)['net'] : $sent->net_minor;
            $sent->update(['status' => $accept ? 'accepted' : 'declined', 'net_minor' => $net, 'decided_on' => $on, 'decided_by' => $actor?->id, 'decided_name' => $name, 'decision_note' => $note, 'decided_link_id' => $link?->id]);
            if ($accept) {
                // A newer draft would offer again what is agreed.
                foreach ($quote->versions()->where('status', 'draft')->get() as $draft) {
                    $this->dropDraft($draft);
                }
            }
            $this->audit->record($accept ? 'quotes.accepted' : 'quotes.declined', $quote, ['number' => $quote->number, 'version' => $sent->version, 'net_minor' => $net, 'online' => $actor === null, 'link' => $link?->id, 'content_hash' => $sent->content_hash, 'positions' => $accept ? $positions : []], $actor);
            if ($accept && $this->settings->get('quotes.convert_prospect_on_accept') !== false) {
                $this->companies->convertProspect($quote->company_id, $actor);
            } else {
                $this->companies->touchProspect($quote->company_id);
            }
            app(QuoteAutomation::class)->raise($accept ? 'accepted' : 'declined', $quote, $sent, $actor?->id);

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
     * rate after all discounts; fixed items are not billed by time. The own fields of the company
     * (BL-104) are asked of the person who starts the project; $fields are the values by field id.
     */
    public function toProject(Quote $quote, string $name, string $start, User $actor, mixed $fields = null): Quote
    {
        return DB::transaction(function () use ($quote, $name, $start, $actor, $fields): Quote {
            $locked = $this->lock($quote);
            $version = $locked->versions()->where('status', 'accepted')->first();
            if ($version === null || $locked->project_id !== null) {
                throw ValidationException::withMessages(['quote' => __($version === null ? 'quotes:errors.not_accepted' : 'quotes:errors.has_project')]);
            }
            $lines = self::counting($version->lines()->get())->values();
            // Hours already on an invoice would be billed again from the booked time.
            if ($this->invoiceOf($locked) !== null && $lines->contains(fn (QuoteLine $l): bool => $l->kind === 'hours')) {
                throw ValidationException::withMessages(['quote' => __('quotes:errors.hours_invoiced')]);
            }
            $work = $lines->filter(fn (QuoteLine $l): bool => in_array($l->kind, ['hours', 'fixed'], true))->values();
            $minutes = fn (QuoteLine $l): int => $l->kind === 'hours' ? BigRational::of($l->quantity)->multipliedBy(60)->toScale(0, RoundingMode::HalfUp)->toInt() : 0;
            $hours = array_sum($work->map($minutes)->all());
            $project = $this->projects->start([
                'name' => $name, 'company_id' => $locked->company_id, 'currency' => $locked->currency,
                'billing_model' => $hours === 0 ? 'fixed_price' : ($lines->every(fn (QuoteLine $l): bool => $l->kind === 'hours') ? 'time_and_material' : 'mixed'),
                'contract_number' => $locked->number, 'start_date' => $start, 'budget_minutes' => $hours === 0 ? null : $hours, 'budget_minor' => $version->net_minor, 'fields' => $fields,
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
            // Somebody with a project is a customer.
            $this->companies->convertProspect($locked->company_id, $actor);
            $this->audit->record('quotes.project_created', $locked, ['number' => $locked->number, 'project' => $project['number']], $actor);

            return $locked;
        }, 3);
    }

    /**
     * The acceptance entered and the invoice draft made in one step (S-1720): both are kept or none. An invoice goes to a
     * client, so a prospect becomes one here whatever the setting for the acceptance alone says.
     *
     * @param  list<int>  $positions
     * @return string the id of the invoice draft
     */
    public function acceptAndInvoice(QuoteVersion $version, array $positions, string $name, ?string $note, string $on, User $actor, ?string $from, ?string $to): string
    {
        return DB::transaction(function () use ($version, $positions, $name, $note, $on, $actor, $from, $to): string {
            $this->decide($version, true, $positions, $name, $note, $on, $actor);
            $quote = Quote::query()->findOrFail($version->quote_id);
            if ($this->companies->isProspect($quote->company_id)) {
                $this->companies->convertProspect($quote->company_id, $actor);
            }

            return $this->toInvoice($quote, $actor, $from, $to);
        }, 3);
    }

    /**
     * An invoice draft with what was accepted (GS-06): the counted lines and the
     * discounts, so its net is the accepted net. With a project, the hours are
     * billed from booked time and stay out. Tax is that of the invoice.
     *
     * @return string id of the draft
     */
    public function toInvoice(Quote $quote, User $actor, ?string $from = null, ?string $to = null): string
    {
        return DB::transaction(function () use ($quote, $actor, $from, $to): string {
            $locked = $this->lock($quote);
            $version = $locked->versions()->where('status', 'accepted')->first();
            $refuse = fn (string $error): never => throw ValidationException::withMessages(['quote' => __("quotes:errors.{$error}")]);
            if ($version === null) {
                $refuse('not_accepted');
            }
            if ($this->invoiceOf($locked) !== null) {
                $refuse('has_invoice');
            }
            if ($this->companies->isProspect($locked->company_id)) {
                $refuse('still_prospect');
            }
            if (! $this->companies->isActive($locked->company_id)) {
                $refuse('company_inactive');
            }
            $lines = self::billable($locked, $version->lines()->get());
            if ($lines->isEmpty()) {
                $refuse('only_hours');
            }
            $from ??= $this->today();
            $id = $this->invoices->agreed($locked->company_id, $from, $to ?? $from, $locked->currency, array_values($lines->map(fn (QuoteLine $l): array => [
                'description' => $l->description, 'quantity' => (string) $l->quantity, 'unit' => $l->unit, 'unit_price' => (string) $l->unit_price, 'rate_class' => $l->rate_class, 'discount_ppm' => $l->discount_ppm,
            ])->all()), $version->discount_ppm, $locked->number, $actor, $locked->project_id, array_filter([
                'confirmation' => (string) OrderConfirmation::query()->where('quote_id', $locked->id)->first(['id', 'tenant_id', 'number'])?->number,
                'delivery' => DeliveryNote::query()->where('quote_id', $locked->id)->whereNull('cancelled_at')->orderBy('number')->pluck('number')->implode(', '),
            ]));

            // The quote showed a tax; where today's case or rate differs, the team is told on the draft.
            $groups = $version->content()['groups'] ?? null;
            $quoted = array_values(array_unique(array_map(fn (mixed $g): string => is_array($g) && is_string($g['case'] ?? null) && is_int($g['rate_ppm'] ?? null) ? "{$g['case']} {$g['rate_ppm']}" : '', is_array($groups) ? $groups : [])));
            $now = $this->invoices->taxCases($id);
            sort($quoted);
            sort($now);
            if ($quoted !== [] && $now !== [] && $quoted !== $now) {
                $this->invoices->note($id, __('quotes:invoice.tax_differs', ['number' => $locked->number]), $actor);
            }
            $locked->update(['invoice_id' => $id]);
            $this->audit->record('quotes.invoiced', $locked, ['number' => $locked->number, 'invoice' => $id], $actor);

            return $id;
        }, 3);
    }

    /**
     * A down payment for an accepted quote (S-1823): a percent of its net or an amount, split over its tax classes.
     * The quote stays open for its invoice, which takes the down payment off.
     *
     * @return string id of the draft
     */
    public function downPayment(Quote $quote, ?int $percentPpm, ?int $amountMinor, User $actor): string
    {
        return DB::transaction(function () use ($quote, $percentPpm, $amountMinor, $actor): string {
            $locked = $this->lock($quote);
            $version = $locked->versions()->where('status', 'accepted')->first();
            $refuse = fn (string $error, string $field = 'quote'): never => throw ValidationException::withMessages([$field => __("quotes:errors.{$error}")]);
            if ($version === null) {
                $refuse('not_accepted');
            }
            if ($this->invoiceOf($locked) !== null) {
                $refuse('has_invoice');
            }
            if ($this->companies->isProspect($locked->company_id)) {
                $refuse('still_prospect');
            }
            if (! $this->companies->isActive($locked->company_id)) {
                $refuse('company_inactive');
            }
            $sums = [];
            foreach (self::counting($version->lines()->get()) as $line) {
                $sums[$line->rate_class] = ($sums[$line->rate_class] ?? 0) + $line->net_minor;
            }
            foreach (Amount::discountParts($sums, $version->discount_ppm) as $class => $less) {
                $sums[$class] -= $less;
            }
            if ($amountMinor !== null && $amountMinor > array_sum($sums)) {
                $refuse('advance_above', 'amount');
            }
            $id = $this->invoices->downPayment($locked->company_id, $locked->project_id, $locked->currency, $sums, $percentPpm, $amountMinor, $locked->number, $actor);
            $this->audit->record('quotes.down_payment', $locked, ['number' => $locked->number, 'invoice' => $id], $actor);

            return $id;
        }, 3);
    }

    /**
     * The accepted lines an invoice from the quote bills: with a project made from
     * it, the hours are billed from booked time instead.
     *
     * @param  Collection<int, QuoteLine>  $lines
     * @return Collection<int, QuoteLine>
     */
    public static function billable(Quote $quote, Collection $lines): Collection
    {
        return self::counting($lines)
            ->reject(fn (QuoteLine $l): bool => $quote->project_id !== null && $l->kind === 'hours')->values();
    }

    /** The invoice that stands for this quote, if there is one. */
    public function invoiceOf(Quote $quote): ?string
    {
        return $quote->invoice_id === null ? null : $this->invoices->standing($quote->invoice_id);
    }

    /**
     * The sealed content with the figures for the positions the customer takes, as it
     * would be ordered; without positions, or with ones that exclude each other, as sealed.
     *
     * @param  list<int>  $positions
     * @return array<mixed>
     */
    public function contentWith(QuoteVersion $version, array $positions): array
    {
        $content = $version->content();
        $lines = $version->lines()->get();
        $known = array_values(array_intersect($positions, $lines->filter(fn (QuoteLine $l): bool => $l->choice !== 'included')->map(fn (QuoteLine $l): int => $l->position)->all()));
        $instead = array_filter(array_intersect_key(self::replaces($lines), array_flip($known)));
        if ($known === [] || count($instead) !== count(array_unique($instead))) {
            return $content;
        }
        $taken = self::counting($lines, $known);
        $sums = self::sums($taken, $version->discount_ppm);
        $buyer = is_array($content['buyer'] ?? null) && is_array($content['buyer']['tax'] ?? null) ? $content['buyer']['tax'] : null;
        $text = fn (string $key): ?string => is_string($buyer[$key] ?? null) ? $buyer[$key] : null;
        $tax = $this->tax($buyer === null ? null : ['tax_status' => (string) $text('tax_status'), 'country_code' => (string) $text('country_code'), 'vat_id' => $text('vat_id'), 'tax_number' => $text('tax_number')], $taken, $version->discount_ppm, is_string($content['date'] ?? null) ? $content['date'] : $this->today(), self::addressOf($content), Quote::query()->findOrFail($version->quote_id)->company_id);

        return [...$content, 'subtotal_minor' => $sums['subtotal'], 'discount_minor' => $sums['discount'], 'net_minor' => $sums['net'], 'groups' => $tax['groups'] ?? null, 'gross_minor' => $tax === null ? null : $tax['net_minor'] + $tax['tax_minor']];
    }

    /**
     * The order confirmation of an accepted quote (S-1731): its accepted lines and total under a number of
     * its own, sealed once. A quote has one; it never changes.
     *
     * @throws ValidationException
     */
    public function confirm(Quote $quote, User $actor): OrderConfirmation
    {
        return DB::transaction(function () use ($quote, $actor): OrderConfirmation {
            $locked = $this->lock($quote);
            $version = $locked->versions()->where('status', 'accepted')->first();
            $refuse = fn (string $why) => throw ValidationException::withMessages(['quote' => __("quotes:errors.{$why}")]);
            if ($version === null) {
                $refuse('confirmation_not_accepted');
            }
            if (OrderConfirmation::query()->where('quote_id', $locked->id)->exists()) {
                $refuse('has_confirmation');
            }
            if ($this->companies->isProspect($locked->company_id) || ! $this->companies->isActive($locked->company_id)) {
                $refuse('confirmation_company');
            }
            $content = $this->confirmationContent($locked, $version);
            // A tax the quote showed must still be determinable for the accepted selection.
            if (($content['net_minor'] ?? null) !== $version->net_minor || (($version->content()['gross_minor'] ?? null) !== null && ($content['gross_minor'] ?? null) === null)) {
                $refuse('confirmation_total');
            }
            $content['number'] = $this->confirmationNumber();
            $snapshot = json_encode($content, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $confirmation = OrderConfirmation::query()->create([
                'quote_id' => $locked->id, 'quote_version_id' => $version->id, 'number' => $content['number'], 'issued_on' => $this->today(),
                'snapshot' => $snapshot, 'content_hash' => hash('sha256', $snapshot), 'created_by' => $actor->id,
            ]);
            $this->audit->record('quotes.confirmed', $locked, ['number' => $locked->number, 'version' => $version->version, 'confirmation' => $confirmation->number, 'hash' => $confirmation->content_hash], $actor);

            return $confirmation;
        }, 3);
    }

    /**
     * What the confirmation of an accepted version says: only the lines that count, as ordinary lines.
     * Also the preview before it is made, which has no number.
     *
     * @return array<array-key, mixed>
     */
    public function confirmationContent(Quote $quote, QuoteVersion $version): array
    {
        $lines = $version->lines()->get();
        $positions = self::counting($lines)->map(fn (QuoteLine $l): int => $l->position)->values()->all();
        $content = $this->contentWith($version, array_values($lines->filter(fn (QuoteLine $l): bool => $l->chosen)->map(fn (QuoteLine $l): int => $l->position)->all()));
        $kept = [];
        foreach (is_array($content['lines'] ?? null) ? $content['lines'] : [] as $line) {
            if (is_array($line) && in_array($line['position'] ?? null, $positions, true)) {
                $kept[] = [...$line, 'choice' => 'included', 'replaces' => null];
            }
        }
        $locale = is_string($content['locale'] ?? null) ? $content['locale'] : 'bs';
        // The offer texts speak of an offer (validity, "we look forward to your order"): they stay with the quote.
        unset($content['intro'], $content['closing'], $content['valid_until'], $content['files']);

        return [
            // The quote's number is not the confirmation's: a preview has none.
            ...$content, 'number' => '', 'lines' => $kept, 'date' => $this->today(), 'quote_number' => $quote->number, 'quote_version' => $version->version,
            'accepted_on' => $version->decided_on?->toDateString(),
            'labels' => [...(is_array($content['labels'] ?? null) ? $content['labels'] : []), ...$this->pdf->labels(['quotes:document.confirmation'], $locale)],
        ];
    }

    private function confirmationNumber(): string
    {
        $prefix = $this->settings->get('quotes.confirmation_number_prefix');
        $pattern = $this->settings->get('quotes.confirmation_number_pattern');

        return $this->numbers->next('order_confirmation', is_string($prefix) && $prefix !== '' ? $prefix : 'OC', 1, null, is_string($pattern) && $pattern !== '' ? $pattern : null);
    }

    /**
     * The lines that make up the total: the included ones, the optional ones the customer
     * takes, and an alternative in the place of the line it replaces.
     *
     * @param  Collection<int, QuoteLine>  $lines  all lines of a version in their order
     * @param  list<int>|null  $taken  positions; null for those chosen at the acceptance
     * @return Collection<int, QuoteLine>
     */
    public static function counting(Collection $lines, ?array $taken = null): Collection
    {
        $taken ??= $lines->filter(fn (QuoteLine $l): bool => $l->chosen)->map(fn (QuoteLine $l): int => $l->position)->values()->all();
        $replaced = array_intersect_key(self::replaces($lines), array_flip($taken));

        return $lines->filter(fn (QuoteLine $l): bool => $l->choice === 'included' ? ! in_array($l->position, $replaced, true) : in_array($l->position, $taken, true));
    }

    /**
     * @param  Collection<int, QuoteLine>  $lines  all lines of a version in their order
     * @return array<int, int|null> position of an alternative => position of the last included line above it
     */
    public static function replaces(Collection $lines): array
    {
        $above = null;
        $result = [];
        foreach ($lines as $line) {
            if ($line->choice === 'included') {
                $above = $line->position;
            } elseif ($line->choice === 'alternative') {
                $result[$line->position] = $above;
            }
        }

        return $result;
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
     * @param  array{postal_code: string|null, region: string|null, country_code: string, ...}|null  $address  where the customer is, for US sales tax
     * @return array{groups: list<array{case: string, category: string, rate_ppm: int, net_minor: int, tax_minor: int, parts?: list<array{name: string, level: string, rate_ppm: int, tax_minor: int}>}>, net_minor: int, tax_minor: int, notices: list<string>}|null
     */
    public function tax(?array $customer, Collection $lines, int $discountPpm, string $date, ?array $address = null, string $companyId = ''): ?array
    {
        return $this->basis->tax($customer, array_values($lines->map(fn (QuoteLine $l): array => ['net_minor' => $l->net_minor, 'rate_class' => $l->rate_class])->all()), $discountPpm, $date, $address, $companyId);
    }

    /**
     * @param  array<array-key, mixed>  $content
     * @return array{postal_code: string|null, region: string|null, country_code: string}|null
     */
    private static function addressOf(array $content): ?array
    {
        $address = is_array($content['buyer'] ?? null) && is_array($content['buyer']['address'] ?? null) ? $content['buyer']['address'] : null;
        $text = fn (string $key): ?string => is_string($address[$key] ?? null) ? $address[$key] : null;

        return $address === null ? null : ['postal_code' => $text('postal_code'), 'region' => $text('region'), 'country_code' => (string) $text('country_code')];
    }

    /**
     * @param  list<LineData>  $lines
     * @param  array<array-key, QuoteLine>  $known  the lines of the version it starts from, by id
     */
    private function write(Quote $quote, QuoteVersion $version, array $lines, array $known, bool $costs): void
    {
        // Held until the end of the save, so no role is deleted while a line names it (S-1746).
        $there = $this->rates->hold(array_values(array_unique(array_filter(array_map(fn (array $l): ?string => $l['kind'] === 'hours' ? $l['job_role_id'] : null, $lines)))));
        $roles = array_column($this->rates->roles($quote->currency, $this->today(), $quote->company_id), null, 'id');
        // An item removed from the catalogue since stays with the lines that already came from it.
        $items = array_values(array_filter(array_map(fn (QuoteLine $l): ?string => $l->catalog_item_id, array_values($known))));
        $new = array_values(array_diff(array_unique(array_filter(array_map(fn (array $l): ?string => $l['catalog_item_id'] ?? null, $lines))), $items));
        $items = [...$items, ...($new === [] ? [] : $this->catalog->known($new))];
        foreach ($lines as $i => $line) {
            $old = $known[$line['id'] ?? ''] ?? null;
            $role = $line['kind'] === 'hours' ? $line['job_role_id'] : null;
            if ($role !== null && (! in_array($role, $there, true) || ((! isset($roles[$role]) || $roles[$role]['retired']) && $role !== $old?->job_role_id))) {
                throw ValidationException::withMessages(["lines.{$i}.job_role_id" => __('quotes:errors.job_role')]);
            }
            if (($line['catalog_item_id'] ?? null) !== null && ! in_array($line['catalog_item_id'], $items, true)) {
                throw ValidationException::withMessages(["lines.{$i}.catalog_item_id" => __('quotes:errors.catalog_item')]);
            }
            // Who may not see costs neither sets nor loses them.
            $cost = $costs ? $line['unit_cost'] : ($old !== null && $old->job_role_id === $role && $old->kind === $line['kind'] ? $old->unit_cost : null);
            $cost ??= $role === null ? null : ($roles[$role]['cost'] ?? null);
            // A line sent twice is a copy: only the first is still the same line.
            unset($known[$line['id'] ?? ''], $line['id']);
            QuoteLine::query()->create([
                ...$line, 'quote_version_id' => $version->id, 'line_key' => $old?->key(), 'position' => $i + 1, 'job_role_id' => $role, 'unit' => $line['kind'] === 'hours' ? 'hour' : $line['unit'], 'unit_cost' => $cost,
                'net_minor' => self::amount($line['quantity'], $line['unit_price'], $line['discount_ppm'], $quote->currency),
                'cost_minor' => $cost === null ? null : self::amount($line['quantity'], $cost, 0, $quote->currency),
            ]);
        }
        $version->update(['net_minor' => self::sums(self::counting($version->lines()->get(), []), $version->discount_ppm)['net']]);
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

    private function dropDraft(QuoteVersion $draft): void
    {
        foreach ($draft->lines()->get() as $line) {
            $line->delete();
        }
        $draft->delete();
    }

    private function ensureSeen(string $now, ?string $seen): void
    {
        if ($seen === null || hash_equals($now, $seen)) {
            return;
        }
        $split = fn (string $mark): array => [substr($mark, 0, 64), ...str_split(substr($mark, 64), 16)];
        // A mark from before the update, or of a version that was sent since, does not say which part.
        $parts = strlen($now) > 64 && strlen($seen) === strlen($now) ? array_values(array_intersect_key(['quote', ...array_keys(self::SEALED)], array_diff_assoc($split($now), $split($seen)))) : [];

        throw QuoteChanged::of($parts);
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
