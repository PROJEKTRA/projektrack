<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Http;

use App\Audit\AuditLog;
use App\Domain\Money\Amount;
use App\Files\FileStore;
use App\Http\Controllers\Controller;
use App\I18n\Countries;
use App\Models\ApiToken;
use App\Models\StoredFile;
use App\Models\User;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\EinvoiceInbound\Domain\IncomingAllocation;
use Modules\EinvoiceInbound\Domain\IncomingInvoice;
use Modules\EinvoiceInbound\Domain\IncomingInvoices;
use Modules\EinvoiceInbound\Domain\Mailboxes;
use Modules\EinvoiceInbound\Domain\PaidInvoices;
use Modules\EinvoiceInbound\Domain\SameBill;
use Modules\EinvoiceInbound\Domain\SameCosts;
use Modules\Projects\Contracts\ProjectDirectory;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @phpstan-import-type Share from IncomingInvoices
 */
class IncomingInvoiceController extends Controller
{
    private const int LIMIT = 300;

    public function index(Request $request, Mailboxes $mailboxes, TenantContext $tenant, PaidInvoices $paid): Response
    {
        // Chosen here and not in the page, so that also old ones beyond the newest are found.
        $open = $request->boolean('open');

        return Inertia::render('EinvoiceInbound::IncomingInvoices', [
            'invoices' => self::rows($open),
            'open' => $open,
            'canPay' => $paid->writable($this->currentUser($request)),
            'today' => now($tenant->current()->timezone)->toDateString(),
            'canReceive' => $this->currentUser($request)->can('einvoice_inbound.receive'),
            'currency' => $tenant->current()->base_currency,
            'canManageMailbox' => $this->currentUser($request)->can('einvoice_inbound.mailbox.manage'),
            // Seen by everybody who waits for invoices, not only by who set it up.
            'mailboxFails' => $mailboxes->current()?->error !== null,
        ]);
    }

    public function store(Request $request, IncomingInvoices $invoices): RedirectResponse
    {
        $invoice = self::take($request, $invoices, $this->currentUser($request));

        return to_route('einvoice_inbound.show', $invoice->id);
    }

    public function enter(Request $request, IncomingInvoices $invoices): RedirectResponse
    {
        $invoice = self::typed($request, $invoices, $this->currentUser($request));

        return to_route('einvoice_inbound.show', $invoice->id);
    }

    public function show(Request $request, string $invoice, IncomingInvoices $invoices, CompanyDirectory $companies, ProjectDirectory $projects, TenantContext $tenant, PaidInvoices $paid): Response
    {
        $model = IncomingInvoice::query()->findOrFail($invoice);
        $can = $this->currentUser($request)->can('einvoice_inbound.assign');
        $active = $projects->active();
        $outline = $can ? $projects->outline(array_column($active, 'id')) : [];
        $details = self::details($model, $invoices, $projects, $this->currentUser($request));

        return Inertia::render('EinvoiceInbound::IncomingInvoice', [
            'invoice' => $details,
            'can' => $can,
            'canPay' => $paid->writable($this->currentUser($request)),
            'today' => now($tenant->current()->timezone)->toDateString(),
            'proposal' => $can && $model->status === 'received' ? $invoices->proposal($model) : [],
            'suppliers' => $can ? array_map(fn (array $c): array => ['value' => $c['id'], 'text' => "{$c['number']} {$c['name']}"], $companies->choices()) : [],
            'packages' => $can ? array_merge([], ...array_map(fn (array $p): array => array_map(fn (array $w): array => ['value' => $w['id'], 'text' => trim("{$p['number']} {$p['name']}: {$w['code']} {$w['name']}")], $outline[$p['id']]['packages'] ?? []), $active)) : [],
            'categories' => IncomingInvoices::CATEGORIES,
        ]);
    }

    public function assign(Request $request, string $invoice, IncomingInvoices $invoices, CompanyDirectory $companies): RedirectResponse
    {
        self::book($request, $invoice, $invoices, $companies, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('einvoice_inbound:toast.assigned')]);

        return to_route('einvoice_inbound.show', $invoice);
    }

    public function sameCost(Request $request, string $invoice, SameCosts $same): RedirectResponse
    {
        self::compare($request, $invoice, $same, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('einvoice_inbound:toast.same_cost')]);

        return to_route('einvoice_inbound.show', $invoice);
    }

    public function reject(Request $request, string $invoice, IncomingInvoices $invoices): RedirectResponse
    {
        self::refuse($request, $invoice, $invoices, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('einvoice_inbound:toast.rejected')]);

        return to_route('einvoice_inbound.index');
    }

    public function markPaid(Request $request, PaidInvoices $paid): RedirectResponse
    {
        $count = self::pay($request, $paid, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('einvoice_inbound:toast.paid', ['count' => $count])]);

        return back();
    }

    public function undoPaid(Request $request, string $invoice, PaidInvoices $paid): RedirectResponse
    {
        $paid->unmark($invoice, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('einvoice_inbound:toast.payment_undone')]);

        return to_route('einvoice_inbound.show', $invoice);
    }

    /** The file as it was received. */
    public function original(Request $request, string $invoice, FileStore $files, AuditLog $audit): StreamedResponse
    {
        $model = IncomingInvoice::query()->whereNotNull('file_id')->findOrFail($invoice);
        $audit->record('einvoice_inbound.downloaded', $model, ['number' => $model->number], $this->currentUser($request));

        return $files->download(StoredFile::query()->whereKey($model->file_id)->firstOrFail(), false);
    }

    public static function take(Request $request, IncomingInvoices $invoices, User $user): IncomingInvoice
    {
        $request->validate(['file' => ['required', 'file']]);
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);

        return $invoices->receive($file, $user);
    }

    /** Marks the chosen invoices paid by hand. Shared with the API. */
    public static function pay(Request $request, PaidInvoices $paid, User $user): int
    {
        $request->validate([
            'ids' => ['required', 'list', 'min:1', 'max:'.self::LIMIT],
            'ids.*' => ['required', 'string', 'ulid', 'distinct'],
            'paid_on' => ['required', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:120'],
        ]);
        $ids = array_values(array_filter($request->array('ids'), is_string(...)));
        $paid->mark($ids, $request->string('paid_on')->toString(), $request->filled('note') ? $request->string('note')->toString() : null, $user);

        return count($ids);
    }

    /** What a person typed in from paper or a plain PDF. Shared with the API. */
    public static function typed(Request $request, IncomingInvoices $invoices, User $user): IncomingInvoice
    {
        /** @var array{supplier: string, number: string, country?: string|null, issue_date: string, due_date?: string|null, currency: string, net_minor: int|string, tax_minor: int|string, gross_minor: int|string} $data */
        $data = $request->validate([
            'supplier' => ['required', 'string', 'max:191'],
            'number' => ['required', 'string', 'max:100'],
            'country' => ['nullable', 'string', Rule::in(Countries::CODES)],
            'issue_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before:2100-01-01'],
            'due_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:issue_date', 'before:2100-01-01'],
            'currency' => ['required', 'string', fn (string $attribute, mixed $value, Closure $fail) => is_string($value) && Amount::isCurrency($value) ?: $fail(__('validation.in', ['attribute' => $attribute]))],
            'net_minor' => ['required', 'integer', 'between:0,'.Amount::MAX_MINOR],
            'tax_minor' => ['required', 'integer', 'between:0,'.Amount::MAX_MINOR],
            'gross_minor' => ['required', 'integer', 'between:1,'.Amount::MAX_MINOR],
            'file' => ['nullable', 'file'],
            'confirmed' => ['nullable', 'boolean'],
        ]);
        $file = $request->file('file');

        return $invoices->enter([
            'supplier' => $data['supplier'], 'number' => $data['number'], 'country' => $data['country'] ?? null, 'issue_date' => $data['issue_date'], 'due_date' => $data['due_date'] ?? null, 'currency' => $data['currency'],
            'net_minor' => (int) $data['net_minor'], 'tax_minor' => (int) $data['tax_minor'], 'gross_minor' => (int) $data['gross_minor'],
        ], $file instanceof UploadedFile ? $file : null, $request->boolean('confirmed'), $user);
    }

    public static function book(Request $request, string $id, IncomingInvoices $invoices, CompanyDirectory $companies, User $user): void
    {
        $invoice = IncomingInvoice::query()->findOrFail($id);
        $request->validate([
            'supplier_company_id' => ['nullable', 'string', Rule::in(array_column($companies->choices(), 'id'))],
            'allocations' => ['present', 'list', 'max:50'],
            'allocations.*.work_package_id' => ['required', 'ulid'], 'allocations.*.cost_category' => ['required', Rule::in(IncomingInvoices::CATEGORIES)],
            'allocations.*.amount_minor' => ['required', 'integer', 'between:-99999999999999,99999999999999'],
        ]);
        $shares = [];
        foreach ($request->array('allocations') as $a) {
            if (is_array($a) && is_string($a['work_package_id'] ?? null) && is_string($a['cost_category'] ?? null) && is_numeric($a['amount_minor'] ?? null)) {
                $shares[] = ['work_package_id' => $a['work_package_id'], 'cost_category' => $a['cost_category'], 'amount_minor' => (int) $a['amount_minor']];
            }
        }
        $supplier = $request->string('supplier_company_id')->toString();
        $invoices->assign($invoice, $supplier === '' ? null : $supplier, $shares, $user);
    }

    /** Whether an expense is the same cost (S-1833); null takes the answer back. Shared with the API. */
    public static function compare(Request $request, string $id, SameCosts $same, User $user): ?bool
    {
        IncomingInvoice::query()->findOrFail($id);
        $request->validate(['expense_id' => ['required', 'string', 'ulid'], 'same' => ['present', 'nullable', 'boolean']]);
        $answer = $request->input('same') === null ? null : $request->boolean('same');
        $same->answer($id, $request->string('expense_id')->toString(), $answer, $user);

        return $answer;
    }

    public static function refuse(Request $request, string $id, IncomingInvoices $invoices, User $user): void
    {
        $invoice = IncomingInvoice::query()->findOrFail($id);
        $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $invoices->reject($invoice, $request->string('reason')->toString(), $user);
    }

    /** @return list<array{id: string, number: string, supplier: string, kind: string, issue_date: string, due_date: string|null, currency: string, gross_minor: int, status: string, problems: int, by_hand: bool, payment: string|null, paid_on: string|null}> the newest first */
    public static function rows(bool $open = false): array
    {
        // Read in portions: what was paid in advance is known only from the content, so it is left out before the limit.
        return array_values(IncomingInvoice::query()->select(['id', 'tenant_id', 'syntax', 'number', 'supplier_name', 'kind', 'issue_date', 'due_date', 'currency', 'gross_minor', 'status', 'problems'])->with('payment')->when($open, fn (Builder $q) => $q->open())->orderByDesc('issue_date')->orderByDesc('id')->lazy(self::LIMIT)
            ->map(fn (IncomingInvoice $i): array => [
                'id' => $i->id, 'number' => $i->number, 'supplier' => $i->supplier_name, 'kind' => $i->kind, 'issue_date' => $i->issue_date->toDateString(), 'due_date' => $i->due_date?->toDateString(),
                'currency' => $i->currency, 'gross_minor' => $i->gross_minor, 'status' => $i->status, 'problems' => count($i->problems), 'by_hand' => $i->syntax === 'manual', 'payment' => self::payment($i), 'paid_on' => $i->payment?->paid_on->toDateString(),
            ])->filter(fn (array $row): bool => ! $open || $row['payment'] === 'open')->take(self::LIMIT)->all());
    }

    /**
     * Paid, or still to pay; nothing is said of what needs no payment.
     *
     * @return string|null open or paid
     */
    private static function payment(IncomingInvoice $i): ?string
    {
        return match (true) {
            $i->payment !== null => 'paid',
            ! $i->payable() => null,
            // The list reads no content; only what was paid before needs it.
            in_array('prepaid', $i->problems, true) && IncomingInvoice::query()->findOrFail($i->id)->due() <= 0 => null,
            default => 'open',
        };
    }

    /** @return array<string, mixed> */
    public static function details(IncomingInvoice $i, IncomingInvoices $invoices, ProjectDirectory $projects, User $viewer): array
    {
        $allocations = $i->allocations()->get();
        $packages = $projects->workPackages(array_values($allocations->map(fn (IncomingAllocation $a): string => $a->work_package_id)->unique()->all()));
        $names = $projects->projects(array_values($allocations->map(fn (IncomingAllocation $a): string => $a->project_id)->unique()->all()));
        $twin = SameBill::copies($i)[0] ?? null;
        $paid = PaidInvoices::paidCopy($i);

        $parsed = $i->parsed();
        // Of one typed in, the VAT ID comes from the customer list: only for who may see that.
        if ($i->syntax === 'manual' && ! ($viewer->can('crm.view') && (! $viewer->currentAccessToken() instanceof ApiToken || $viewer->tokenCan('crm:read')))) {
            $parsed['seller']['vat_id'] = '';
        }

        return [
            ...$parsed,
            'id' => $i->id, 'status' => $i->status, 'reason' => $i->reason, 'cost_minor' => $i->cost_minor, 'supplier_company_id' => $i->supplier_company_id, 'sha256' => $i->original_sha256, 'has_file' => $i->file_id !== null, 'sender' => $i->sender,
            'payment' => self::payment($i), 'paid_on' => $i->payment?->paid_on->toDateString(), 'payment_note' => $i->payment?->note, 'paid_by_hand' => $i->payment?->source === 'manual',
            'received_at' => $i->created_at->toIso8601String(), 'received_by' => User::query()->find($i->received_by)->name ?? '',
            'problems' => [...$i->problems, ...($twin === null ? [] : ['twin']), ...($paid === null ? [] : ['twin_paid'])], 'twin' => $twin?->id, 'twin_paid' => $paid === null ? null : ['id' => $paid->id, 'number' => $paid->number],
            // Expenses that may be the same cost, for who may answer that (S-1833).
            'same_costs' => app(SameCosts::class)->of($i, $viewer),
            'allocations' => array_values($allocations->map(fn (IncomingAllocation $a): array => [
                'work_package_id' => $a->work_package_id, 'cost_category' => $a->cost_category, 'amount_minor' => $a->amount_minor,
                'project' => $names[$a->project_id]['name'] ?? '', 'package' => trim(($packages[$a->work_package_id]['code'] ?? '').' '.($packages[$a->work_package_id]['name'] ?? '')),
            ])->all()),
        ];
    }
}
