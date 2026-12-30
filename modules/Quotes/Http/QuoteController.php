<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Http;

use App\Ai\Gateway;
use App\Audit\AuditLog;
use App\Documents\Numbers;
use App\Domain\Money\Amount;
use App\Domain\Tax\TaxEngine;
use App\Files\FileStore;
use App\Http\Controllers\Controller;
use App\I18n\Locales;
use App\I18n\TenantLanguages;
use App\Models\SharedLink;
use App\Models\User;
use App\Modules\TenantModules;
use App\SavedViews\SavedViews;
use App\SecondLook\SecondLooks;
use App\SharedLinks\ExternalSharing;
use App\Support\TableFile;
use App\Support\TextTable;
use App\Tenancy\PlanLimit;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Invoices\Contracts\CatalogItems;
use Modules\Invoices\Contracts\DocumentBasis;
use Modules\Invoices\Contracts\InvoiceDrafts;
use Modules\Invoices\Contracts\SavedTexts;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Quotes\Contracts\QuoteMaterial;
use Modules\Quotes\Domain\CostingReader;
use Modules\Quotes\Domain\CostingSheet;
use Modules\Quotes\Domain\Deliveries;
use Modules\Quotes\Domain\DeliveryNote;
use Modules\Quotes\Domain\OrderConfirmation;
use Modules\Quotes\Domain\Quote;
use Modules\Quotes\Domain\QuoteDelivery;
use Modules\Quotes\Domain\QuoteDoc;
use Modules\Quotes\Domain\QuoteFile;
use Modules\Quotes\Domain\QuoteFiles;
use Modules\Quotes\Domain\QuoteFilter;
use Modules\Quotes\Domain\QuoteLine;
use Modules\Quotes\Domain\QuotePdf;
use Modules\Quotes\Domain\Quotes;
use Modules\Quotes\Domain\QuoteVersion;
use Modules\Quotes\Domain\SendQuote;
use Modules\Rates\Contracts\RoleRates;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * @phpstan-import-type QuoteData from Quotes
 * @phpstan-import-type Result from CostingReader as CostingResult
 */
class QuoteController extends Controller
{
    /** Addresses one person may send quotes to within a day. */
    private const int MAILS_A_DAY = 100;

    private const int EXPORT_LIMIT = 5000;

    public function index(Request $request, Quotes $quotes, CompanyDirectory $companies, TenantContext $tenant, Locales $locales): Response
    {
        $filters = self::filters($request);
        $page = self::filtered($filters, $companies, $quotes, $tenant)->paginate(50)->withQueryString();

        return Inertia::render('Quotes::Quotes', [
            'quotes' => ['data' => self::rows($page->items(), $companies, $quotes->today()), 'prev_page_url' => $page->previousPageUrl(), 'next_page_url' => $page->nextPageUrl()],
            'companies' => array_map(fn (array $c): array => ['value' => $c['id'], 'text' => $c['name']], $companies->choices()),
            'canCreate' => $this->currentUser($request)->can('quotes.create'),
            'filters' => (object) $filters,
            'saved' => app(SavedViews::class)->bar('quotes', $this->currentUser($request), $request),
            // Who may write down somebody who is no customer yet (GS-01).
            'prospect' => $this->currentUser($request)->can('crm.prospects.create') ? [
                'country' => $tenant->current()->country_code, 'locale' => app(TenantLanguages::class)->official(),
                'locales' => array_map(fn (string $l): array => ['value' => $l, 'text' => locale_get_display_name($l, $l) ?: $l], $locales->reviewed()),
            ] : null,
        ]);
    }

    public function show(Request $request, string $quote, Quotes $quotes, CompanyDirectory $companies, ProjectDirectory $projects, RoleRates $rates, QuoteMaterial $material, Gateway $gateway): Response
    {
        $model = Quote::query()->findOrFail($quote);
        $user = $this->currentUser($request);
        $version = self::version($request, $model);
        $costs = $user->can('rates.view_cost');
        $today = $quotes->today();
        $texts = $user->can('quotes.create') && $user->can('invoices.create');
        $textLocale = (string) ($companies->billing($model->company_id, $today)['document_locale'] ?? 'bs');
        $project = $model->project_id === null ? null : ($projects->projects([$model->project_id])[$model->project_id] ?? null);

        return Inertia::render('Quotes::Quote', [
            // What was delivered and what is left of the accepted lines (S-1731).
            'deliveryNotes' => self::notesOf($model),
            'toDeliver' => array_values(app(Deliveries::class)->open($model)),
            // The order confirmation, once it is made (S-1731).
            'confirmation' => OrderConfirmation::query()->where('quote_id', $model->id)->first(['id', 'tenant_id', 'number', 'issued_on'])?->only(['number', 'issued_on']),
            'quote' => [
                ...$model->only(['id', 'number', 'title', 'currency']),
                'company' => $companies->names([$model->company_id])[$model->company_id] ?? '',
                'project' => $project === null ? null : ['id' => $project['id'], 'number' => $project['number'], 'name' => $project['name']],
                'invoice_id' => $user->can('invoices.view') ? $quotes->invoiceOf($model) : null,
                'invoiced' => $quotes->invoiceOf($model) !== null,
                'versions' => $model->versions()->get()->map(fn (QuoteVersion $v): array => ['version' => $v->version, 'status' => $v->shownStatus($today)])->all(),
            ],
            'version' => self::details($model, $version, $quotes, $costs),
            'looks' => self::looksOf($model, $model->latest(), $quotes, $user),
            'roles' => array_map(fn (array $r): array => [...$r, 'cost' => $costs ? $r['cost'] : null], $user->can('quotes.create') ? $rates->roles($model->currency, $today, $model->company_id) : []),
            'companies' => $user->can('quotes.create') ? array_map(fn (array $c): array => ['value' => $c['id'], 'text' => $c['name']], $companies->choices()) : [],
            'recipients' => $user->can('quotes.send') ? $companies->contactAddresses($model->company_id) : [],
            'deliveries' => QuoteDelivery::query()->where('quote_version_id', $version->id)->orderByDesc('created_at')->limit(20)->get()->map(fn (QuoteDelivery $d): array => ['id' => $d->id, 'recipient' => $d->recipient, 'kind' => $d->kind, 'status' => $d->status, 'at' => $d->created_at?->toIso8601String()])->all(),
            // Quotes to start a draft from, where a module offers to write one (PRD-AI-08).
            'past' => $user->can('quotes.create') && $gateway->available($user, 'quote_drafts.draft') ? $material->past() : null,
            // The look of this draft (S-1853); only while invoicing is switched on.
            'look' => $user->can('quotes.create') && $model->latest()->isDraft() && app(TenantModules::class)->isEnabled('invoices') ? app(DocumentBasis::class)->lookChoice($model->company_id, $model->document_look_id, route('quotes.look', $model, absolute: false)) : null,
            'today' => $today,
            // Saved opening and closing texts, as for invoice drafts (S-1740): who may keep them there may use them here.
            'textBlocks' => $texts ? app(SavedTexts::class)->forLocale($textLocale) : [],
            'textLocale' => $texts ? $textLocale : null,
            // Lines from the catalogue (S-1739), as on an invoice draft; only while invoicing is switched on.
            'catalog' => $texts && $user->can('invoices.view') && app(TenantModules::class)->isEnabled('invoices') ? app(CatalogItems::class)->forDraft($textLocale, $model->currency) : [],
            // The own fields of projects, asked when the project starts (BL-104).
            'projectFields' => $user->can('quotes.convert') && $user->can('projects.create') ? $quotes->projectFields($user) : [],
            'link' => $request->session()->get('quote_link'),
            'linkNeedsRecipient' => app(ExternalSharing::class)->active(),
            'linkUntil' => $request->session()->get('quote_link_until'),
            'hasLinks' => $user->can('quotes.send') && $quotes->hasLinks($model),
            'can' => ['confirm' => $user->can('quotes.convert'), 'create' => $user->can('quotes.create'), 'send' => $user->can('quotes.send'), 'convert' => $user->can('quotes.convert') && $user->can('projects.create'), 'invoice' => $user->can('quotes.convert') && $user->can('invoices.create'), 'down_payment' => $user->can('quotes.convert') && $user->can('invoices.create') && app(InvoiceDrafts::class)->downPayments(), 'costs' => $costs, 'contacts' => $user->can('crm.contacts.manage')],
        ]);
    }

    public function store(Request $request, Quotes $quotes): RedirectResponse
    {
        return to_route('quotes.show', self::newQuote($request, $quotes, $this->currentUser($request))->id);
    }

    public function update(Request $request, string $quote, Quotes $quotes): RedirectResponse
    {
        $user = $this->currentUser($request);
        $quotes->save(Quote::query()->findOrFail($quote), self::input($request), $user, $user->can('rates.view_cost'), self::seen($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('quotes:toast.saved')]);

        return to_route('quotes.show', $quote);
    }

    /** The draft as the editor has it, as it would print: nothing of it is saved (S-1703). */
    public function livePreview(Request $request, string $quote, Quotes $quotes, QuotePdf $pdf): HttpResponse
    {
        $user = $this->currentUser($request);

        return self::liveFile($request, Quote::query()->findOrFail($quote), $quotes, $pdf, $user, $user->can('rates.view_cost'));
    }

    /** Shared by the web route and the API. */
    public static function liveFile(Request $request, Quote $quote, Quotes $quotes, QuotePdf $pdf, User $user, bool $costs): HttpResponse
    {
        abort_unless($quote->latest()->isDraft(), 404);
        // One at a time for a person, so typing in large drafts cannot take all the workers.
        $one = Cache::lock("quote-preview:{$user->id}", 30);
        abort_unless($one->get() === true, 429, '', ['Retry-After' => '1']);
        try {
            // Saved as "Save" would, read, and always taken back: nothing is stored or recorded.
            $content = app(AuditLog::class)->rehearse(function () use ($request, $quote, $quotes, $user, $costs): ?array {
                $version = $quotes->save($quote, self::input($request), $user, $costs, self::seen($request));

                // Read again: the title is among what was just written.
                return $quotes->preview($quote->refresh(), $version)['content'];
            });
            abort_if($content === null, 422);

            // Rendered after the rollback, so no row stays locked for as long as that takes.
            return response($pdf->render($content, true), 200, [
                'Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="draft.pdf"', 'Cache-Control' => 'private, no-store',
            ]);
        } finally {
            $one->release();
        }
    }

    public function attach(Request $request, string $quote, QuoteFiles $files): RedirectResponse
    {
        self::upload($request, $quote, $files, $this->currentUser($request));

        return to_route('quotes.show', $quote);
    }

    public function orderFiles(Request $request, string $quote, QuoteFiles $files): RedirectResponse
    {
        self::arrange($request, $quote, $files, $this->currentUser($request));

        return to_route('quotes.show', $quote);
    }

    public function detach(Request $request, string $quote, string $file, QuoteFiles $files): RedirectResponse
    {
        $files->remove(Quote::query()->findOrFail($quote), strtolower($file), $this->currentUser($request));

        return to_route('quotes.show', $quote);
    }

    /** For who may see the quote, also of an earlier version. */
    public function attachment(string $quote, string $file, FileStore $store): StreamedResponse
    {
        return self::fileOf($quote, $file, $store);
    }

    public static function fileOf(string $quote, string $file, FileStore $store): StreamedResponse
    {
        $row = QuoteFile::query()->whereIn('quote_version_id', QuoteVersion::query()->where('quote_id', Quote::query()->findOrFail($quote)->id)->select('id'))->findOrFail(strtolower($file));

        return $store->download($row->file, false);
    }

    public static function upload(Request $request, string $quote, QuoteFiles $files, User $user): QuoteFile
    {
        $model = Quote::query()->findOrFail($quote);
        $request->validate(['file' => ['required', 'file']]);
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);

        return $files->add($model, $file, $user);
    }

    public static function arrange(Request $request, string $quote, QuoteFiles $files, User $user): void
    {
        $model = Quote::query()->findOrFail($quote);
        /** @var array{files: list<string>} $data */
        $data = $request->validate(['files' => ['required', 'list', 'max:'.QuoteFiles::LIMIT], 'files.*' => ['required', 'string', 'ulid', 'distinct:ignore_case']]);
        $files->order($model, array_map(strtolower(...), $data['files']), $user);
    }

    /** @return list<array{id: string, name: string, bytes: int, infected: bool}> */
    public static function filesOf(QuoteVersion $version): array
    {
        return array_values(app(QuoteFiles::class)->of($version)->map(fn (QuoteFile $f): array => ['id' => $f->id, 'name' => $f->file->original_name, 'bytes' => $f->file->size_bytes, 'infected' => $f->file->isInfected()])->all());
    }

    public function discard(Request $request, string $quote, Quotes $quotes): RedirectResponse
    {
        return $quotes->discard(Quote::query()->findOrFail($quote), $this->currentUser($request)) ? to_route('quotes.show', $quote) : to_route('quotes.index');
    }

    public function export(Request $request, Quotes $quotes, CompanyDirectory $companies, TenantContext $tenant, AuditLog $audit): HttpResponse|RedirectResponse
    {
        try {
            return self::exportFile($request, $quotes, $companies, $tenant, $audit, $this->currentUser($request));
        } catch (ValidationException $e) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $e->getMessage()]);

            return to_route('quotes.index', self::filters($request));
        }
    }

    /** The filtered list as a file; amounts in minor units, days as ISO dates. */
    public static function exportFile(Request $request, Quotes $quotes, CompanyDirectory $companies, TenantContext $tenant, AuditLog $audit, User $user): HttpResponse
    {
        $request->validate(['format' => ['sometimes', Rule::in(TextTable::FORMATS)]]);
        $filters = self::filters($request);
        $format = $request->string('format')->toString() ?: 'csv';
        $found = self::filtered($filters, $companies, $quotes, $tenant)->limit(self::EXPORT_LIMIT + 1)->get()->all();
        if (count($found) > self::EXPORT_LIMIT) {
            throw ValidationException::withMessages(['format' => __('core:list.too_many', ['count' => self::EXPORT_LIMIT])]);
        }
        $rows = self::rows($found, $companies, $quotes->today());
        // Which filters, never what was searched for: that can be a name.
        $audit->record('quotes.exported', null, ['format' => $format, 'count' => count($rows), 'filters' => array_keys($filters)], $user);
        // Money goes to others: no language that nobody has read (S-1773).
        $locale = app(TenantLanguages::class)->official(app()->getLocale());
        $head = array_map(fn (string $column): string => __("quotes:field.{$column}", [], $locale), ['number', 'title', 'company', 'status', 'valid_until', 'net', 'currency']);

        $text = fn (mixed $value): string => is_scalar($value) ? (string) $value : '';

        return TextTable::response('quotes-'.$quotes->today(), $format, $head, array_map(fn (array $r): array => [
            $text($r['number']), $text($r['title']), $text($r['company']), __('quotes:status.'.$text($r['status']), [], $locale), $text($r['valid_until']), $text($r['net_minor']), $text($r['currency']),
        ], $rows));
    }

    /** @return array<string, string> the filters of the list that are set */
    public static function filters(Request $request): array
    {
        $request->validate(QuoteFilter::rules());

        $set = [];
        foreach (array_keys(QuoteFilter::rules()) as $name) {
            $value = trim($request->string($name)->toString());
            if ($value !== '') {
                $set[$name] = $value;
            }
        }

        return $set;
    }

    /**
     * @param  array<string, string>  $filters
     * @return Builder<Quote>
     */
    public static function filtered(array $filters, CompanyDirectory $companies, Quotes $quotes, TenantContext $tenant): Builder
    {
        return QuoteFilter::apply(self::list(), $filters, $companies, $quotes->today(), $tenant->current()->timezone);
    }

    public function duplicate(Request $request, string $quote, Quotes $quotes): RedirectResponse
    {
        $copy = self::copy($request, Quote::query()->findOrFail($quote), $quotes, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('quotes:toast.saved')]);

        return to_route('quotes.show', $copy->id);
    }

    public static function copy(Request $request, Quote $quote, Quotes $quotes, User $user): Quote
    {
        $request->validate(['company_id' => ['sometimes', 'nullable', 'ulid']]);

        return $quotes->duplicate($quote, $request->filled('company_id') ? $request->string('company_id')->lower()->toString() : null, $user);
    }

    public function send(Request $request, string $quote, Quotes $quotes, CompanyDirectory $companies): RedirectResponse
    {
        $model = Quote::query()->findOrFail($quote);
        self::dispatchQuote($request, $model, $quotes, $companies, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('quotes:toast.sent')]);

        return to_route('quotes.show', $quote);
    }

    /** Asks a second person for the yes (S-1890). */
    public function askLook(Request $request, string $quote, Quotes $quotes): RedirectResponse
    {
        $quotes->askLook(Quote::query()->findOrFail($quote), $this->currentUser($request), self::seenOrFail($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:second_look.toast.asked')]);

        return to_route('quotes.show', $quote);
    }

    public function decideLook(Request $request, string $quote, string $look, Quotes $quotes): RedirectResponse
    {
        self::answerLook($request, Quote::query()->findOrFail($quote), $look, $quotes, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:second_look.toast.decided')]);

        return to_route('quotes.show', $quote);
    }

    public static function answerLook(Request $request, Quote $quote, string $look, Quotes $quotes, User $user): void
    {
        $request->validate(['approved' => ['required', 'boolean'], 'reason' => ['nullable', 'string', 'max:500']]);
        $quotes->decideLook($quote, strtolower($look), $request->boolean('approved'), $request->filled('reason') ? $request->string('reason')->toString() : null, $user);
    }

    public static function seenOrFail(Request $request): string
    {
        return self::seen($request) ?? throw ValidationException::withMessages(['seen' => __('validation.required', ['attribute' => 'seen'])]);
    }

    /** @return array{needed: bool, answers: list<array<string, mixed>>} the second look at the latest version (S-1890) */
    public static function looksOf(Quote $quote, QuoteVersion $version, Quotes $quotes, User $user): array
    {
        $looks = app(SecondLooks::class);

        return ['needed' => $quotes->needsLook($quote, $version), 'answers' => $looks->history('quotes', $quote, $user, $looks->on('quotes') ? $quotes->authors($quote) : [], $version->isDraft() ? ['send' => $quotes->markOf($quote, $version)] : [])];
    }

    /** A link to hand over in another way; shown once. */
    public function link(Request $request, string $quote, Quotes $quotes): RedirectResponse
    {
        $made = self::newLink($request, Quote::query()->findOrFail($quote), $quotes, $this->currentUser($request));

        return to_route('quotes.show', $quote)->with('quote_link', $made['url'])->with('quote_link_until', $made['until']);
    }

    /** Every link to the quote stops working, also those in mails. */
    public function endLinks(Request $request, string $quote, Quotes $quotes): RedirectResponse
    {
        $quotes->endLinks(Quote::query()->findOrFail($quote), $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('quotes:toast.links_ended')]);

        return to_route('quotes.show', $quote);
    }

    public function decide(Request $request, string $quote, Quotes $quotes): RedirectResponse
    {
        self::decision($request, Quote::query()->findOrFail($quote), $quotes, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('quotes:toast.saved')]);

        return to_route('quotes.show', $quote);
    }

    /** The acceptance confirmed with who and which day, and the invoice draft made in the same step (S-1720). */
    public function acceptInvoice(Request $request, string $quote, Quotes $quotes): RedirectResponse
    {
        return to_route('invoices.show', self::acceptedInvoice($request, Quote::query()->findOrFail($quote), $quotes, $this->currentUser($request)));
    }

    public static function acceptedInvoice(Request $request, Quote $quote, Quotes $quotes, User $user): string
    {
        $request->validate([
            'decided_on' => ['required', 'date_format:Y-m-d'], 'name' => ['required', 'string', 'max:191'], 'note' => ['nullable', 'string', 'max:500'],
            'positions' => ['sometimes', 'list', 'max:200'], 'positions.*' => ['integer', 'between:1,200', 'distinct'],
            'service_from' => ['nullable', 'required_with:service_to', 'date_format:Y-m-d'], 'service_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:service_from'],
        ]);
        $sent = self::decidedVersion($request, $quote);
        $text = fn (string $key): ?string => $request->filled($key) ? $request->string($key)->toString() : null;

        return $quotes->acceptAndInvoice($sent, array_values(array_map(fn (mixed $p): int => is_numeric($p) ? (int) $p : 0, $request->array('positions'))), $request->string('name')->toString(), $text('note'), $request->string('decided_on')->toString(), $user, $text('service_from'), $text('service_to'));
    }

    public function project(Request $request, string $quote, Quotes $quotes): RedirectResponse
    {
        return to_route('projects.show', self::newProject($request, Quote::query()->findOrFail($quote), $quotes, $this->currentUser($request))->project_id);
    }

    /** The confirmed "Create invoice" of an accepted quote (GS-06). */
    public function invoice(Request $request, string $quote, Quotes $quotes): RedirectResponse
    {
        return to_route('invoices.show', self::newInvoice($request, Quote::query()->findOrFail($quote), $quotes, $this->currentUser($request)));
    }

    public static function newInvoice(Request $request, Quote $quote, Quotes $quotes, User $user): string
    {
        $request->validate(['service_from' => ['nullable', 'required_with:service_to', 'date_format:Y-m-d'], 'service_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:service_from']]);
        $day = fn (string $field): ?string => $request->filled($field) ? $request->string($field)->toString() : null;

        return $quotes->toInvoice($quote, $user, $day('service_from'), $day('service_to'));
    }

    public function downPayment(Request $request, string $quote, Quotes $quotes): RedirectResponse
    {
        return to_route('invoices.show', self::newDownPayment($request, Quote::query()->findOrFail($quote), $quotes, $this->currentUser($request)));
    }

    /** Shared by the web route and the API: a percent of the accepted net, or an amount. */
    public static function newDownPayment(Request $request, Quote $quote, Quotes $quotes, User $user): string
    {
        $request->validate(['percent' => ['nullable', 'string', 'regex:/^\d{1,3}([.,]\d{1,2})?\z/', 'required_without:amount'], 'amount' => ['nullable', 'string', 'regex:/^\d{1,10}([.,]\d{1,2})?\z/', 'prohibits:percent']]);
        $number = fn (string $field): string => str_replace(',', '.', $request->string($field)->toString());

        return $request->filled('percent')
            ? $quotes->downPayment($quote, BigDecimal::of($number('percent'))->multipliedBy(10_000)->toInt(), null, $user)
            : $quotes->downPayment($quote, null, Amount::line('1', $number('amount'), $quote->currency), $user);
    }

    public function pdf(Request $request, string $quote, Quotes $quotes, QuotePdf $pdf, AuditLog $audit): HttpResponse
    {
        return self::pdfFile($request, Quote::query()->findOrFail($quote), $quotes, $pdf, $audit, $this->currentUser($request));
    }

    public function docx(Request $request, string $quote, QuoteDoc $doc, AuditLog $audit): HttpResponse
    {
        return self::wordFile($request, Quote::query()->findOrFail($quote), $doc, $audit, $this->currentUser($request));
    }

    public function costing(Request $request, string $quote, CostingSheet $sheet, AuditLog $audit): HttpResponse
    {
        return self::costingFile($request, Quote::query()->findOrFail($quote), $sheet, $audit, $this->currentUser($request));
    }

    // What follows is shared by the web routes and the API.

    /** @return Builder<Quote> with the versions, without their texts and sealed contents */
    public static function list(): Builder
    {
        return Quote::query()->with(['versions' => fn (Relation $q) => $q->select(['id', 'tenant_id', 'quote_id', 'version', 'status', 'valid_until', 'net_minor'])]);
    }

    /** The fingerprint of what the person had on the screen ("seen"). */
    public static function seen(Request $request): ?string
    {
        $request->validate(['seen' => ['nullable', 'string', 'regex:/^(?:[0-9a-f]{64}|[0-9a-f]{144})\z/']]);

        return $request->filled('seen') ? $request->string('seen')->toString() : null;
    }

    public static function newQuote(Request $request, Quotes $quotes, User $user): Quote
    {
        $request->validate([
            'company_id' => ['required_without:prospect', 'prohibits:prospect', 'ulid'], 'title' => ['required_without:prospect', 'nullable', 'string', 'max:191'],
            'prospect' => ['sometimes', 'array:name,email,country_code,business,vat_id,contact_name,line1,region,postal_code,city,document_locale'],
        ]);
        $title = $request->string('title')->trim()->toString();
        if (! $request->has('prospect')) {
            return $quotes->create($request->string('company_id')->lower()->toString(), $title, $user);
        }
        abort_unless($user->can('crm.prospects.create'), 403);

        // Together or not at all: no prospect without the quote that was the reason for it.
        return DB::transaction(function () use ($request, $quotes, $user, $title): Quote {
            try {
                $companyId = app(CompanyDirectory::class)->startProspect($request->array('prospect'), $user);
            } catch (ValidationException $e) {
                // The fields of the form sit under "prospect".
                throw ValidationException::withMessages(array_combine(array_map(fn (string $key): string => "prospect.{$key}", array_keys($e->errors())), array_values($e->errors())));
            }

            return $quotes->create($companyId, $title !== '' ? $title : $quotes->titleFor($companyId), $user);
        });
    }

    public function look(Request $request, string $quote, Quotes $quotes, DocumentBasis $basis): RedirectResponse
    {
        self::chooseLook($request, $quote, $quotes, $basis, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('quotes:look_saved')]);

        return to_route('quotes.show', $quote);
    }

    public static function chooseLook(Request $request, string $quote, Quotes $quotes, DocumentBasis $basis, User $user): ?string
    {
        $model = Quote::query()->findOrFail($quote);
        $request->validate(['look' => ['present', 'nullable', 'string']]);
        $look = $basis->knownLook($request->input('look'));
        $quotes->setLook($model, $look, $user);

        return $look;
    }

    /** @return QuoteData */
    public static function input(Request $request): array
    {
        $number = 'regex:/^\d{1,10}([.,]\d{1,4})?\z/';
        $percent = ['nullable', 'string', 'regex:/^(100([.,]0{1,2})?|\d{1,2}([.,]\d{1,2})?)\z/'];
        /** @var array{title: string, valid_until: string, discount?: string|null, intro?: string|null, closing?: string|null, lines?: list<array{id?: string|null, kind: string, job_role_id?: string|null, catalog_item_id?: string|null, description: string, quantity: string, unit: string, unit_price: string, unit_cost?: string|null, discount?: string|null, rate_class: string, choice: string}>} $data */
        $data = Validator::make($request->all(), [
            'title' => ['required', 'string', 'max:191'], 'valid_until' => ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before:2100-01-01'], 'discount' => $percent,
            'intro' => ['nullable', 'string', 'max:5000'], 'closing' => ['nullable', 'string', 'max:5000'],
            'lines' => ['present', 'list', 'max:200'], 'lines.*' => ['array:id,kind,job_role_id,catalog_item_id,description,quantity,unit,unit_price,unit_cost,discount,rate_class,choice'],
            'lines.*.id' => ['nullable', 'ulid'], 'lines.*.kind' => ['required', Rule::in(QuoteLine::KINDS)], 'lines.*.job_role_id' => ['nullable', 'ulid'], 'lines.*.catalog_item_id' => ['nullable', 'ulid'],
            'lines.*.description' => ['required', 'string', 'max:500'], 'lines.*.quantity' => ['required', 'string', $number], 'lines.*.unit' => ['required', Rule::in(QuoteLine::UNITS)],
            'lines.*.unit_price' => ['required', 'string', $number], 'lines.*.unit_cost' => ['nullable', 'string', $number], 'lines.*.discount' => $percent,
            'lines.*.rate_class' => ['required', Rule::in(TaxEngine::rateClasses(app(TenantContext::class)->current()->country_code))], 'lines.*.choice' => ['required', Rule::in(QuoteLine::CHOICES)],
        ])->validate();
        foreach ($data['lines'] ?? [] as $i => $line) {
            // Time is invoiced at the standard rate.
            if ($line['kind'] === 'hours' && $line['rate_class'] !== 'standard') {
                throw ValidationException::withMessages(["lines.{$i}.rate_class" => __('quotes:errors.rate_class')]);
            }
        }
        $decimal = fn (?string $value): ?string => $value === null ? null : str_replace(',', '.', $value);
        $ppm = fn (?string $value): int => BigDecimal::of($decimal($value) ?? '0')->multipliedBy(10_000)->toInt();

        return [
            'title' => $data['title'], 'valid_until' => $data['valid_until'], 'discount_ppm' => $ppm($data['discount'] ?? null), 'intro' => $data['intro'] ?? null, 'closing' => $data['closing'] ?? null,
            'lines' => array_map(fn (array $l): array => [
                'id' => isset($l['id']) ? strtolower($l['id']) : null, 'kind' => $l['kind'], 'job_role_id' => isset($l['job_role_id']) ? strtolower($l['job_role_id']) : null, 'catalog_item_id' => isset($l['catalog_item_id']) ? strtolower($l['catalog_item_id']) : null, 'description' => $l['description'],
                'quantity' => (string) $decimal($l['quantity']), 'unit' => $l['unit'], 'unit_price' => (string) $decimal($l['unit_price']), 'unit_cost' => $decimal($l['unit_cost'] ?? null),
                'discount_ppm' => $ppm($l['discount'] ?? null), 'rate_class' => $l['rate_class'], 'choice' => $l['choice'],
            ], $data['lines'] ?? []),
        ];
    }

    /** Seals and mails as the person asked: recipients, copies, own words (GS-03). */
    public static function dispatchQuote(Request $request, Quote $quote, Quotes $quotes, CompanyDirectory $companies, User $user): void
    {
        $address = ['string', 'distinct:ignore_case', 'email:rfc', 'max:191'];
        $request->validate([
            'recipients' => ['sometimes', 'list', 'max:10'], 'recipients.*' => $address, 'cc' => ['sometimes', 'list', 'max:10'], 'cc.*' => $address, 'bcc' => ['sometimes', 'list', 'max:10'], 'bcc.*' => $address,
            // One line: a break in a subject would start a new mail header.
            'subject' => ['nullable', 'string', 'max:150', 'not_regex:/[\r\n]/'], 'message' => ['nullable', 'string', 'max:5000'], 'save_contacts' => ['sometimes', 'boolean'],
        ]);
        $of = fn (string $field): array => array_values(array_map(fn (string $a): string => mb_strtolower(trim($a)), array_filter($request->array($field), is_string(...))));
        [$to, $cc, $bcc] = [$of('recipients'), $of('cc'), $of('bcc')];
        if (count($to) + count($cc) + count($bcc) > 10) {
            throw ValidationException::withMessages(['recipients' => __('quotes:errors.too_many_recipients')]);
        }
        // The tenant's policy for external sharing (BL-061): before anything is counted or sealed, so the refusal is audited.
        app(ExternalSharing::class)->ensure([...$to, ...$cc, ...$bcc], 'quote', $user);
        // So a stolen session cannot use the company's mail server for long.
        $count = count($to) + count($cc) + count($bcc);
        $key = "quote-mail:{$user->tenant_id}:{$user->id}";
        $save = $request->boolean('save_contacts');
        abort_if($save && ! $user->can('crm.contacts.manage'), 403);
        $text = fn (string $field): ?string => $request->filled($field) ? $request->string($field)->trim()->toString() : null;

        app(PlanLimit::class)->ensureMails('recipients', $count);
        // Counted before it is checked, so parallel requests cannot all pass; given back when nothing is sent.
        if ($count > 0 && RateLimiter::increment($key, 86_400, $count) > self::MAILS_A_DAY) {
            RateLimiter::decrement($key, 86_400, $count);
            throw ValidationException::withMessages(['recipients' => __('quotes:errors.mails_a_day', ['count' => self::MAILS_A_DAY])]);
        }
        try {
            DB::transaction(function () use ($request, $quote, $quotes, $companies, $user, $to, $cc, $bcc, $save, $text): void {
                $seen = self::seen($request);
                // A draft is sealed only as the person saw it, as an invoice is issued. Held from here, so no draft begins in between.
                if ($seen === null && Quote::query()->whereKey($quote->id)->lockForUpdate()->firstOrFail()->latest()->isDraft()) {
                    throw ValidationException::withMessages(['seen' => __('validation.required', ['attribute' => 'seen'])]);
                }
                $quotes->send($quote, $to, $user, $seen, $cc, $bcc, $text('subject'), $text('message'));
                foreach ($save ? $to : [] as $address) {
                    $companies->rememberContact($quote->company_id, $address, $user);
                }
            });
        } catch (Throwable $e) {
            if ($count > 0) {
                RateLimiter::decrement($key, 86_400, $count);
            }
            throw $e;
        }
    }

    /** @return array{url: string, until: string} the link and its last day */
    public static function newLink(Request $request, Quote $quote, Quotes $quotes, User $user): array
    {
        $version = $quote->lastSent();
        if ($version === null || $version->shownStatus($quotes->today()) !== 'sent') {
            throw ValidationException::withMessages(['quote' => __('quotes:errors.not_open')]);
        }

        $made = SendQuote::link($version, $user, app(ExternalSharing::class)->recipientOfCopy($request, 'quote_copy', $user));

        return ['url' => $made['url'], 'until' => min($version->valid_until->toDateString(), $made['link']->expires_at->toDateString())];
    }

    public static function decision(Request $request, Quote $quote, Quotes $quotes, User $user): QuoteVersion
    {
        $request->validate([
            'decision' => ['required', Rule::in(['accept', 'decline'])], 'decided_on' => ['required', 'date_format:Y-m-d'], 'name' => ['nullable', 'string', 'max:191'], 'note' => ['nullable', 'string', 'max:500'],
            'positions' => ['sometimes', 'list', 'max:200'], 'positions.*' => ['integer', 'between:1,200', 'distinct'],
        ]);
        $accept = $request->string('decision')->toString() === 'accept';
        $sent = self::decidedVersion($request, $quote);
        $text = fn (string $key): ?string => $request->filled($key) ? $request->string($key)->toString() : null;

        return $quotes->decide($sent, $accept, $accept ? array_values(array_map(fn (mixed $p): int => is_numeric($p) ? (int) $p : 0, $request->array('positions'))) : [], $text('name'), $text('note'), $request->string('decided_on')->toString(), $user);
    }

    /** The version the customer has; refused when the person looked at another one (S-1946). */
    private static function decidedVersion(Request $request, Quote $quote): QuoteVersion
    {
        $request->validate(['version' => ['sometimes', 'integer']]);
        $sent = $quote->lastSent();

        return $sent !== null && (! $request->has('version') || $request->integer('version') === $sent->version) ? $sent : throw ValidationException::withMessages(['quote' => __('quotes:errors.not_open')]);
    }

    public static function newProject(Request $request, Quote $quote, Quotes $quotes, User $user): Quote
    {
        $request->validate(['name' => ['required', 'string', 'max:191'], 'start_date' => ['required', 'date_format:Y-m-d']]);

        return $quotes->toProject($quote, $request->string('name')->toString(), $request->string('start_date')->toString(), $user, $request->input('fields'));
    }

    /** The order confirmation of an accepted quote (S-1731), before it is made a marked preview. */
    public static function confirmationFile(Quote $quote, Quotes $quotes, QuotePdf $pdf, AuditLog $audit, User $user): HttpResponse
    {
        $made = OrderConfirmation::query()->where('quote_id', $quote->id)->first();
        $accepted = $made === null ? $quote->versions()->where('status', 'accepted')->first() : null;
        abort_if($made === null && $accepted === null, 404);
        $content = $made !== null ? $made->content() : $quotes->confirmationContent($quote, $accepted);
        $audit->record('quotes.downloaded', $quote, ['number' => $quote->number, 'confirmation' => $made?->number, 'as' => 'confirmation_pdf'], $user);

        return response($pdf->render($content, $made === null), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.Numbers::fileName($made === null ? $quote->number.'-confirmation' : $made->number).'.pdf"', 'Cache-Control' => 'no-store']);
    }

    public function confirm(Request $request, string $quote, Quotes $quotes): RedirectResponse
    {
        $quotes->confirm(Quote::query()->findOrFail($quote), $this->currentUser($request));

        return to_route('quotes.show', $quote);
    }

    public function confirmationPdf(Request $request, string $quote, Quotes $quotes, QuotePdf $pdf, AuditLog $audit): HttpResponse
    {
        return self::confirmationFile(Quote::query()->findOrFail($quote), $quotes, $pdf, $audit, $this->currentUser($request));
    }

    /** @return array<int, string> quantities by position as the form sends them */
    public static function quantities(Request $request): array
    {
        $request->validate(['quantities' => ['required', 'array', 'max:500'], 'quantities.*' => ['nullable', 'string', 'max:20']]);
        $quantities = [];
        foreach ($request->array('quantities') as $position => $quantity) {
            // Only line positions as they are: "01" or "1abc" would be read as line 1.
            if ((string) (int) $position !== (string) $position) {
                throw ValidationException::withMessages(['quantities' => __('quotes:errors.delivery_quantity')]);
            }
            $quantities[(int) $position] = is_string($quantity) ? $quantity : '';
        }

        return $quantities;
    }

    /** @return list<array{id: string, number: string, issued_on: string, cancelled: bool}> */
    public static function notesOf(Quote $quote): array
    {
        return array_values(DeliveryNote::query()->where('quote_id', $quote->id)->orderBy('number')->get(['id', 'tenant_id', 'number', 'issued_on', 'cancelled_at'])
            ->map(fn (DeliveryNote $n): array => ['id' => $n->id, 'number' => $n->number, 'issued_on' => $n->issued_on->toDateString(), 'cancelled' => $n->cancelled_at !== null])->all());
    }

    /** A delivery note of this quote only (S-1731). */
    public static function deliveryFile(Quote $quote, string $note, QuotePdf $pdf, AuditLog $audit, User $user): HttpResponse
    {
        $row = DeliveryNote::query()->where('quote_id', $quote->id)->findOrFail(strtolower($note));
        $audit->record('quotes.downloaded', $quote, ['number' => $quote->number, 'delivery' => $row->number, 'as' => 'delivery_pdf'], $user);

        return response($pdf->delivery($row->content(), $row->cancelled_at !== null), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.Numbers::fileName($row->number).'.pdf"', 'Cache-Control' => 'no-store']);
    }

    public function deliver(Request $request, string $quote, Deliveries $deliveries): RedirectResponse
    {
        $found = Quote::query()->findOrFail($quote);
        $deliveries->deliver($found, self::quantities($request), $this->currentUser($request));

        return to_route('quotes.show', $quote);
    }

    public function cancelDelivery(Request $request, string $quote, string $note, Deliveries $deliveries): RedirectResponse
    {
        $found = Quote::query()->findOrFail($quote);
        $row = DeliveryNote::query()->where('quote_id', $found->id)->findOrFail(strtolower($note));
        $deliveries->cancel($found, $row, self::reason($request), $this->currentUser($request));

        return to_route('quotes.show', $quote);
    }

    public static function reason(Request $request): string
    {
        $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $request->string('reason')->toString();
    }

    public function deliveryPdf(Request $request, string $quote, string $note, QuotePdf $pdf, AuditLog $audit): HttpResponse
    {
        return self::deliveryFile(Quote::query()->findOrFail($quote), $note, $pdf, $audit, $this->currentUser($request));
    }

    public static function pdfFile(Request $request, Quote $quote, Quotes $quotes, QuotePdf $pdf, AuditLog $audit, User $user): HttpResponse
    {
        $version = self::version($request, $quote);
        $content = $version->isDraft() ? $quotes->preview($quote, $version)['content'] : $version->content();
        abort_if($content === null, 404);
        $audit->record('quotes.downloaded', $quote, ['number' => $quote->number, 'version' => $version->version, 'as' => 'pdf'], $user);

        return self::file($pdf->render($content, $version->isDraft()), 'application/pdf', $quote, $version, 'pdf');
    }

    public static function wordFile(Request $request, Quote $quote, QuoteDoc $doc, AuditLog $audit, User $user): HttpResponse
    {
        $version = self::version($request, $quote);
        abort_if($version->isDraft(), 404);
        $audit->record('quotes.downloaded', $quote, ['number' => $quote->number, 'version' => $version->version, 'as' => 'docx'], $user);

        return self::file($doc->render($version), 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', $quote, $version, 'docx');
    }

    public static function costingFile(Request $request, Quote $quote, CostingSheet $sheet, AuditLog $audit, User $user): HttpResponse
    {
        $version = self::version($request, $quote);
        $audit->record('quotes.downloaded', $quote, ['number' => $quote->number, 'version' => $version->version, 'as' => 'xlsx'], $user);

        return self::file($sheet->render($quote, $version, app(TenantLanguages::class)->official(app()->getLocale())), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $quote, $version, 'xlsx');
    }

    public function readCosting(Request $request, string $quote, CostingReader $reader): RedirectResponse
    {
        $result = self::costingRead($request, Quote::query()->findOrFail($quote), $reader, $this->currentUser($request));
        if ($request->boolean('preview')) {
            Inertia::flash('costing', $result);
        } else {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('quotes:costing_read.done')]);
        }

        return to_route('quotes.show', $quote);
    }

    /**
     * A changed costing sheet (S-1849); shared by the web route and the API.
     *
     * @return CostingResult
     */
    public static function costingRead(Request $request, Quote $quote, CostingReader $reader, User $user): array
    {
        $request->validate(['file' => ['required', 'file', 'max:'.TableFile::MAX_KILOBYTES], 'preview' => ['sometimes', 'boolean'], 'take' => ['sometimes', 'array', 'max:201'], 'take.*' => ['string', Rule::in(['file', 'quote'])]]);
        $file = $request->file('file');
        $content = $file instanceof UploadedFile ? (string) $file->get() : '';
        $take = [];
        foreach ($request->array('take') as $key => $choice) {
            $take[(string) $key] = is_string($choice) ? $choice : '';
        }
        if ($request->boolean('preview')) {
            return $reader->check($quote, $content, $take, $user);
        }
        $request->validate(['seen' => ['required']]);

        return $reader->run($quote, $content, $take, $user, (string) self::seen($request));
    }

    /**
     * @param  array<array-key, Quote>  $quotes
     * @return list<array<string, mixed>>
     */
    public static function rows(array $quotes, CompanyDirectory $companies, string $today): array
    {
        $names = $companies->names(array_values(array_unique(array_map(fn (Quote $q): string => $q->company_id, $quotes))));

        return array_values(array_map(function (Quote $q) use ($names, $today): array {
            /** @var Collection<int, QuoteVersion> $versions */
            $versions = $q->versions;
            $latest = $versions->last();

            return [
                ...$q->only(['id', 'number', 'title', 'currency']), 'company' => $names[$q->company_id] ?? '', 'version' => $latest?->version,
                'status' => $latest?->shownStatus($today), 'valid_until' => $latest?->valid_until->toDateString(), 'net_minor' => $latest?->net_minor,
            ];
        }, $quotes));
    }

    /** @return array<string, mixed> a version with its figures; costs only for who may see them */
    public static function details(Quote $quote, QuoteVersion $version, Quotes $quotes, bool $costs): array
    {
        $preview = $version->isDraft() ? $quotes->preview($quote, $version) : null;
        $content = $preview === null ? $version->content() : $preview['content'];
        // Before the lines are read: what a colleague saves in between is refused, never sent unseen (S-1946).
        $seen = $quotes->seen($quote, $version, $content);
        $lines = $version->lines()->get();
        $counting = Quotes::counting($lines);
        $replaces = Quotes::replaces($lines);
        $sums = Quotes::sums($counting, $version->discount_ppm);
        $percent = fn (int $ppm): string => (string) BigDecimal::ofUnscaledValue($ppm, 4)->strippedOfTrailingZeros();

        return [
            'version' => $version->version, 'seen' => $seen, 'status' => $version->shownStatus($quotes->today()), 'valid_until' => $version->valid_until->toDateString(), 'intro' => $version->intro, 'closing' => $version->closing,
            'discount' => $percent($version->discount_ppm), 'subtotal_minor' => $sums['subtotal'], 'discount_minor' => $sums['discount'], 'net_minor' => $sums['net'],
            // With the lines the customer chose the tax is the matter of the invoice.
            'gross_minor' => $version->status === 'accepted' ? null : ($content['gross_minor'] ?? null),
            // Whom it goes out to, as the document says it.
            'buyer' => self::buyer($content['buyer'] ?? null),
            'decided_on' => $version->decided_on?->toDateString(), 'decided_name' => $version->decided_name, 'decision_note' => $version->decision_note, 'online' => self::online($version),
            'files' => self::filesOf($version),
            'problems' => array_map(fn (string $p): string => __("quotes:problem.{$p}"), $preview['problems'] ?? []),
            // A service after the change of the VAT status gets another tax than this quote shows (S-1787).
            'tax_changes' => $version->isDraft() && $quotes->taxChanges(),
            'lines' => array_values($lines->map(fn (QuoteLine $l): array => [
                ...$l->only(['id', 'position', 'kind', 'job_role_id', 'catalog_item_id', 'description', 'quantity', 'unit', 'unit_price', 'rate_class', 'choice', 'chosen', 'net_minor']),
                'discount' => $percent($l->discount_ppm), 'replaces' => $replaces[$l->position] ?? null,
                ...($costs ? ['unit_cost' => $l->unit_cost, 'cost_minor' => $l->cost_minor] : []),
            ])->all()),
            ...($costs ? ['cost_minor' => $sums['cost'], 'cost_missing' => $sums['cost_missing'], 'margin_minor' => $sums['net'] - $sums['cost']] : []),
        ];
    }

    /** @return array{name: string, address: string}|null */
    private static function buyer(mixed $buyer): ?array
    {
        if (! is_array($buyer) || ! is_string($buyer['name'] ?? null)) {
            return null;
        }
        $a = is_array($buyer['address'] ?? null) ? $buyer['address'] : [];
        $text = fn (string $key): string => is_string($a[$key] ?? null) ? $a[$key] : '';

        return ['name' => $buyer['name'], 'address' => implode(', ', array_filter([$text('line1'), $text('line2'), trim("{$text('postal_code')} {$text('city')}"), $text('region'), $text('country_code')]))];
    }

    /** @return array{recipient: string|null, name: string}|null whose link a decision came through: mailed to whom, or made by whom */
    private static function online(QuoteVersion $version): ?array
    {
        $link = $version->decided_link_id === null ? null : SharedLink::query()->find($version->decided_link_id);

        return $link === null ? null : [
            'recipient' => QuoteDelivery::query()->where('shared_link_id', $link->id)->first()?->recipient,
            'name' => User::query()->find($link->created_by)->name ?? '',
        ];
    }

    /** The version asked for ("version"), else the latest. */
    public static function version(Request $request, Quote $quote): QuoteVersion
    {
        $number = $request->query('version');

        return is_string($number) && preg_match('/^\d{1,4}\z/', $number) === 1
            ? QuoteVersion::query()->where('quote_id', $quote->id)->where('version', (int) $number)->firstOrFail()
            : $quote->latest();
    }

    private static function file(string $bytes, string $type, Quote $quote, QuoteVersion $version, string $extension): HttpResponse
    {
        return response($bytes, 200, ['Content-Type' => $type, 'Content-Disposition' => 'attachment; filename="'.Numbers::fileName($quote->number)."-v{$version->version}.{$extension}\"", 'Cache-Control' => 'private, no-store']);
    }
}
