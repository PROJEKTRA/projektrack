<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Http;

use App\Audit\AuditLog;
use App\Auth\Confirmation;
use App\Authorization\Permissions;
use App\Documents\Numbers;
use App\Domain\Money\Amount;
use App\Domain\Tax\TaxCase;
use App\Domain\Tax\TaxEngine;
use App\Files\FileStore;
use App\Http\Controllers\Controller;
use App\I18n\Countries;
use App\I18n\TenantLanguages;
use App\Models\User;
use App\SavedViews\SavedViews;
use App\SecondLook\SecondLooks;
use App\SharedLinks\ExternalSharing;
use App\Support\Lists;
use App\Support\TextTable;
use App\Tenancy\PlanLimit;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Money\Currency;
use Brick\Money\Exception\MoneyException;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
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
use LogicException;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Invoices\Contracts\BillableQuotes;
use Modules\Invoices\Domain\Advances;
use Modules\Invoices\Domain\CatalogItem;
use Modules\Invoices\Domain\ContractPlans;
use Modules\Invoices\Domain\DocumentLooks;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceDelivery;
use Modules\Invoices\Domain\InvoiceDesign;
use Modules\Invoices\Domain\InvoiceDoc;
use Modules\Invoices\Domain\InvoiceFilter;
use Modules\Invoices\Domain\InvoiceLine;
use Modules\Invoices\Domain\InvoiceMails;
use Modules\Invoices\Domain\InvoicePayment;
use Modules\Invoices\Domain\InvoicePdf;
use Modules\Invoices\Domain\Invoices;
use Modules\Invoices\Domain\OfficialCheck;
use Modules\Invoices\Domain\Originals;
use Modules\Invoices\Domain\Seller;
use Modules\Invoices\Domain\SendInvoice;
use Modules\Invoices\Domain\TextBlock;
use Modules\Projects\Contracts\ProjectDirectory;

/**
 * @phpstan-import-type LineData from Invoices
 */
class InvoiceController extends Controller
{
    private const int EXPORT_LIMIT = 5000;

    /** 0 to 100 with up to two decimals. */
    private const array PERCENT = ['nullable', 'string', 'regex:/^(100([.,]0{1,2})?|\d{1,2}([.,]\d{1,2})?)\z/'];

    private const int MAILS_A_DAY = 200;

    /** The currencies a draft can be converted into. */
    private const array CURRENCIES = ['BAM', 'EUR', 'USD'];

    public function export(Request $request, CompanyDirectory $companies, TenantContext $tenant, AuditLog $audit): HttpResponse|RedirectResponse
    {
        try {
            return self::exportFile($request, $companies, $tenant, $audit, $this->currentUser($request));
        } catch (ValidationException $e) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $e->getMessage()]);

            return to_route('invoices.index', self::filters($request));
        }
    }

    /** The filtered list as a file; amounts in minor units, days as ISO dates. */
    public static function exportFile(Request $request, CompanyDirectory $companies, TenantContext $tenant, AuditLog $audit, User $user): HttpResponse
    {
        $request->validate(['format' => ['sometimes', Rule::in(TextTable::FORMATS)]]);
        $filters = self::filters($request);
        $format = $request->string('format')->toString() ?: 'csv';
        $invoices = self::filtered($filters, $companies, $tenant)->limit(self::EXPORT_LIMIT + 1)->get();
        if ($invoices->count() > self::EXPORT_LIMIT) {
            throw ValidationException::withMessages(['format' => __('core:list.too_many', ['count' => self::EXPORT_LIMIT])]);
        }
        $names = $companies->names(array_values(array_unique($invoices->map(fn (Invoice $i): string => $i->company_id)->all())));
        $today = CarbonImmutable::parse(now($tenant->current()->timezone)->toDateString(), 'UTC');
        // Which filters, never what was searched for: that can be a name.
        $audit->record('invoices.exported', null, ['format' => $format, 'count' => $invoices->count(), 'filters' => array_keys($filters)], $user);
        // Money goes to others: no language that nobody has read (S-1773).
        $locale = app(TenantLanguages::class)->official(app()->getLocale());
        $head = array_map(fn (string $column): string => __("invoices:field.{$column}", [], $locale), ['number', 'kind', 'company', 'status', 'issue_date', 'due_date', 'net', 'gross', 'open', 'currency']);

        return TextTable::response('invoices-'.$today->toDateString(), $format, $head, array_values($invoices->map(function (Invoice $i) use ($names, $today, $locale): array {
            $row = self::row($i, $today);
            $text = fn (mixed $value): string => is_scalar($value) ? (string) $value : '';

            return [
                $text($i->number), __("invoices:kind.{$i->kind}", [], $locale), $names[$i->company_id] ?? '', __('invoices:status.'.$text($row['status']), [], $locale), $text($row['issue_date']), $text($row['due_date']),
                $text($i->net_minor), $text($i->gross_minor), $text($row['open_minor']), $i->currency,
            ];
        })->all()));
    }

    /** @return array<string, string> the filters of the list that are set */
    public static function filters(Request $request): array
    {
        // The link "show=open" from before keeps working.
        if ($request->query('show') === 'open' && ! $request->filled('status')) {
            $request->merge(['status' => 'open']);
        }
        $request->validate(InvoiceFilter::rules());

        $set = [];
        foreach (array_keys(InvoiceFilter::rules()) as $name) {
            $value = trim($request->string($name)->toString());
            if ($value !== '') {
                $set[$name] = $value;
            }
        }

        return $set;
    }

    /**
     * @param  array<string, string>  $filters
     * @return Builder<Invoice>
     */
    public static function filtered(array $filters, CompanyDirectory $companies, TenantContext $tenant): Builder
    {
        return InvoiceFilter::apply(Invoice::query(), $filters, $companies, now($tenant->current()->timezone)->toDateString());
    }

    public function index(Request $request, CompanyDirectory $companies, ProjectDirectory $projects, TenantContext $tenant, BillableQuotes $quotes, Permissions $permissions): Response
    {
        $user = $this->currentUser($request);
        $filters = self::filters($request);
        $open = ($filters['status'] ?? '') === 'open';
        $page = self::filtered($filters, $companies, $tenant)->paginate(50)->withQueryString();
        $names = $companies->names(array_values(array_unique(array_map(fn (Invoice $i): string => $i->company_id, $page->items()))));
        $today = CarbonImmutable::parse(now($tenant->current()->timezone)->toDateString(), 'UTC');
        $month = now($tenant->current()->timezone)->startOfMonth();

        return Inertia::render('Invoices::Invoices', [
            'invoices' => ['data' => array_map(fn (Invoice $i): array => [...self::row($i, $today), 'company' => $names[$i->company_id] ?? ''], $page->items()), 'prev_page_url' => $page->previousPageUrl(), 'next_page_url' => $page->nextPageUrl()],
            'open' => $open,
            'counts' => InvoiceFilter::counts($filters, $companies, now($tenant->current()->timezone)->toDateString()),
            'filters' => (object) $filters,
            'saved' => app(SavedViews::class)->bar('invoices', $user, $request),
            'companies' => array_map(fn (array $c): array => ['value' => $c['id'], 'text' => $c['name']], $companies->choices()),
            // Only the dialog of a new invoice uses them: who may not create gets no list of projects.
            'projects' => $user->can('invoices.create') ? array_map(fn (array $p): array => ['value' => $p['id'], 'text' => "{$p['number']} {$p['name']}"], $projects->active()) : [],
            'from' => $month->copy()->subMonth()->toDateString(),
            'to' => $month->copy()->subDay()->toDateString(),
            'canCreate' => $user->can('invoices.create'),
            // The quick action of the dashboard opens the dialog at once (S-1742).
            'newDialog' => $request->boolean('new') && $user->can('invoices.create'),
            'canDesign' => $this->currentUser($request)->can('core.settings.manage'),
            // Whether a row offers to send its invoice (S-1742).
            'canSend' => $user->can('invoices.finalize'),
            // What else the dialog of a new invoice offers (S-1717, S-1718).
            'reportsUrl' => $user->can('invoices.create') && in_array('service_reports.view', $permissions->anywhere($user), true) ? route('service_reports.index', absolute: false) : null,
            'fromQuotes' => $quotes->offered($user),
            // Only where the rules for it are settled (S-1823).
            'downPayments' => $user->can('invoices.create') && app(Advances::class)->allowed(),
            'quotes' => Inertia::optional(fn (): array => $quotes->waiting($user)),
            'today' => now($tenant->current()->timezone)->toDateString(),
        ]);
    }

    public function show(Request $request, string $invoice, Invoices $invoices, CompanyDirectory $companies, TenantContext $tenant, Seller $seller, DocumentLooks $looks): Response
    {
        $i = Invoice::query()->findOrFail($invoice);
        $user = $this->currentUser($request);
        $preview = $i->isDraft() ? $invoices->preview($i) : null;
        $problems = $preview === null ? [] : $invoices->problems($i, $preview);
        $content = $i->isDraft() ? null : $i->content();
        $cancelled = Invoice::query()->where('cancels_id', $i->id)->first();
        $design = $i->isDraft() ? $seller->design() : [];
        // Why this draft keeps its currency (Invoices::currencyKept()); null while it can be changed.
        $kept = $i->isDraft() ? $invoices->currencyKept($i) : null;
        // A free draft keeps the currency it was made in; the page says when the client has another one by now (S-1705).
        // Not for a correction, whose supply was already invoiced, nor for who may not change the draft, nor where the
        // converted draft could not be issued: unless the draft has lines and surely no tax, only the currency the
        // seller owes its tax in is offered.
        $client = $i->isDraft() && in_array($kept, [null, 'currency_of_expenses'], true) && $i->replaces_id === null && $user->can('invoices.create') ? $companies->billing($i->company_id, now($tenant->current()->timezone)->toDateString())['currency'] ?? null : null;
        $untaxed = ($preview['totals'] ?? null)?->taxMinor === 0 && $i->lines()->exists();
        if ($client !== null && ! $untaxed && $client !== TaxEngine::taxCurrency($seller->data()['country'])) {
            $client = null;
        }
        $client = $client !== $i->currency && in_array($client, self::CURRENCIES, true) ? $client : null;
        // An agreed price is not suggested for a conversion (S-1830).
        $agreed = $i->isDraft() && $i->agreed();

        return Inertia::render('Invoices::Invoice', [
            'catalog' => $i->isDraft() && $request->user()?->can('invoices.create') ? CatalogItem::forDraft((string) $i->locale, $i->currency) : [],
            'textLocale' => (string) $i->locale,
            'textBlocks' => $i->isDraft() && $request->user()?->can('invoices.create') ? TextBlock::forDraft((string) $i->locale) : [],
            // The list asked for the mail dialog of an issued document (S-1742).
            // Looks with a name (S-1853): what this draft can choose.
            'look' => $i->isDraft() && $user->can('invoices.create') ? $looks->ofDraft($i->company_id, $i->document_look_id, route('invoices.looks.invoice', $i, absolute: false)) : null,
            'sendDialog' => $request->boolean('send') && ! $i->isDraft() && $user->can('invoices.finalize'),
            'invoice' => [
                ...self::row($i, CarbonImmutable::parse(now($tenant->current()->timezone)->toDateString(), 'UTC')),
                'company' => $companies->names([$i->company_id])[$i->company_id] ?? '',
                'service_from' => $i->service_from->toDateString(), 'service_to' => $i->service_to->toDateString(), 'fiscal_reference' => $i->fiscal_reference, 'po_number' => $i->po_number, 'contract_number' => $i->contract_number, 'ship_to' => $i->ship_to,
                'payment_days' => $i->isDraft() ? $i->payment_days : null,
                'client_payment_days' => $i->isDraft() ? ($companies->billing($i->company_id, $i->service_to->toDateString())['payment_days'] ?? 0) : null,
                'intro' => $i->isDraft() ? ($i->intro ?? $design['intro'] ?? '') : null, 'closing' => $i->isDraft() ? ($i->closing ?? $design['outro'] ?? '') : null,
                'internal_note' => $i->internal_note,
                'discount_ppm' => $i->isDraft() ? $i->discount_ppm : ($content['discount_ppm'] ?? 0),
                'discount_minor' => $i->isDraft() ? array_sum(array_column($preview['totals']->groups ?? [], 'discount_minor')) : ($content['discount_minor'] ?? 0),
                'lines' => $content['lines'] ?? $i->lines()->get()->map(fn (InvoiceLine $l): array => $l->only(['position', 'description', 'minutes', 'billed_minutes', 'quantity', 'unit', 'unit_price', 'rate_class', 'net_minor', 'expense_id', 'discount_ppm']))->all(),
                'groups' => $content['groups'] ?? $preview['totals']->groups ?? [],
                'net_minor' => $i->net_minor, 'tax_minor' => $preview['rest']['tax_minor'] ?? $preview['totals']->taxMinor ?? $i->tax_minor, 'gross_minor' => $i->isDraft() ? ($preview['rest']['gross_minor'] ?? $preview['totals']?->grossMinor()) : $i->gross_minor,
                // Down payments (S-1823): those a draft can take off, those an issued invoice did, and the whole before them.
                'advances' => self::advances($i, $content),
                'total' => $content['before_advances'] ?? (($preview['rest'] ?? null) === null ? null : ['groups' => $preview['totals']->groups ?? [], 'net_minor' => $preview['totals']?->netMinor, 'gross_minor' => $preview['totals']?->grossMinor()]),
                'taken_off_by' => $i->taken_off_by_id === null ? null : Invoice::query()->findOrFail($i->taken_off_by_id)->only(['id', 'number']),
                'problems' => self::problems($i, array_values(array_filter($problems, fn (array $p): bool => $p['stops'])), $user),
                'notices' => $content['notices'] ?? ($preview === null ? [] : $invoices->noticeTexts($preview)),
                'cancels' => $i->cancels_id === null ? null : Invoice::query()->findOrFail($i->cancels_id)->only(['id', 'number']),
                'credit_notes' => Invoice::query()->where('credits_id', $i->id)->orderBy('number')->get()->map(fn (Invoice $c): array => $c->only(['id', 'number']))->all(),
                'credits' => $i->credits_id === null ? null : Invoice::query()->findOrFail($i->credits_id)->only(['id', 'number']),
                'override_case' => $i->override_case,
                'seen' => $preview['seen'] ?? null,
                'warnings' => [
                    ...array_column(array_filter($problems, fn (array $p): bool => ! $p['stops']), 'text'),
                    ...array_map(fn (string $w): string => __("invoices:warning.{$w}"), array_values(array_filter($preview['warnings'] ?? [], fn (string $w): bool => ! str_starts_with($w, 'advance_')))),
                    ...($i->isDraft() ? array_map(fn (array $a): string => __("invoices:warning.{$a['warning']}", ['number' => $a['number'], 'by' => $a['by']]), app(Advances::class)->left($i)) : []),
                    // S-1830: expenses are why, so the page says it before somebody looks for the button.
                    ...($kept === 'currency_of_expenses' && $client !== null ? [__('invoices:currency_client', ['client' => $client, 'draft' => $i->currency]).' '.__('invoices:errors.currency_of_expenses')] : []),
                    // S-1829: which service has which rate is for the company and its adviser.
                    ...($i->isDraft() && $i->lines()->whereNotNull('minutes')->where('rate_class', '!=', 'standard')->exists() ? [__('invoices:warning.category_class')] : []),
                    // Hours of an agreed price are never on a draft from time (S-1920).
                    ...(($hours = $invoices->agreedTime($i)) === null ? [] : [__('invoices:warning.agreed_time', ['hours' => $hours])]),
                    ...(($held = $invoices->agreedHeld($i)) === null ? [] : [__('invoices:warning.agreed_time_held', ['hours' => $held])]),
                    // Time of a contract that is also billed by a recurring invoice (S-1722).
                    ...($i->isDraft() ? array_map(fn (string $number): string => __('invoices:warning.recurring_contract', ['number' => $number]), app(ContractPlans::class)->recurringIn($i)) : []),
                ],
                'cancelled_by' => $cancelled?->only(['id', 'number']),
                // S-1838: of a draft whether a service is set, of an issued invoice what it said.
                'official_check' => $i->isDraft() ? (! $user->can('invoices.create') || $invoices->formatOf($i) === 'pdf' ? null : (app(OfficialCheck::class)->on() ? 'on' : 'off')) : $i->official_check,
                'recurring' => $i->recurring_invoice_id !== null,
                'currency_kept' => $kept === null ? null : __($kept === 'currency_of_time' ? 'invoices:currency_project' : "invoices:errors.{$kept}"),
                'agreed' => $agreed,
                'bank_charges' => $i->isDraft() ? $i->bank_charges : ($content['bank_charges'] ?? null),
                'client_currency' => $kept === null && ! $agreed ? $client : null,
                'payments' => InvoicePayment::query()->where('invoice_id', $i->id)->orderBy('paid_on')->orderBy('created_at')->get()->map(fn (InvoicePayment $p): array => ['id' => $p->id, 'paid_on' => $p->paid_on->toDateString(), 'amount_minor' => $p->amount_minor, 'note' => $p->note])->all(),
            ],
            // Own fields (BL-068): of a draft as defined now, of an issued invoice as sealed.
            'fields' => $i->isDraft() ? InvoiceDesign::current()->fieldList() : [],
            'fieldValues' => (object) ($i->isDraft() ? ($i->custom_values ?? []) : []),
            'sealedFields' => $content['fields'] ?? [],
            'cases' => array_map(fn (TaxCase $c): string => $c->value, TaxEngine::choices($tenant->current()->country_code)),
            // Approved expenses that can go on this draft (S-0999).
            'expenses' => $i->isDraft() && $i->kind === 'invoice' && ! $i->advance && $user->can('invoices.create') ? $invoices->openExpenses($i) : [],
            'hasXml' => is_string($content['xml'] ?? null),
            'recipients' => $i->isDraft() ? [] : $companies->invoiceRecipients($i->company_id),
            'deliveries' => self::deliveries($i),
            'channel' => $i->isDraft() ? 'email' : $companies->invoiceChannel($i->company_id),
            'confirmed' => self::confirmed($request, $i->id) || ($i->isDraft() && $request->hasSession() && app(Confirmation::class)->mayRepeat($request->session(), 'invoices.finalize')),
            'today' => now($tenant->current()->timezone)->toDateString(),
            'currencies' => self::CURRENCIES,
            'country' => $tenant->current()->country_code,
            'looks' => self::looksOf($i, $invoices, $user),
            'can' => ['create' => $user->can('invoices.create'), 'finalize' => $user->can('invoices.finalize'), 'cancel' => $user->can('invoices.cancel'), 'override' => $user->can('invoices.tax_override'), 'pay' => $user->can('invoices.payments.record'), 'design' => $user->can('core.settings.manage')],
        ]);
    }

    /**
     * Each problem leads to where it is solved, for who may go there (S-1824).
     *
     * @param  list<array{code: string, field: string, text: string, stops: bool}>  $problems
     * @return list<array{text: string, url: string|null, edit: bool, field: string}>
     */
    private static function problems(Invoice $i, array $problems, User $user): array
    {
        return array_map(fn (array $p): array => ['text' => $p['text'], 'field' => $p['field'], 'edit' => str_starts_with($p['field'], 'draft.') && ($p['field'] !== 'draft.fiscal_reference' || $user->can('invoices.finalize')), 'url' => match (true) {
            str_starts_with($p['field'], 'seller.') && $user->can('core.settings.manage') => route('admin.settings.index', absolute: false).'#settings-invoices',
            str_starts_with($p['field'], 'buyer.') && $user->can('crm.view') => route('crm.companies.show', $i->company_id, absolute: false),
            default => null,
        }], $problems);
    }

    /**
     * @param  array<array-key, mixed>|null  $content  the sealed content of an issued document
     * @return list<array{id: string|null, number: string, date: string, net_minor: int, tax_minor: int, gross_minor: int, open_minor: int, taken: bool}>
     */
    public static function advances(Invoice $i, ?array $content): array
    {
        if ($i->isDraft()) {
            if ($i->advance || $i->kind !== 'invoice') {
                return [];
            }
            $taken = Invoice::query()->where('taken_off_by_id', $i->id)->pluck('id')->all();

            return array_map(function (array $a) use ($taken): array {
                unset($a['groups']);

                return [...$a, 'taken' => in_array($a['id'], $taken, true)];
            }, app(Advances::class)->offered($i));
        }
        $rows = array_values(array_filter(is_array($content['advances'] ?? null) ? $content['advances'] : [], is_array(...)));
        $ids = Invoice::query()->whereIn('number', array_column($rows, 'number'))->pluck('id', 'number');
        $int = fn (mixed $v): int => is_int($v) ? $v : 0;

        return array_map(function (array $a) use ($ids, $int): array {
            $number = is_string($a['number'] ?? null) ? $a['number'] : '';

            return ['id' => is_string($id = $ids->get($number)) ? $id : null, 'number' => $number, 'date' => is_string($a['date'] ?? null) ? $a['date'] : '',
                'net_minor' => $int($a['net_minor'] ?? null), 'tax_minor' => $int($a['tax_minor'] ?? null), 'gross_minor' => $int($a['gross_minor'] ?? null), 'open_minor' => 0, 'taken' => true];
        }, $rows);
    }

    /** @return list<array<string, string|bool|null>> the last 20 mails and every handover, which is a proof */
    private static function deliveries(Invoice $i): array
    {
        $of = fn (): Builder => InvoiceDelivery::query()->where('invoice_id', $i->id)->orderByDesc('created_at');
        $handovers = $of()->whereIn('kind', InvoiceDelivery::BY_HAND)->get();
        $names = User::query()->whereIn('id', $handovers->pluck('sent_by'))->pluck('name', 'id');

        return array_values($of()->whereNotIn('kind', InvoiceDelivery::BY_HAND)->limit(20)->get()->concat($handovers)->map(fn (InvoiceDelivery $d): array => [
            'id' => $d->id, 'recipient' => $d->recipient, 'kind' => $d->kind, 'status' => $d->status, 'at' => ($d->status === 'sent' ? $d->updated_at : $d->created_at)?->toIso8601String(),
            'on' => $d->delivered_on?->toDateString(), 'reference' => $d->reference, 'by' => is_string($name = $names->get($d->sent_by)) ? $name : null, 'cleared' => $d->cleared_at !== null,
        ])->all());
    }

    public function store(Request $request, Invoices $invoices, CompanyDirectory $companies): RedirectResponse
    {
        [$company, $from, $to, $lines] = self::draftInput($request, $companies);

        return to_route('invoices.show', $invoices->draft($company, $from, $to, $lines, $this->currentUser($request))->id);
    }

    /**
     * Shared by the web route and the API: an active customer of the tenant and the content of the draft.
     *
     * @return array{0: string, 1: string, 2: string, 3: list<LineData>} company id, service from, service to, lines
     */
    public static function draftInput(Request $request, CompanyDirectory $companies): array
    {
        $request->validate(['company_id' => ['required', 'ulid']]);
        abort_unless($companies->isActive($request->string('company_id')->toString()), 404);

        return [$request->string('company_id')->toString(), ...self::content($request)];
    }

    public function downPayment(Request $request, Invoices $invoices, CompanyDirectory $companies, ProjectDirectory $projects): RedirectResponse
    {
        return to_route('invoices.show', $invoices->downPayment(...[...self::downPaymentInput($request, $companies, $projects), $this->currentUser($request)])->id);
    }

    /**
     * Shared by the web route and the API: for a customer, or a project with its customer and currency, a percent
     * of a sum or an amount.
     *
     * @return array{0: string, 1: string|null, 2: string, 3: array<string, int>, 4: int|null, 5: int|null, 6: string}
     */
    public static function downPaymentInput(Request $request, CompanyDirectory $companies, ProjectDirectory $projects): array
    {
        $number = 'regex:/^\d{1,10}([.,]\d{1,2})?\z/';
        $request->validate([
            'company_id' => ['nullable', 'ulid', 'required_without:project_id'], 'project_id' => ['nullable', 'ulid', 'prohibits:company_id'],
            'amount' => ['nullable', 'string', $number, 'required_without:percent', 'prohibits:percent,base'],
            'percent' => [...self::PERCENT, 'required_with:base'], 'base' => ['nullable', 'string', $number, 'required_with:percent'],
            'rate_class' => ['nullable', Rule::in(TaxEngine::rateClasses(app(TenantContext::class)->current()->country_code))], 'reference' => ['nullable', 'string', 'max:120'],
        ]);
        $project = $request->filled('project_id') ? $projects->projects([$request->string('project_id')->toString()])[$request->string('project_id')->toString()] ?? abort(404) : null;
        $company = $project['company_id'] ?? $request->string('company_id')->toString();
        abort_unless($companies->isActive($company), 404);
        $currency = $project['currency'] ?? $companies->billing($company, now(app(TenantContext::class)->current()->timezone)->toDateString())['currency'] ?? abort(404);
        $class = $request->string('rate_class')->toString() ?: 'standard';
        [$percent, $amount] = self::shareInput($request, $currency);

        return [$company, $project['id'] ?? null, $currency, [$class => $amount ?? self::minor($request->string('base')->toString(), $currency)], $percent, $amount, $request->string('reference')->trim()->toString()];
    }

    /** @return array{0: int|null, 1: int|null} the percent in millionths or the amount in minor units */
    public static function shareInput(Request $request, string $currency): array
    {
        return $request->filled('percent') ? [self::ppm($request->string('percent')->toString()), null] : [null, self::minor($request->string('amount')->toString(), $currency)];
    }

    public function fromTime(Request $request, Invoices $invoices): RedirectResponse
    {
        [$project, $from, $to] = self::timeInput($request);

        return to_route('invoices.show', $invoices->draftFromTime($project, $from, $to, $this->currentUser($request))->id);
    }

    /** @return array{0: string, 1: string, 2: string} project id, period from, period to */
    public static function timeInput(Request $request): array
    {
        $request->validate(['project_id' => ['required', 'ulid'], 'period_from' => ['required', 'date_format:Y-m-d'], 'period_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:period_from']]);

        return [$request->string('project_id')->toString(), $request->string('period_from')->toString(), $request->string('period_to')->toString()];
    }

    /** The confirmed "Create invoice" of an approved service report (S-0961). */
    public function fromReport(Request $request, Invoices $invoices): RedirectResponse
    {
        [$report, $groupBy] = self::reportInput($request);

        return to_route('invoices.show', $invoices->draftFromReport($report, $groupBy, $this->currentUser($request))->id);
    }

    /** @return array{0: string, 1: string} report id and grouping, per work package unless chosen */
    public static function reportInput(Request $request): array
    {
        $request->validate(['report_id' => ['required', 'ulid'], 'group_by' => ['nullable', 'in:package,role']]);
        $groupBy = $request->string('group_by')->toString();

        return [$request->string('report_id')->toString(), $groupBy === '' ? 'package' : $groupBy];
    }

    public function update(Request $request, string $invoice, Invoices $invoices): RedirectResponse
    {
        self::saveEditor($request, Invoice::query()->findOrFail($invoice), $invoices, $this->currentUser($request));

        return to_route('invoices.show', $invoice);
    }

    /** All that the editor of a draft holds: saved by "Save", and by the preview, which takes it back. */
    public static function saveEditor(Request $request, Invoice $model, Invoices $invoices, User $actor): void
    {
        [$from, $to, $lines] = self::content($request);
        $texts = self::textsInput($request);
        $discount = $request->has('discount') ? self::discountInput($request) : null;
        $values = $request->has('values') ? self::fieldsInput($request) : null;
        $references = self::referencesInput($request);
        $advances = self::advancesInput($request);
        // The number of the fiscal receipt is for who may issue, as on its own route.
        $fiscal = null;
        if ($request->has('fiscal_reference')) {
            abort_unless($actor->can('invoices.finalize'), 403);
            $request->validate(['fiscal_reference' => ['nullable', 'string', 'max:120']]);
            $fiscal = $request->string('fiscal_reference')->toString();
            // An issued document asks again, as the route of its own does; a draft does not (S-1712).
            if (! $model->isDraft() && $fiscal !== (string) $model->fiscal_reference && ! self::confirmed($request, $model->id)) {
                throw ValidationException::withMessages(['fiscal_reference' => __('invoices:errors.fiscal_confirm')]);
            }
        }

        // The editor saves all of a draft in one go: all of it or none.
        DB::transaction(function () use ($invoices, $model, $from, $to, $lines, $texts, $discount, $references, $values, $fiscal, $advances, $actor): void {
            $invoices->change($model, $from, $to, $lines, $actor);
            if ($advances !== null) {
                $invoices->takeOff($model, $advances, $actor);
            }
            $invoices->setTexts($model, $texts[0], $texts[1], $actor);
            if ($discount !== null) {
                $invoices->setDiscount($model, $discount, $actor);
            }
            if ($references !== []) {
                $invoices->setReferences($model, $references, $actor);
            }
            if ($values !== null) {
                $invoices->setCustomValues($model, $values, $actor);
            }
            // New lines under a discount that is kept must not bring the draft below zero.
            $model->refresh();
            if ($fiscal !== null && $fiscal !== (string) $model->fiscal_reference) {
                $invoices->setFiscalReference($model, $fiscal, null, $actor);
                $model->refresh();
            }
            if ($model->discount_ppm > 0 && $model->net_minor < 0 && (int) $model->lines()->sum('net_minor') < 0) {
                throw ValidationException::withMessages(['discount' => __('invoices:errors.discount_negative')]);
            }
        }, 3);
    }

    /** Whether a confirmation given for this invoice is waiting: issuing and cancelling ask each time (S-1712). */
    private static function confirmed(Request $request, string $invoice): bool
    {
        return $request->hasSession() && app(Confirmation::class)->isFresh($request->session(), "invoices:{$invoice}");
    }

    /** @return list<string>|null the down payments a draft takes off; null when they were not sent and stay */
    public static function advancesInput(Request $request): ?array
    {
        $request->validate(['down_payments' => ['sometimes', 'present', 'list', 'max:100'], 'down_payments.*' => ['ulid']]);

        return $request->has('down_payments') ? array_values(array_filter($request->array('down_payments'), is_string(...))) : null;
    }

    public function discard(Request $request, string $invoice, Invoices $invoices): RedirectResponse
    {
        $invoices->discard(Invoice::query()->findOrFail($invoice), $this->currentUser($request));

        return to_route('invoices.index');
    }

    /** The checks of a draft as an e-invoice, also by the official rules where a service is set (S-1838). Shared with the API. */
    public function check(Request $request, string $invoice, Invoices $invoices): JsonResponse
    {
        $draft = Invoice::query()->findOrFail($invoice);
        abort_unless($draft->isDraft(), 404);
        // One at a time for a person: each may wait for the service.
        $one = Cache::lock("invoice-check:{$this->currentUser($request)->id}", 30);
        abort_unless($one->get() === true, 429, '', ['Retry-After' => '1']);
        try {
            return response()->json($invoices->check($draft));
        } finally {
            $one->release();
        }
    }

    /** Asks who it is (route) and comes back to the invoice. */
    public function confirm(string $invoice): RedirectResponse
    {
        return to_route('invoices.show', Invoice::query()->findOrFail($invoice)->id);
    }

    public function finalize(Request $request, string $invoice, Invoices $invoices): RedirectResponse
    {
        $seen = self::seenInput($request);
        $invoices->finalize(Invoice::query()->findOrFail($invoice), $this->currentUser($request), $seen);

        return to_route('invoices.show', $invoice);
    }

    /** Asks a second person for the yes to what would be done (S-1891). */
    public function askLook(Request $request, string $invoice, Invoices $invoices): RedirectResponse
    {
        self::askFor($request, Invoice::query()->findOrFail($invoice), $invoices, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:second_look.toast.asked')]);

        return to_route('invoices.show', $invoice);
    }

    /** Whoever may do it may ask for it. Shared with the API. */
    public static function askFor(Request $request, Invoice $invoice, Invoices $invoices, User $user): void
    {
        $request->validate(['action' => ['required', Rule::in(['finalize', 'cancel', 'credit'])]]);
        $action = $request->string('action')->toString();
        abort_unless($user->can($action === 'finalize' ? 'invoices.finalize' : 'invoices.cancel'), 403);
        $with = match ($action) {
            'finalize' => ['seen' => self::seenInput($request)],
            'cancel' => ['reason' => self::cancelReason($request, $invoice)],
            default => array_combine(['credits', 'reason'], array_slice(self::creditInput($request, $invoice->id), 1)),
        };
        $invoices->askLook($invoice, $action, $with, $user);
    }

    public function decideLook(Request $request, string $invoice, string $look, Invoices $invoices): RedirectResponse
    {
        self::answerLook($request, Invoice::query()->findOrFail($invoice), $look, $invoices, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:second_look.toast.decided')]);

        return to_route('invoices.show', $invoice);
    }

    public static function answerLook(Request $request, Invoice $invoice, string $look, Invoices $invoices, User $user): void
    {
        $request->validate(['approved' => ['required', 'boolean'], 'reason' => ['nullable', 'string', 'max:500']]);
        $invoices->decideLook($invoice, strtolower($look), $request->boolean('approved'), $request->filled('reason') ? $request->string('reason')->toString() : null, $user);
    }

    /** @return array{needed: bool, answers: list<array<string, mixed>>} the second look at a document (S-1891) */
    public static function looksOf(Invoice $invoice, Invoices $invoices, User $user): array
    {
        $looks = app(SecondLooks::class);
        $draft = $invoice->isDraft() && $looks->on('invoices');

        return ['needed' => $invoices->needsLook($invoice), 'answers' => $looks->history('invoices', $invoice, $user, $draft ? $invoices->authors($invoice) : [], $draft ? ['finalize' => $invoices->markOf($invoice)] : [])];
    }

    /** The hash of everything the person saw, not only the total (BL-035). */
    public static function seenInput(Request $request): string
    {
        $request->validate(['seen' => ['required', 'string', 'size:64']]);

        return $request->string('seen')->toString();
    }

    public function cancel(Request $request, string $invoice, Invoices $invoices): RedirectResponse
    {
        $model = Invoice::query()->findOrFail($invoice);

        return to_route('invoices.show', $invoices->cancel($model, $this->currentUser($request), self::cancelReason($request, $model))->id);
    }

    /** Taking a credit note back needs a reason of its own, as giving it did (BL-036). */
    public static function cancelReason(Request $request, Invoice $model): ?string
    {
        $request->validate(['reason' => [$model->kind === 'credit_note' ? 'required' : 'nullable', 'string', 'max:500']]);
        $reason = $request->input('reason');

        return is_string($reason) ? $reason : null;
    }

    /** A new draft with the lines of the invoice, without its time or report. */
    public function copy(Request $request, string $invoice, Invoices $invoices): RedirectResponse
    {
        return to_route('invoices.show', $invoices->copy(Invoice::query()->findOrFail($invoice), $this->currentUser($request))->id);
    }

    /** The cancellation of an issued invoice and a new draft with its lines, to the new draft. */
    public function correct(Request $request, string $invoice, Invoices $invoices): RedirectResponse
    {
        return to_route('invoices.show', $invoices->correct(Invoice::query()->findOrFail($invoice), $this->currentUser($request))->id);
    }

    /** Another currency for a draft, its unit prices converted at the rate of today. */
    public function currency(Request $request, string $invoice, Invoices $invoices): RedirectResponse
    {
        $model = Invoice::query()->findOrFail($invoice);
        $invoices->changeCurrency($model, self::currencyInput($request), $this->currentUser($request));

        return to_route('invoices.show', $invoice);
    }

    public function addExpenses(Request $request, string $invoice, Invoices $invoices): RedirectResponse
    {
        $model = Invoice::query()->findOrFail($invoice);
        [$ids, $class] = self::expensesInput($request);
        $invoices->addExpenses($model, $ids, $class, $this->currentUser($request));

        return to_route('invoices.show', $invoice);
    }

    public function removeExpense(Request $request, string $invoice, string $expense, Invoices $invoices): RedirectResponse
    {
        $invoices->removeExpense(Invoice::query()->findOrFail($invoice), $expense, $this->currentUser($request));

        return to_route('invoices.show', $invoice);
    }

    /** @return array{0: list<string>, 1: string} ids of expenses and the class of their tax rate */
    public static function expensesInput(Request $request): array
    {
        $request->validate(['ids' => ['required', 'list', 'min:1', 'max:200'], 'ids.*' => ['ulid', 'distinct'], 'rate_class' => ['sometimes', Rule::in(TaxEngine::rateClasses(app(TenantContext::class)->current()->country_code))]]);

        return [array_values(array_map(strtolower(...), array_filter($request->array('ids'), is_string(...)))), $request->string('rate_class', 'standard')->toString()];
    }

    /** Entered prices hold the tax: take it out (PRD-US-02). */
    public function taxOut(Request $request, string $invoice, Invoices $invoices): RedirectResponse
    {
        $invoices->taxOutOfPrices(Invoice::query()->findOrFail($invoice), $this->currentUser($request));

        return to_route('invoices.show', $invoice);
    }

    /** Purchase order and ship to of a draft (PRD-US-03). */
    public function references(Request $request, string $invoice, Invoices $invoices): RedirectResponse
    {
        $invoices->setReferences(Invoice::query()->findOrFail($invoice), self::referencesInput($request), $this->currentUser($request));

        return to_route('invoices.show', $invoice);
    }

    /** A discount on the whole draft (GS-08). */
    public function discount(Request $request, string $invoice, Invoices $invoices): RedirectResponse
    {
        $invoices->setDiscount(Invoice::query()->findOrFail($invoice), self::discountInput($request), $this->currentUser($request));

        return to_route('invoices.show', $invoice);
    }

    public static function discountInput(Request $request): int
    {
        $request->validate(['discount' => ['present', ...self::PERCENT]], ['discount.regex' => __('invoices:errors.discount')]);

        return self::ppm($request->string('discount')->toString());
    }

    /** A percentage as millionths. */
    private static function ppm(string $percent): int
    {
        return BigDecimal::of($percent === '' ? '0' : str_replace(',', '.', $percent))->multipliedBy(10_000)->toInt();
    }

    /** Opening and closing text of a draft (GS-07). */
    public function texts(Request $request, string $invoice, Invoices $invoices): RedirectResponse
    {
        [$intro, $closing] = self::textsInput($request);
        $invoices->setTexts(Invoice::query()->findOrFail($invoice), $intro, $closing, $this->currentUser($request));

        return to_route('invoices.show', $invoice);
    }

    /** The internal note, on a draft or an issued invoice (GS-07). */
    public function note(Request $request, string $invoice, Invoices $invoices): RedirectResponse
    {
        $invoices->setInternalNote(Invoice::query()->findOrFail($invoice), self::noteInput($request), $this->currentUser($request));

        return to_route('invoices.show', $invoice);
    }

    /** @return array{0: string|null, 1: string|null} intro, closing; null: not sent, so unchanged */
    public static function textsInput(Request $request): array
    {
        $request->validate(['intro' => ['nullable', 'string', 'max:5000'], 'closing' => ['nullable', 'string', 'max:5000']]);

        $text = fn (string $field): ?string => $request->has($field) ? $request->string($field)->toString() : null;

        return [$text('intro'), $text('closing')];
    }

    public static function noteInput(Request $request): string
    {
        $request->validate(['internal_note' => ['present', 'nullable', 'string', 'max:5000']]);

        return $request->string('internal_note')->toString();
    }

    /** The own fields of a draft (BL-068). */
    public function fields(Request $request, string $invoice, Invoices $invoices): RedirectResponse
    {
        $invoices->setCustomValues(Invoice::query()->findOrFail($invoice), self::fieldsInput($request), $this->currentUser($request));

        return to_route('invoices.show', $invoice);
    }

    /** @return array<string, string> field key => value, checked against the defined fields; empty ones left out */
    public static function fieldsInput(Request $request): array
    {
        $fields = InvoiceDesign::current()->fieldList();
        $rules = ['values' => ['present', 'array:'.implode(',', array_column($fields, 'key'))]];
        foreach ($fields as $field) {
            $rules['values.'.$field['key']] = ['nullable', 'string', ...match ($field['type']) {
                'number' => ['regex:'.InvoiceDesign::NUMBER],
                'date' => ['date_format:Y-m-d'],
                'select' => [Rule::in($field['options'])],
                default => ['max:200'],
            }];
        }
        // "array:" without a key would allow any key.
        if ($fields === []) {
            $rules = ['values' => ['present', 'array', 'max:0']];
        }
        $names = array_combine(array_map(fn (array $f): string => 'values.'.$f['key'], $fields), array_column($fields, 'label'));
        Validator::make($request->all(), $rules, [], $names)->validate();

        $values = [];
        foreach ($fields as $field) {
            $value = $request->input('values.'.$field['key']);
            if (is_string($value) && trim($value) !== '') {
                $values[$field['key']] = $field['type'] === 'number' ? str_replace(',', '.', $value) : trim($value);
            }
        }

        return $values;
    }

    /**
     * Only what is sent: a value that is left out stays as the draft has it, sent empty it is taken off.
     *
     * @return array{payment_days?: int|null, po_number?: string|null, contract_number?: string|null, ship_to?: array{line1: string, line2: string|null, postal_code: string|null, city: string, region: string|null, country_code: string}|null}
     */
    public static function referencesInput(Request $request): array
    {
        $request->validate([
            'payment_days' => ['nullable', 'integer', 'between:0,365'], 'bank_charges' => ['nullable', 'string', Rule::in(['payer', 'shared', 'payee'])], 'po_number' => ['nullable', 'string', 'max:60'], 'contract_number' => ['nullable', 'string', 'max:60'], 'ship_to' => ['nullable', 'array:line1,line2,postal_code,city,region,country_code', 'required_array_keys:line1,city,country_code'],
            'ship_to.line1' => ['required_with:ship_to', 'string', 'max:191'], 'ship_to.line2' => ['nullable', 'string', 'max:191'], 'ship_to.postal_code' => ['nullable', 'string', 'max:20'],
            'ship_to.city' => ['required_with:ship_to', 'string', 'max:120'], 'ship_to.region' => ['nullable', 'string', 'max:120'], 'ship_to.country_code' => ['required_with:ship_to', 'string', Rule::in(Countries::CODES)],
        ]);
        $text = fn (string $key): ?string => $request->filled($key) ? $request->string($key)->toString() : null;
        $changes = $request->has('po_number') ? ['po_number' => $text('po_number')] : [];
        if ($request->has('contract_number')) {
            $changes['contract_number'] = $text('contract_number');
        }
        if ($request->has('bank_charges')) {
            $changes['bank_charges'] = $text('bank_charges');
        }
        if ($request->has('payment_days')) {
            $changes['payment_days'] = $request->filled('payment_days') ? $request->integer('payment_days') : null;
        }
        if ($request->has('ship_to')) {
            $changes['ship_to'] = $request->input('ship_to') === null ? null : [
                'line1' => (string) $text('ship_to.line1'), 'line2' => $text('ship_to.line2'), 'postal_code' => $text('ship_to.postal_code'),
                'city' => (string) $text('ship_to.city'), 'region' => $text('ship_to.region'), 'country_code' => (string) $text('ship_to.country_code'),
            ];
        }

        return $changes;
    }

    public function currencyPreview(Request $request, string $invoice, Invoices $invoices): JsonResponse
    {
        return response()->json(self::conversion(Invoice::query()->findOrFail($invoice), self::currencyInput($request), $this->currentUser($request), $invoices));
    }

    /**
     * What another currency would do to a draft (S-1830): changed, read and taken back. The totals with tax are null
     * while the tax is not decided.
     *
     * @return array{currency: string, rate: array{from: string, to: string, rate: string, date: string}|null, restored: int, converted: int, agreed: bool, before: array{currency: string, net_minor: int, gross_minor: int|null}, after: array{currency: string, net_minor: int, gross_minor: int|null}}
     */
    public static function conversion(Invoice $i, string $currency, User $user, Invoices $invoices): array
    {
        abort_unless($i->isDraft(), 404);
        $sums = fn (): array => ['currency' => $i->currency, 'net_minor' => $i->net_minor, 'gross_minor' => $invoices->preview($i)['totals']?->grossMinor()];

        return app(AuditLog::class)->rehearse(function () use ($i, $currency, $user, $invoices, $sums): array {
            $before = $sums();
            $done = $invoices->changeCurrency($i, $currency, $user);
            $i->refresh();

            return ['currency' => $currency, ...$done, 'agreed' => $i->agreed(), 'before' => $before, 'after' => $sums()];
        });
    }

    public static function currencyInput(Request $request): string
    {
        $request->validate(['currency' => ['required', 'string', Rule::in(self::CURRENCIES)]]);

        return $request->string('currency')->toString();
    }

    /** Only cases of the country pack, only with a reason (ADR-0004 section 9). */
    public function taxCase(Request $request, string $invoice, Invoices $invoices): RedirectResponse
    {
        [$case, $reason] = self::taxCaseInput($request);
        $invoices->override(Invoice::query()->findOrFail($invoice), $case, $reason, $this->currentUser($request));

        return to_route('invoices.show', $invoice);
    }

    /** @return array{0: TaxCase|null, 1: string} the chosen case (none: the rules decide again) and the reason */
    public static function taxCaseInput(Request $request): array
    {
        $request->validate(['case' => ['nullable', Rule::enum(TaxCase::class)], 'reason' => ['required', 'string', 'min:20', 'max:500']]);

        return [$request->enum('case', TaxCase::class), $request->string('reason')->toString()];
    }

    public function credit(Request $request, string $invoice, Invoices $invoices): RedirectResponse
    {
        [$model, $credits, $reason] = self::creditInput($request, $invoice);

        return to_route('invoices.show', $invoices->credit($model, $credits, $reason, $this->currentUser($request))->id);
    }

    /** @return array{0: Invoice, 1: array<int, int>, 2: string} the invoice, line position => net minor units to give back, the reason */
    public static function creditInput(Request $request, string $invoice): array
    {
        $request->validate(['reason' => ['required', 'string', 'max:500'], 'lines' => ['required', 'array', 'max:200'], 'lines.*' => ['nullable', 'string', 'regex:/^\d{1,12}([.,]\d{1,3})?\z/']]);
        $model = Invoice::query()->findOrFail($invoice);
        $credits = [];
        foreach ($request->array('lines') as $position => $amount) {
            if (is_string($amount) && $amount !== '') {
                $credits[(int) $position] = self::minor($amount, $model->currency);
            }
        }

        return [$model, $credits, $request->string('reason')->toString()];
    }

    public function pay(Request $request, string $invoice, Invoices $invoices): RedirectResponse
    {
        [$model, $paidOn, $amount, $note] = self::paymentInput($request, $invoice);
        $invoices->pay($model, $paidOn, $amount, $note, $this->currentUser($request));

        return to_route('invoices.show', $invoice);
    }

    /** @return array{0: Invoice, 1: string, 2: int, 3: string|null} the invoice, the day paid, minor units, a note */
    public static function paymentInput(Request $request, string $invoice): array
    {
        $request->validate(['amount' => ['required', 'string', 'regex:/^-?\d{1,12}([.,]\d{1,3})?\z/'], 'paid_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before:2100-01-01'], 'note' => ['nullable', 'string', 'max:191']]);
        $model = Invoice::query()->findOrFail($invoice);
        $note = $request->input('note');

        return [$model, $request->string('paid_on')->toString(), self::minor($request->string('amount')->toString(), $model->currency), is_string($note) ? $note : null];
    }

    /** Mail the issued document to the contacts of the customer that receive invoices. */
    public function send(Request $request, string $invoice, AuditLog $audit, FileStore $files, Confirmation $confirmation): RedirectResponse
    {
        $found = Invoice::query()->findOrFail($invoice);
        // A new address was looked at; who sends there shows once more who they are (S-1845).
        if (self::newAddresses($request, $found, self::addresses($request), $this->currentUser($request)) !== [] && ($ask = $confirmation->demand($request)) !== null) {
            return $ask;
        }
        self::queueSending($request, $found, $audit, $files, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('invoices:send.queued')]);

        return to_route('invoices.show', $invoice);
    }

    public function retry(Request $request, string $invoice, string $delivery, AuditLog $audit, InvoiceMails $mails, Confirmation $confirmation): RedirectResponse
    {
        $found = Invoice::query()->findOrFail($invoice);
        $again = InvoiceDelivery::query()->where('invoice_id', $found->id)->findOrFail($delivery);
        // A mail from before the second look, or whose contact is gone, goes to somebody nobody knows (S-1845).
        if ($again->status === 'failed' && $mails->unknown($found->company_id, [$again->recipient]) !== [] && ($ask = $confirmation->demand($request)) !== null) {
            return $ask;
        }
        self::queueAgain($found, $delivery, $audit, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('invoices:send.queued')]);

        return to_route('invoices.show', $invoice);
    }

    /** Sends a failed mail again as it was; shared by the web route and the API. */
    public static function queueAgain(Invoice $i, string $delivery, AuditLog $audit, User $user): void
    {
        $asked = InvoiceDelivery::query()->where('invoice_id', $i->id)->findOrFail($delivery);
        // Without its own words and file it would be another mail (S-1845).
        abort_if($asked->status !== 'failed' || $asked->cleared_at !== null, 422);
        // Before the transaction, so the refusal stays in the audit log (BL-101).
        app(ExternalSharing::class)->ensure([$asked->recipient], 'invoice', $user);
        DB::transaction(function () use ($i, $delivery, $audit, $user): void {
            $failed = InvoiceDelivery::query()->where('invoice_id', $i->id)->lockForUpdate()->findOrFail($delivery);
            abort_if($failed->status !== 'failed' || $failed->cleared_at !== null, 422);
            self::countMails($user, 1);
            $failed->update(['status' => 'queued', 'sent_by' => $user->id]);
            SendInvoice::dispatch($i->tenant_id, $failed->id);
            $audit->record('invoices.sent', $i, ['number' => $i->number, 'recipients' => 1, 'retry' => true, 'delivery' => $failed->id], $user);
        });
    }

    public function handOver(Request $request, string $invoice, AuditLog $audit, TenantContext $tenant): RedirectResponse
    {
        self::recordHandover($request, Invoice::query()->findOrFail($invoice), $audit, $tenant, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('invoices:handover.saved')]);

        return to_route('invoices.show', $invoice);
    }

    /** A person put the document into the portal of the client or posted it (S-1803); shared by the web route and the API. */
    public static function recordHandover(Request $request, Invoice $i, AuditLog $audit, TenantContext $tenant, User $user): void
    {
        abort_if($i->isDraft(), 422);
        /** @var array{channel: string, delivered_on: string, reference?: string|null} $valid */
        $valid = $request->validate([
            'channel' => ['required', Rule::in(InvoiceDelivery::BY_HAND)],
            // Not before it was issued, and nothing that is still to come.
            'delivered_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$i->issue_date?->toDateString(), 'before_or_equal:'.now($tenant->current()->timezone)->toDateString()],
            'reference' => ['nullable', 'string', 'max:120'],
        ]);
        DB::transaction(function () use ($i, $valid, $audit, $user): void {
            $delivery = InvoiceDelivery::query()->create(['invoice_id' => $i->id, 'recipient' => '', 'kind' => $valid['channel'], 'status' => 'delivered', 'sent_by' => $user->id, 'delivered_on' => $valid['delivered_on'], 'reference' => $valid['reference'] ?? null]);
            $audit->record('invoices.handed_over', $i, ['number' => $i->number, 'channel' => $delivery->kind, 'delivered_on' => $valid['delivered_on'], 'reference' => $delivery->reference], $user);
        });
    }

    /** So a stolen session cannot use the company's mail server for long. */
    private static function countMails(User $user, int $count): void
    {
        app(PlanLimit::class)->ensureMails('recipients', $count);
        $key = "invoice-mail:{$user->tenant_id}:{$user->id}";
        // Counted before it is checked, so parallel requests cannot all pass.
        if (RateLimiter::increment($key, 86_400, $count) > self::MAILS_A_DAY) {
            RateLimiter::decrement($key, 86_400, $count);
            throw ValidationException::withMessages(['recipients' => __('invoices:send.too_many_today', ['count' => self::MAILS_A_DAY])]);
        }
    }

    /** @return list<array{kind: string, recipient: string}> each address once, in small letters */
    private static function addresses(Request $request): array
    {
        $address = ['string', 'distinct:ignore_case', 'email:rfc', 'max:191'];
        $request->validate([
            'recipients' => ['required', 'list', 'min:1', 'max:10'], 'recipients.*' => $address, 'cc' => ['sometimes', 'list', 'max:10'], 'cc.*' => $address, 'bcc' => ['sometimes', 'list', 'max:10'], 'bcc.*' => $address,
            // One line: a break in a subject would start a new mail header.
            'subject' => ['nullable', 'string', 'max:150', 'not_regex:/[\r\n]/'], 'message' => ['nullable', 'string', 'max:5000'], 'attachment' => ['nullable', 'file'],
        ]);
        $all = [];
        foreach (['to' => 'recipients', 'cc' => 'cc', 'bcc' => 'bcc'] as $kind => $field) {
            foreach (array_filter($request->array($field), is_string(...)) as $to) {
                $all[] = ['kind' => $kind, 'recipient' => mb_strtolower(trim($to))];
            }
        }
        // The first kind wins: to, then cc, then bcc.
        $all = array_values(array_reverse(array_column(array_reverse($all), null, 'recipient')));
        if (count($all) > 10) {
            throw ValidationException::withMessages(['recipients' => __('invoices:send.too_many')]);
        }

        return $all;
    }

    /**
     * Addresses that are new for the customer; refused unless the sender named them (S-1845).
     *
     * @param  list<array{kind: string, recipient: string}>  $all
     * @return list<string>
     */
    private static function newAddresses(Request $request, Invoice $i, array $all, User $user): array
    {
        abort_if($i->isDraft(), 422);
        // First, so nobody confirms an address that is refused anyway; outside a transaction, so the refusal stays in the audit log (BL-101).
        app(ExternalSharing::class)->ensure(array_column($all, 'recipient'), 'invoice', $user);
        $request->validate(['confirmed_recipients' => ['nullable', 'list', 'max:30'], 'confirmed_recipients.*' => ['string', 'max:191']]);
        $mails = app(InvoiceMails::class);
        $new = $mails->unknown($i->company_id, array_column($all, 'recipient'));
        $mails->ensureConfirmed($new, Lists::strings($request->array('confirmed_recipients')));

        return $new;
    }

    /**
     * Shared by the web route and the API: one queued delivery per address, audited.
     *
     * @return int the number of addresses
     */
    public static function queueSending(Request $request, Invoice $i, AuditLog $audit, FileStore $files, User $user): int
    {
        abort_if($i->isDraft(), 422);
        $all = self::addresses($request);
        $new = self::newAddresses($request, $i, $all, $user);
        $text = fn (string $field): ?string => $request->filled($field) ? $request->string($field)->trim()->toString() : null;
        $upload = $request->file('attachment');

        DB::transaction(function () use ($i, $all, $new, $text, $upload, $files, $user, $audit): void {
            self::countMails($user, count($all));
            $file = $upload instanceof UploadedFile ? $files->store($upload, 'mail_attachments', $user, 'attachment') : null;
            $ids = [];
            foreach ($all as $one) {
                $delivery = InvoiceDelivery::query()->create([...$one, 'invoice_id' => $i->id, 'status' => 'queued', 'sent_by' => $user->id, 'subject' => $text('subject'), 'message' => $text('message'), 'attachment_file_id' => $file?->id]);
                SendInvoice::dispatch($i->tenant_id, $delivery->id);
                $ids[] = $delivery->id;
            }
            $audit->record('invoices.sent', $i, ['number' => $i->number, 'recipients' => count($all), ...($new === [] ? [] : ['new_recipients' => count($new)]), 'attachment' => $file !== null, 'deliveries' => $ids], $user);
        });

        return count($all);
    }

    public function fiscal(Request $request, string $invoice, Invoices $invoices): RedirectResponse
    {
        [$reference, $reason] = self::fiscalInput($request);
        $invoices->setFiscalReference(Invoice::query()->findOrFail($invoice), $reference, $reason, $this->currentUser($request));

        return to_route('invoices.show', $invoice);
    }

    /** The number on a draft, without the password that the route of an issued document asks for (S-1712). */
    public function draftFiscal(Request $request, string $invoice, Invoices $invoices): RedirectResponse
    {
        $found = Invoice::query()->findOrFail($invoice);
        [$reference] = self::fiscalInput($request);
        $invoices->setFiscalReference($found, $reference, null, $this->currentUser($request), draftOnly: true);

        return to_route('invoices.show', $invoice);
    }

    /** @return array{0: string, 1: string|null} the fiscal reference and a reason */
    public static function fiscalInput(Request $request): array
    {
        $request->validate(['fiscal_reference' => ['present', 'nullable', 'string', 'max:120'], 'reason' => ['nullable', 'string', 'max:500']]);
        $reason = $request->input('reason');

        return [$request->string('fiscal_reference')->toString(), is_string($reason) ? $reason : null];
    }

    /** Only issued documents have a PDF: a draft must not look like an invoice. */
    /** A sample of the chosen design, nothing stored (BL-071). */
    public function sample(Request $request, InvoicePdf $pdf): HttpResponse
    {
        // The design screen previews choices not saved yet; only known values are used.
        $preview = $this->currentUser($request)->can('core.settings.manage') ? $request->all() : [];

        return response($pdf->sample(app()->getLocale(), $preview), 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="sample.pdf"', 'Cache-Control' => 'private, no-store',
        ]);
    }

    /** The sample with choices not saved yet, posted by the design page while they change (S-1704). */
    public function liveSample(Request $request, InvoicePdf $pdf): HttpResponse
    {
        // One at a time for a person, together with the preview of a draft.
        $one = Cache::lock("invoice-preview:{$this->currentUser($request)->id}", 30);
        abort_unless($one->get() === true, 429, '', ['Retry-After' => '1']);
        try {
            return $this->sample($request, $pdf);
        } finally {
            $one->release();
        }
    }

    public function pdf(Request $request, string $invoice, Originals $originals, AuditLog $audit): HttpResponse
    {
        return self::pdfFile(Invoice::query()->findOrFail($invoice), $this->currentUser($request), $originals, $audit);
    }

    /** Shared by the web route and the API: drafts have no document, every download is audited. */
    public static function pdfFile(Invoice $i, User $user, Originals $originals, AuditLog $audit): HttpResponse
    {
        abort_if($i->isDraft(), 404);

        // The file as issued, never rendered anew (S-0972).
        $file = $originals->pdf($i, $user);
        $audit->record('invoices.downloaded', $i, ['number' => $i->number], $user);

        return response($file, 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.Numbers::fileName((string) $i->number).'.pdf"', 'Cache-Control' => 'private, no-store',
        ]);
    }

    /** A draft as a PDF under a "Draft" mark, to look at before issuing; stored nowhere, no number used. */
    public function draftPreview(Request $request, string $invoice, Invoices $invoices, InvoicePdf $pdf): HttpResponse
    {
        return self::draftFile(Invoice::query()->findOrFail($invoice), $invoices, $pdf);
    }

    /** Shared by the web route and the API. */
    public static function draftFile(Invoice $i, Invoices $invoices, InvoicePdf $pdf): HttpResponse
    {
        abort_unless($i->isDraft() && $i->kind === 'invoice', 404);
        try {
            $content = $invoices->draftContent($i);
        } catch (ValidationException $e) {
            abort(422, $e->getMessage());
        }

        return self::markedPdf($i, $content, $pdf);
    }

    /** The draft as the editor has it, as it would print: nothing of it is saved (S-1703). */
    public function livePreview(Request $request, string $invoice, Invoices $invoices, InvoicePdf $pdf): HttpResponse
    {
        return self::liveFile($request, Invoice::query()->findOrFail($invoice), $this->currentUser($request), $invoices, $pdf);
    }

    /** Shared by the web route and the API. */
    public static function liveFile(Request $request, Invoice $i, User $user, Invoices $invoices, InvoicePdf $pdf): HttpResponse
    {
        abort_unless($i->isDraft() && $i->kind === 'invoice', 404);
        // One at a time for a person, so typing in large drafts cannot take all the workers.
        $one = Cache::lock("invoice-preview:{$user->id}", 30);
        abort_unless($one->get() === true, 429, '', ['Retry-After' => '1']);
        try {
            // Saved as "Save" would, read, and always taken back: nothing is stored or recorded,
            // and whatever waits for the commit never happens.
            $content = app(AuditLog::class)->rehearse(function () use ($request, $i, $invoices, $user): array {
                self::saveEditor($request, $i, $invoices, $user);

                return $invoices->draftContent($i);
            });

            // Rendered after the rollback, so no row stays locked for as long as that takes.
            return self::markedPdf($i, $content, $pdf);
        } finally {
            $one->release();
        }
    }

    /** What the lines typed in the editor add up to: nothing of it is saved (S-1800). */
    public function liveTotals(Request $request, string $invoice, Invoices $invoices): JsonResponse
    {
        return response()->json(self::liveSums($request, Invoice::query()->findOrFail($invoice), $this->currentUser($request), $invoices));
    }

    /**
     * Shared by the web route and the API. Without a decision on the tax there is neither tax nor total, only why.
     *
     * @return array{line_nets: list<int>, discount_minor: int, net_minor: int, groups: list<array<string, mixed>>, tax_minor: int|null, gross_minor: int|null, to_pay_minor: int|null, undecided: list<string>}
     */
    public static function liveSums(Request $request, Invoice $i, User $user, Invoices $invoices): array
    {
        abort_unless($i->isDraft() && $i->kind === 'invoice', 404);
        // One at a time for a person, beside the preview of the page, which takes longer.
        $one = Cache::lock("invoice-totals:{$user->id}", 30);
        abort_unless($one->get() === true, 429, '', ['Retry-After' => '1']);
        try {
            // Saved as "Save" would, read, and always taken back, so it is the total a save brings.
            return app(AuditLog::class)->rehearse(function () use ($request, $i, $invoices, $user): array {
                self::saveEditor($request, $i, $invoices, $user);
                $preview = $invoices->preview($i->refresh());
                $lines = $i->lines()->orderBy('position')->get();
                // No single tax fits a period in which the VAT status changes, so none is shown.
                $totals = in_array('vat_status_split', $preview['problems'], true) ? null : $preview['totals'];
                $why = array_filter($preview['problems'], fn (string $p): bool => in_array($p, ['customer_tax', 'vat_status_split', 'vat_status_early'], true) || str_starts_with($p, 'tax_'));

                return [
                    'line_nets' => array_values($lines->whereNull('minutes')->whereNull('expense_id')->map(fn (InvoiceLine $l): int => $l->net_minor)->all()),
                    'discount_minor' => $less = Amount::share($sum = array_sum($lines->map(fn (InvoiceLine $l): int => $l->net_minor)->all()), $i->discount_ppm), 'net_minor' => $sum - $less,
                    'groups' => $totals->groups ?? [], 'tax_minor' => $totals?->taxMinor, 'gross_minor' => $totals?->grossMinor(),
                    // What the down payments leave of it (S-1823).
                    'to_pay_minor' => $totals === null ? null : $preview['rest']['gross_minor'] ?? $totals->grossMinor(),
                    'undecided' => array_map(fn (string $p): string => __("invoices:problem.{$p}"), array_values($why)),
                ];
            });
        } finally {
            $one->release();
        }
    }

    /** @param array<array-key, mixed> $content */
    private static function markedPdf(Invoice $i, array $content, InvoicePdf $pdf): HttpResponse
    {
        // The number of a draft is the word "Draft", which is also the mark across the page.
        $mark = is_string($content['number'] ?? null) ? $content['number'] : 'Draft';
        // In the language of the content, as the issued document will be; only on a copy.
        $shown = clone $i;
        $shown->setAttribute('locale', is_string($content['locale'] ?? null) ? $content['locale'] : $i->locale);

        return response($pdf->render($shown, $content, $mark), 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="draft.pdf"', 'Cache-Control' => 'private, no-store',
        ]);
    }

    public function xml(Request $request, string $invoice, Originals $originals, AuditLog $audit): HttpResponse
    {
        return self::xmlFile(Invoice::query()->findOrFail($invoice), $this->currentUser($request), $originals, $audit);
    }

    /** Shared by the web route and the API: the archived file, checked against its hash. */
    public static function xmlFile(Invoice $i, User $user, Originals $originals, AuditLog $audit): HttpResponse
    {
        $xml = $i->isDraft() ? null : $originals->xml($i, $user);
        abort_unless(is_string($xml), 404);
        $audit->record('invoices.downloaded', $i, ['number' => $i->number, 'as' => 'xml'], $user);

        return response($xml, 200, ['Content-Type' => 'application/xml', 'Content-Disposition' => 'attachment; filename="'.Numbers::fileName((string) $i->number).'.xml"', 'Cache-Control' => 'private, no-store']);
    }

    /** The issued document as a Word file, from its sealed content (BL-031). */
    public function docx(Request $request, string $invoice, InvoiceDoc $doc, AuditLog $audit): HttpResponse
    {
        return self::wordFile(Invoice::query()->findOrFail($invoice), $this->currentUser($request), $doc, $audit);
    }

    /** Shared by the web route and the API: drafts have no document, every download is audited. */
    public static function wordFile(Invoice $i, User $user, InvoiceDoc $doc, AuditLog $audit): HttpResponse
    {
        abort_if($i->isDraft(), 404);
        try {
            $file = $doc->render($i);
        } catch (LogicException) {
            // The sealed content does not match its hash: refused, and the nightly check reports it.
            abort(409);
        }
        $audit->record('invoices.downloaded', $i, ['number' => $i->number, 'as' => 'docx'], $user);

        return response($file, 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'Content-Disposition' => 'attachment; filename="'.Numbers::fileName((string) $i->number).'.docx"', 'Cache-Control' => 'private, no-store']);
    }

    /** @return array<string, mixed> the row of the list, shared with the API */
    public static function row(Invoice $i, CarbonImmutable $today): array
    {
        $open = $i->openMinor();
        $due = $i->due_date === null ? null : CarbonImmutable::parse($i->due_date->toDateString(), 'UTC');

        return [
            ...$i->only(['id', 'kind', 'number', 'currency', 'net_minor', 'gross_minor', 'paid_minor', 'advance']),
            'status' => match (true) {
                $i->status !== 'finalized' || $i->kind !== 'invoice' => $i->status,
                // Given back in full by credit notes and nothing paid (BL-036); money owed back is not hidden behind it.
                $i->gross_minor !== 0 && $i->gross_minor + $i->credited_minor === 0 && $open === 0 => 'credited',
                $open <= 0 => 'paid',
                $i->paid_minor > 0 => 'partially_paid',
                default => 'open',
            },
            'open_minor' => $open,
            'issue_date' => $i->issue_date?->toDateString(),
            'due_date' => $due?->toDateString(),
            'overdue_days' => $open > 0 && $due !== null && $due < $today ? (int) $due->diffInDays($today) : 0,
        ];
    }

    private static function minor(string $amount, string $currency): int
    {
        try {
            return Money::of(str_replace(',', '.', $amount), Currency::of($currency))->getMinorAmount()->toInt();
        } catch (MoneyException|MathException) {
            throw ValidationException::withMessages(['amount' => __('invoices:errors.amount')]);
        }
    }

    /** @return array{0: string, 1: string, 2: list<LineData>} shared with the API */
    public static function content(Request $request): array
    {
        /** @var array{service_from: string, service_to: string} $data */
        $data = Validator::make($request->all(), [
            'service_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01'], 'service_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:service_from', 'before:2100-01-01'],
        ])->validate();

        return [$data['service_from'], $data['service_to'], self::lines($request, true)];
    }

    /**
     * @param  bool  $discounts  whether a line may carry a discount; a recurring plan has none
     * @return list<LineData> also for recurring invoices
     */
    public static function lines(Request $request, bool $discounts = false): array
    {
        $number = 'regex:/^-?\d{1,10}([.,]\d{1,4})?\z/';
        /** @var array{lines?: list<array{description: string, quantity: string, unit: string, unit_price: string, rate_class: string, discount?: string|null}>} $data */
        $data = Validator::make($request->all(), [
            'lines' => ['sometimes', 'list', 'max:200'], 'lines.*' => [$discounts ? 'array:description,quantity,unit,unit_price,rate_class,discount' : 'array:description,quantity,unit,unit_price,rate_class'],
            'lines.*.discount' => self::PERCENT,
            'lines.*.description' => ['required', 'string', 'max:500'], 'lines.*.quantity' => ['required', 'string', $number], 'lines.*.unit' => ['required', Rule::in(['piece', 'hour', 'day', 'flat'])],
            'lines.*.unit_price' => ['required', 'string', $number], 'lines.*.rate_class' => ['required', Rule::in(TaxEngine::rateClasses(app(TenantContext::class)->current()->country_code))],
        ])->validate();

        return array_map(function (array $l): array {
            $discount = $l['discount'] ?? null;
            unset($l['discount']);

            return [...$l, 'quantity' => str_replace(',', '.', $l['quantity']), 'unit_price' => str_replace(',', '.', $l['unit_price']), ...($discount === null ? [] : ['discount_ppm' => self::ppm($discount)])];
        }, $data['lines'] ?? []);
    }
}
