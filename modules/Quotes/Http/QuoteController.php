<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Http;

use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Quotes\Domain\CostingSheet;
use Modules\Quotes\Domain\Quote;
use Modules\Quotes\Domain\QuoteDelivery;
use Modules\Quotes\Domain\QuoteDoc;
use Modules\Quotes\Domain\QuoteLine;
use Modules\Quotes\Domain\QuotePdf;
use Modules\Quotes\Domain\Quotes;
use Modules\Quotes\Domain\QuoteVersion;
use Modules\Quotes\Domain\SendQuote;
use Modules\Rates\Contracts\RoleRates;

/**
 * @phpstan-import-type QuoteData from Quotes
 */
class QuoteController extends Controller
{
    public function index(Request $request, Quotes $quotes, CompanyDirectory $companies): Response
    {
        $page = Quote::query()->with('versions')->orderByDesc('number')->paginate(50)->withQueryString();

        return Inertia::render('Quotes::Quotes', [
            'quotes' => ['data' => self::rows($page->items(), $companies, $quotes->today()), 'prev_page_url' => $page->previousPageUrl(), 'next_page_url' => $page->nextPageUrl()],
            'companies' => array_map(fn (array $c): array => ['value' => $c['id'], 'text' => $c['name']], $companies->choices()),
            'canCreate' => $this->currentUser($request)->can('quotes.create'),
        ]);
    }

    public function show(Request $request, string $quote, Quotes $quotes, CompanyDirectory $companies, ProjectDirectory $projects, RoleRates $rates): Response
    {
        $model = Quote::query()->findOrFail($quote);
        $user = $this->currentUser($request);
        $version = self::version($request, $model);
        $costs = $user->can('rates.view_cost');
        $today = $quotes->today();
        $project = $model->project_id === null ? null : ($projects->projects([$model->project_id])[$model->project_id] ?? null);

        return Inertia::render('Quotes::Quote', [
            'quote' => [
                ...$model->only(['id', 'number', 'title', 'currency']),
                'company' => $companies->names([$model->company_id])[$model->company_id] ?? '',
                'project' => $project === null ? null : ['id' => $project['id'], 'number' => $project['number'], 'name' => $project['name']],
                'versions' => $model->versions()->get()->map(fn (QuoteVersion $v): array => ['version' => $v->version, 'status' => $v->shownStatus($today)])->all(),
            ],
            'version' => self::details($model, $version, $quotes, $costs),
            'roles' => array_map(fn (array $r): array => [...$r, 'cost' => $costs ? $r['cost'] : null], $user->can('quotes.create') ? $rates->roles($model->currency, $today) : []),
            'recipients' => $user->can('quotes.send') ? $companies->contactAddresses($model->company_id) : [],
            'deliveries' => QuoteDelivery::query()->where('quote_version_id', $version->id)->orderByDesc('created_at')->limit(20)->get()->map(fn (QuoteDelivery $d): array => ['id' => $d->id, 'recipient' => $d->recipient, 'status' => $d->status, 'at' => $d->created_at?->toIso8601String()])->all(),
            'today' => $today,
            'link' => $request->session()->get('quote_link'),
            'can' => ['create' => $user->can('quotes.create'), 'send' => $user->can('quotes.send'), 'convert' => $user->can('quotes.convert') && $user->can('projects.create'), 'costs' => $costs],
        ]);
    }

    public function store(Request $request, Quotes $quotes): RedirectResponse
    {
        return to_route('quotes.show', self::newQuote($request, $quotes, $this->currentUser($request))->id);
    }

    public function update(Request $request, string $quote, Quotes $quotes): RedirectResponse
    {
        $user = $this->currentUser($request);
        $quotes->save(Quote::query()->findOrFail($quote), self::input($request), $user, $user->can('rates.view_cost'));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('quotes:toast.saved')]);

        return to_route('quotes.show', $quote);
    }

    public function discard(Request $request, string $quote, Quotes $quotes): RedirectResponse
    {
        $quotes->discard(Quote::query()->findOrFail($quote), $this->currentUser($request));

        return to_route('quotes.index');
    }

    public function send(Request $request, string $quote, Quotes $quotes, CompanyDirectory $companies): RedirectResponse
    {
        $model = Quote::query()->findOrFail($quote);
        $quotes->send($model, self::recipients($request, $model, $companies), $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('quotes:toast.sent')]);

        return to_route('quotes.show', $quote);
    }

    /** A link to hand over in another way; shown once. */
    public function link(Request $request, string $quote, Quotes $quotes): RedirectResponse
    {
        return to_route('quotes.show', $quote)->with('quote_link', self::newLink(Quote::query()->findOrFail($quote), $quotes, $this->currentUser($request)));
    }

    public function decide(Request $request, string $quote, Quotes $quotes): RedirectResponse
    {
        self::decision($request, Quote::query()->findOrFail($quote), $quotes, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('quotes:toast.saved')]);

        return to_route('quotes.show', $quote);
    }

    public function project(Request $request, string $quote, Quotes $quotes): RedirectResponse
    {
        return to_route('projects.show', self::newProject($request, Quote::query()->findOrFail($quote), $quotes, $this->currentUser($request))->project_id);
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

    public static function newQuote(Request $request, Quotes $quotes, User $user): Quote
    {
        $request->validate(['company_id' => ['required', 'ulid'], 'title' => ['required', 'string', 'max:191']]);

        return $quotes->create($request->string('company_id')->lower()->toString(), $request->string('title')->toString(), $user);
    }

    /** @return QuoteData */
    public static function input(Request $request): array
    {
        $number = 'regex:/^\d{1,10}([.,]\d{1,4})?\z/';
        $percent = ['nullable', 'string', 'regex:/^(100([.,]0{1,2})?|\d{1,2}([.,]\d{1,2})?)\z/'];
        /** @var array{title: string, valid_until: string, discount?: string|null, intro?: string|null, closing?: string|null, lines?: list<array{id?: string|null, kind: string, job_role_id?: string|null, description: string, quantity: string, unit: string, unit_price: string, unit_cost?: string|null, discount?: string|null, rate_class: string, choice: string}>} $data */
        $data = Validator::make($request->all(), [
            'title' => ['required', 'string', 'max:191'], 'valid_until' => ['required', 'date_format:Y-m-d'], 'discount' => $percent,
            'intro' => ['nullable', 'string', 'max:5000'], 'closing' => ['nullable', 'string', 'max:5000'],
            'lines' => ['present', 'list', 'max:200'], 'lines.*' => ['array:id,kind,job_role_id,description,quantity,unit,unit_price,unit_cost,discount,rate_class,choice'],
            'lines.*.id' => ['nullable', 'ulid'], 'lines.*.kind' => ['required', Rule::in(QuoteLine::KINDS)], 'lines.*.job_role_id' => ['nullable', 'ulid'],
            'lines.*.description' => ['required', 'string', 'max:500'], 'lines.*.quantity' => ['required', 'string', $number], 'lines.*.unit' => ['required', Rule::in(QuoteLine::UNITS)],
            'lines.*.unit_price' => ['required', 'string', $number], 'lines.*.unit_cost' => ['nullable', 'string', $number], 'lines.*.discount' => $percent,
            'lines.*.rate_class' => ['required', Rule::in(QuoteLine::RATE_CLASSES)], 'lines.*.choice' => ['required', Rule::in(QuoteLine::CHOICES)],
        ])->validate();
        $decimal = fn (?string $value): ?string => $value === null ? null : str_replace(',', '.', $value);
        $ppm = fn (?string $value): int => BigDecimal::of($decimal($value) ?? '0')->multipliedBy(10_000)->toInt();

        return [
            'title' => $data['title'], 'valid_until' => $data['valid_until'], 'discount_ppm' => $ppm($data['discount'] ?? null), 'intro' => $data['intro'] ?? null, 'closing' => $data['closing'] ?? null,
            'lines' => array_map(fn (array $l): array => [
                'id' => isset($l['id']) ? strtolower($l['id']) : null, 'kind' => $l['kind'], 'job_role_id' => isset($l['job_role_id']) ? strtolower($l['job_role_id']) : null, 'description' => $l['description'],
                'quantity' => (string) $decimal($l['quantity']), 'unit' => $l['unit'], 'unit_price' => (string) $decimal($l['unit_price']), 'unit_cost' => $decimal($l['unit_cost'] ?? null),
                'discount_ppm' => $ppm($l['discount'] ?? null), 'rate_class' => $l['rate_class'], 'choice' => $l['choice'],
            ], $data['lines'] ?? []),
        ];
    }

    /** @return list<string> only known contacts, so a quote never goes to a mistyped address */
    public static function recipients(Request $request, Quote $quote, CompanyDirectory $companies): array
    {
        $request->validate(['recipients' => ['sometimes', 'list', 'max:10'], 'recipients.*' => ['string', 'distinct', Rule::in($companies->contactAddresses($quote->company_id))]]);

        return array_values(array_filter($request->array('recipients'), is_string(...)));
    }

    public static function newLink(Quote $quote, Quotes $quotes, User $user): string
    {
        $version = $quote->latest();
        if ($version->shownStatus($quotes->today()) !== 'sent') {
            throw ValidationException::withMessages(['quote' => __('quotes:errors.not_open')]);
        }

        return SendQuote::link($version, $user);
    }

    public static function decision(Request $request, Quote $quote, Quotes $quotes, User $user): QuoteVersion
    {
        $request->validate([
            'decision' => ['required', Rule::in(['accept', 'decline'])], 'decided_on' => ['required', 'date_format:Y-m-d'], 'name' => ['nullable', 'string', 'max:191'], 'note' => ['nullable', 'string', 'max:500'],
            'positions' => ['sometimes', 'list', 'max:200'], 'positions.*' => ['integer', 'distinct'],
        ]);
        $accept = $request->string('decision')->toString() === 'accept';
        $sent = QuoteVersion::query()->where('quote_id', $quote->id)->where('status', '!=', 'draft')->orderByDesc('version')->first()
            ?? throw ValidationException::withMessages(['quote' => __('quotes:errors.not_open')]);
        $text = fn (string $key): ?string => $request->filled($key) ? $request->string($key)->toString() : null;

        return $quotes->decide($sent, $accept, $accept ? array_values(array_map(fn (mixed $p): int => is_numeric($p) ? (int) $p : 0, $request->array('positions'))) : [], $text('name'), $text('note'), $request->string('decided_on')->toString(), $user);
    }

    public static function newProject(Request $request, Quote $quote, Quotes $quotes, User $user): Quote
    {
        $request->validate(['name' => ['required', 'string', 'max:191'], 'start_date' => ['required', 'date_format:Y-m-d']]);

        return $quotes->toProject($quote, $request->string('name')->toString(), $request->string('start_date')->toString(), $user);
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

        return self::file($sheet->render($quote, $version, app()->getLocale()), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $quote, $version, 'xlsx');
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
        $lines = $version->lines()->get();
        $counting = $lines->filter(fn (QuoteLine $l): bool => $l->counts());
        $sums = Quotes::sums($counting, $version->discount_ppm);
        $preview = $version->isDraft() ? $quotes->preview($quote, $version) : null;
        $content = $preview === null ? $version->content() : $preview['content'];
        $percent = fn (int $ppm): string => (string) BigDecimal::ofUnscaledValue($ppm, 4)->strippedOfTrailingZeros();

        return [
            'version' => $version->version, 'status' => $version->shownStatus($quotes->today()), 'valid_until' => $version->valid_until->toDateString(), 'intro' => $version->intro, 'closing' => $version->closing,
            'discount' => $percent($version->discount_ppm), 'subtotal_minor' => $sums['subtotal'], 'discount_minor' => $sums['discount'], 'net_minor' => $sums['net'],
            // With the lines the customer chose the tax is the matter of the invoice.
            'gross_minor' => $version->status === 'accepted' ? null : ($content['gross_minor'] ?? null),
            'decided_on' => $version->decided_on?->toDateString(), 'decided_name' => $version->decided_name, 'decision_note' => $version->decision_note,
            'problems' => array_map(fn (string $p): string => __("quotes:problem.{$p}"), $preview['problems'] ?? []),
            'lines' => array_values($lines->map(fn (QuoteLine $l): array => [
                ...$l->only(['id', 'position', 'kind', 'job_role_id', 'description', 'quantity', 'unit', 'unit_price', 'rate_class', 'choice', 'chosen', 'net_minor']),
                'discount' => $percent($l->discount_ppm),
                ...($costs ? ['unit_cost' => $l->unit_cost, 'cost_minor' => $l->cost_minor] : []),
            ])->all()),
            ...($costs ? ['cost_minor' => $sums['cost'], 'cost_missing' => $sums['cost_missing'], 'margin_minor' => $sums['net'] - $sums['cost']] : []),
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
        return response($bytes, 200, ['Content-Type' => $type, 'Content-Disposition' => "attachment; filename=\"{$quote->number}-v{$version->version}.{$extension}\"", 'Cache-Control' => 'private, no-store']);
    }
}
