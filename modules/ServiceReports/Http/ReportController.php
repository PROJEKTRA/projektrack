<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Http;

use App\Audit\AuditLog;
use App\Authorization\Permissions;
use App\Http\Controllers\Controller;
use App\I18n\TenantLanguages;
use App\I18n\Week;
use App\Models\User;
use App\SavedViews\SavedViews;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\ServiceReports\Contracts\ReportInvoices;
use Modules\ServiceReports\Domain\ReportAccess;
use Modules\ServiceReports\Domain\ReportBatch;
use Modules\ServiceReports\Domain\ReportFiles;
use Modules\ServiceReports\Domain\ReportLook;
use Modules\ServiceReports\Domain\ReportMails;
use Modules\ServiceReports\Domain\Reports;
use Modules\ServiceReports\Domain\ServiceReport;

class ReportController extends Controller
{
    private const array FORMATS = ['pdf', 'docx', 'xlsx', 'csv'];

    /** Lifetime of a signed download link (S-0954). */
    private const int LINK_MINUTES = 5;

    public function __construct(private readonly Permissions $permissions, private readonly ReportAccess $access) {}

    public function index(Request $request, ProjectDirectory $projects, TenantContext $tenant, ReportInvoices $invoices, CompanyDirectory $companies, ReportMails $mails, ReportLook $looks, TenantLanguages $languages, ReportViews $views): Response
    {
        $user = $this->currentUser($request);
        abort_unless(in_array('service_reports.view', $this->permissions->anywhere($user), true), 403);

        $visible = fn (string $permission): \Closure => fn (array $p): bool => $this->permissions->allows($user, $permission, is_string($p['id'] ?? null) ? $p['id'] : null);
        // Filtered before the limit, so reports of other projects do not push the own ones out.
        $filters = $views->fit($request->query(), $user, '');
        $reports = $views->filtered(ServiceReport::query()->select(['id', 'tenant_id', 'number', 'version', 'project_id', 'project_ids', 'left_out', 'period_from', 'period_to', 'with_amounts', 'approved_at', 'outdated_at', 'created_at', 'scope', 'scope_id']), array_filter($filters, is_string(...)), $user)
            ->orderByDesc('created_at')->orderByDesc('number')->orderByDesc('version')->limit(500)->get();
        $names = $projects->projects(array_values(array_filter($reports->pluck('project_id')->unique()->all(), is_string(...))));
        $month = now($tenant->current()->timezone)->startOfMonth();
        // The last version of each number; only that one gets a new version.
        $last = [];
        foreach (ServiceReport::query()->whereIn('number', $reports->pluck('number')->unique()->values()->all())->get(['id', 'tenant_id', 'number', 'version']) as $v) {
            $last[$v->number] = max($last[$v->number] ?? 0, $v->version);
        }
        // The draft or invoice of each version, and whether "Create invoice" is offered (S-0961).
        $invoiced = $invoices->of(array_values($reports->map(fn (ServiceReport $r): string => $r->id)->all()), $user);
        $invoicing = $invoices->createUrl($user);
        // To whom an approved report went, for who may send it (S-1837).
        $sent = $mails->sentTo(array_values($reports->filter(fn (ServiceReport $r): bool => $r->approved_at !== null && $this->access->allows($user, 'service_reports.send', $r))->map(fn (ServiceReport $r): string => $r->id)->all()));
        $scopes = $this->scopeNames(array_values($reports->all()), $projects, $companies);
        // What each project offers to report on (S-0953): work packages, contracts and people.
        $generating = array_values(array_filter($projects->active(), $visible('service_reports.generate')));
        $outline = $projects->outline(array_column($generating, 'id'));
        $people = User::query()->whereIn('id', array_values(array_unique(array_merge([], ...array_column($outline, 'members')))))
            ->orderBy('name')->orderBy('id')->get(['id', 'tenant_id', 'name'])->map(fn (User $u): array => ['value' => $u->id, 'text' => $u->name])->all();
        // The people of each project in the order of the names, by key instead of a search per person and project (performance budget).
        $peopleOf = function (string $projectId) use ($outline, $people): array {
            $members = array_flip($outline[$projectId]['members'] ?? []);

            return array_values(array_filter($people, fn (array $u): bool => isset($members[$u['value']])));
        };

        return Inertia::render('ServiceReports::Reports', [
            'filters' => (object) $filters,
            'choices' => $views->choices($user),
            'saved' => app(SavedViews::class)->bar('service_reports', $user, $request),
            'today' => now($tenant->current()->timezone)->toDateString(),
            'reports' => $reports->map(fn (ServiceReport $r): array => [
                'id' => $r->id, 'number' => $r->number, 'version' => $r->version, 'status' => $r->status(), 'project' => $names[$r->project_id ?? '']['name'] ?? '', 'from' => $r->period_from->toDateString(), 'to' => $r->period_to->toDateString(), 'with_amounts' => $r->with_amounts,
                'may_approve' => $r->approved_at === null && $r->outdated_at === null && $r->left_out === 0 && $this->access->allows($user, 'service_reports.approve', $r),
                'may_version' => $r->approved_at !== null && ($last[$r->number] ?? 0) === $r->version && $this->access->allows($user, 'service_reports.approve', $r) && $this->access->allows($user, 'service_reports.generate', $r),
                'label' => $r->label(),
                // Projects with time that its author may not report on; such a report is not approved (S-1827).
                'left_out' => $r->left_out,
                'inside' => $r->scope === 'person',
                // The work package, contract or person of the report; null for the whole project.
                'scope' => $scopes[$r->id] ?? null,
                'invoice' => $invoiced[$r->id]['url'] ?? null,
                'sent' => $sent[$r->id] ?? [],
                // A cancelled invoice gives the version back.
                'may_invoice' => $invoicing !== null && $r->project_id !== null && $r->status() === 'approved' && ($last[$r->number] ?? 0) === $r->version && $r->with_amounts && ! ($invoiced[$r->id]['standing'] ?? false),
                // Links without a signature: they stay valid however long the page is open.
                'downloads' => array_combine(self::FORMATS, array_map(fn (string $as): string => route('service_reports.download', ['report' => $r->id, 'format' => $as], false), self::FORMATS)),
            ])->all(),
            'invoiceUrl' => $invoicing,
            'templatesUrl' => $user->can('core.settings.manage') ? route('service_reports.templates.index', absolute: false) : null,
            'maySend' => in_array('service_reports.send', $this->permissions->anywhere($user), true),
            'projects' => array_map(fn (array $p): array => [
                'value' => $p['id'], 'text' => "{$p['number']} {$p['name']}", 'company_id' => $p['company_id'], 'amounts' => $this->permissions->allows($user, 'service_reports.view_amounts', $p['id']),
                'packages' => array_map(fn (array $w): array => ['value' => $w['id'], 'text' => trim("{$w['code']} {$w['name']}")], $outline[$p['id']]['packages'] ?? []),
                'contracts' => array_map(fn (array $c): array => ['value' => $c['id'], 'text' => $c['number']], $outline[$p['id']]['contracts'] ?? []),
                'people' => $peopleOf($p['id']),
            ], $generating),
            // Over several projects (S-1827): the customers of these projects, and everyone in them.
            'companies' => self::choices($companies->names(array_values(array_unique(array_column($generating, 'company_id'))))),
            'people' => $people,
            // The look each of these customers has kept (S-1840), and the languages of documents.
            'looks' => (object) array_intersect_key($looks->all(), array_flip(array_column($generating, 'company_id'))),
            'languages' => array_map(fn (string $locale): array => ['value' => $locale, 'text' => locale_get_display_name($locale, $locale) ?: $locale], $languages->forOrganization()),
            'from' => $month->copy()->subMonth()->toDateString(),
            'to' => $month->copy()->subDay()->toDateString(),
            // The last complete week (from Monday), month and quarter in the time zone of the tenant (S-0953).
            'periods' => self::periods(now($tenant->current()->timezone)->toImmutable()),
        ]);
    }

    public function store(Request $request, Reports $reports): RedirectResponse
    {
        $report = self::generate($request, $this->currentUser($request), $reports, $this->permissions);
        $look = app(ReportLook::class)->from($request, 'look');
        $company = $report->scope === 'company' ? $report->scope_id : ($report->project_id === null ? null : app(ProjectDirectory::class)->projects([$report->project_id])[$report->project_id]['company_id'] ?? null);
        if ($look !== null && $company !== null && $request->boolean('keep_look')) {
            app(ReportLook::class)->keep($company, $look, $this->currentUser($request));
        }
        $open = $reports->open($report);
        $message = __($open === 0 ? 'service_reports:generated' : 'service_reports:generated_open', ['number' => $report->number, 'count' => $open]);
        if ($report->left_out > 0) {
            $message .= ' '.__($report->scope === 'person' ? 'service_reports:document.left_out_person' : 'service_reports:document.left_out', ['count' => $report->left_out]);
        }
        Inertia::flash('toast', ['type' => $open === 0 && $report->left_out === 0 ? 'success' : 'warning', 'message' => $message]);

        return to_route('service_reports.index');
    }

    /** The report the dialog of a new report would give, as it would print (S-1703). Shared with the API. */
    public function livePreview(Request $request, Reports $reports, ReportFiles $files, AuditLog $audit): HttpResponse
    {
        $user = $this->currentUser($request);
        // One at a time for a person, so large reports cannot take all the workers.
        $one = Cache::lock("report-preview:{$user->id}", 120);
        abort_unless($one->get() === true, 429, '', ['Retry-After' => '1']);
        try {
            // Built as "Generate" would and always taken back: nothing is stored, numbered or recorded.
            $report = $audit->rehearse(fn (): ServiceReport => self::generate($request, $user, $reports, $this->permissions, preview: true));

            // Rendered after the rollback, as long as that takes.
            return response($files->draft($report), 200, [
                'Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="draft.pdf"', 'Cache-Control' => 'private, no-store',
            ]);
        } finally {
            $one->release();
        }
    }

    /** One report per project for a period (PRD-REP-07). */
    public function batch(Request $request, ReportBatch $batch): RedirectResponse
    {
        [$from, $to] = self::period($request);
        $result = $batch->generate($from, $to, $request->boolean('with_amounts'), $this->currentUser($request));
        if ($result['created'] === [] && $result['failed'] === []) {
            throw ValidationException::withMessages(['period_from' => __('service_reports:errors.batch_none')]);
        }
        $message = __('service_reports:batch.created', ['count' => count($result['created'])]);
        if ($result['left'] > 0) {
            $message .= ' '.__('service_reports:batch.left', ['count' => $result['left']]);
        }
        foreach ($result['failed'] as $failed) {
            $message .= " {$failed['project']}: {$failed['reason']}";
        }
        Inertia::flash('toast', ['type' => $result['failed'] === [] && $result['left'] === 0 ? 'success' : 'warning', 'message' => $message]);

        return to_route('service_reports.index');
    }

    public function batchZip(Request $request, ReportBatch $batch): HttpResponse
    {
        [$from, $to] = self::period($request);
        $request->validate(['format' => ['required', Rule::in(self::FORMATS)], 'part' => ['nullable', 'integer', 'min:1']]);
        $part = $request->filled('part') ? $request->integer('part') : null;

        return response($batch->zip($from, $to, $request->string('format')->toString(), $this->currentUser($request), $part), 200, ['Content-Type' => 'application/zip', 'Content-Disposition' => "attachment; filename=\"reports-{$from}-{$to}".($part === null ? '' : "-{$part}").'.zip"', 'Cache-Control' => 'private, no-store']);
    }

    /** What "Send by e-mail" shows for a period before anything goes out (S-1837). */
    public function mails(Request $request, ReportMails $mails): JsonResponse
    {
        return response()->json($mails->plan(...[...self::period($request), $this->currentUser($request)]));
    }

    public function send(Request $request, ReportMails $mails): RedirectResponse
    {
        $count = $mails->send(self::mailInput($request), $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('service_reports:send.queued', ['count' => $count])]);

        return self::toList();
    }

    /** The list as it was filtered, else the whole one. */
    private static function toList(): RedirectResponse
    {
        $list = route('service_reports.index');

        return strtok(url()->previous(), '?') === $list ? back() : redirect()->to($list);
    }

    /** @return list<array{company_id: string, recipients: list<string>, report_ids: list<string>}> shared with the API */
    public static function mailInput(Request $request): array
    {
        $request->validate([
            'mails' => ['required', 'list', 'min:1', 'max:100'], 'mails.*' => ['array:company_id,recipients,report_ids'],
            'mails.*.company_id' => ['required', 'ulid', 'distinct:ignore_case'],
            'mails.*.recipients' => ['required', 'list', 'min:1', 'max:'.ReportMails::RECIPIENTS], 'mails.*.recipients.*' => ['string', 'email:rfc', 'max:254'],
            'mails.*.report_ids' => ['required', 'list', 'min:1', 'max:50'], 'mails.*.report_ids.*' => ['ulid', 'distinct:ignore_case'],
        ]);
        /** @var list<array{company_id: string, recipients: list<string>, report_ids: list<string>}> $mails */
        $mails = $request->input('mails');

        // An id in capital letters is the same record: the databases do not agree on that by themselves.
        return array_map(fn (array $m): array => ['company_id' => strtolower($m['company_id']), 'recipients' => $m['recipients'], 'report_ids' => array_map(strtolower(...), $m['report_ids'])], $mails);
    }

    /** @return array{0: string, 1: string} at most 366 days, shared with the API */
    public static function period(Request $request): array
    {
        $request->validate(['period_from' => ['required', 'date_format:Y-m-d'], 'period_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:period_from'], 'with_amounts' => ['boolean']]);
        $from = $request->string('period_from')->toString();
        $request->validate(['period_to' => ['before_or_equal:'.CarbonImmutable::parse($from, 'UTC')->addDays(366)->toDateString()]]);

        return [$from, $request->string('period_to')->toString()];
    }

    /** A fresh signed link for the current user, after the same checks as the download itself. */
    public function download(Request $request, string $report, string $format): RedirectResponse
    {
        $user = $this->currentUser($request);
        $model = ServiceReport::query()->findOrFail($report);
        // Hidden reports look like missing ones.
        abort_unless($this->access->sees($user, $model), 404);

        return redirect()->to(URL::temporarySignedRoute("service_reports.{$format}", now()->addMinutes(self::LINK_MINUTES), ['report' => $model->id, 'for' => $user->id]));
    }

    /** Minutes of the report per person and per work package, from its frozen content, for its charts. */
    public function figures(Request $request, string $report): JsonResponse
    {
        $model = ServiceReport::query()->findOrFail($report);
        // Hidden reports look like missing ones, as for the files.
        abort_unless($this->access->sees($this->currentUser($request), $model), 404);

        return response()->json($model->figures());
    }

    /** Freeze the report and its files (S-0957). */
    public function approve(Request $request, string $report, Reports $reports): RedirectResponse
    {
        $model = $this->approvable($request, $report);
        $reports->approve($model, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('service_reports:approved', ['number' => $model->label()])]);

        return self::toList();
    }

    /** The next version of an approved report, under the same number (S-0957). */
    public function version(Request $request, string $report, Reports $reports): RedirectResponse
    {
        // A new version is generated: the right to generate as well.
        $model = $this->approvable($request, $report, 'service_reports.generate');
        $next = $reports->newVersion($model, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('service_reports:version_created', ['number' => $next->label()])]);

        return self::toList();
    }

    public function pdf(Request $request, string $report, ReportFiles $files, AuditLog $audit): HttpResponse
    {
        $model = $this->find($request, $report);
        $file = $files->bytes($model, 'pdf', $this->currentUser($request));
        $audit->record('service_reports.downloaded', $model, ['number' => $model->number], $this->currentUser($request));

        return response($file, 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => "attachment; filename=\"{$model->fileName('pdf')}\"", 'Cache-Control' => 'private, no-store',
        ]);
    }

    public function xlsx(Request $request, string $report, ReportFiles $files, AuditLog $audit): HttpResponse
    {
        $model = $this->find($request, $report);
        $file = $files->bytes($model, 'xlsx', $this->currentUser($request));
        $audit->record('service_reports.exported', $model, ['number' => $model->number, 'as' => 'xlsx'], $this->currentUser($request));

        return response($file, 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Content-Disposition' => "attachment; filename=\"{$model->fileName('xlsx')}\"", 'Cache-Control' => 'private, no-store']);
    }

    public function docx(Request $request, string $report, ReportFiles $files, AuditLog $audit): HttpResponse
    {
        $model = $this->find($request, $report);
        $file = $files->bytes($model, 'docx', $this->currentUser($request));
        $audit->record('service_reports.exported', $model, ['number' => $model->number, 'as' => 'docx'], $this->currentUser($request));

        return response($file, 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'Content-Disposition' => "attachment; filename=\"{$model->fileName('docx')}\"", 'Cache-Control' => 'private, no-store']);
    }

    public function csv(Request $request, string $report, ReportFiles $files, AuditLog $audit): HttpResponse
    {
        $model = $this->find($request, $report);
        $file = $files->bytes($model, 'csv', $this->currentUser($request));
        $audit->record('service_reports.exported', $model, ['number' => $model->number], $this->currentUser($request));

        return response($file, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"{$model->fileName('csv')}\"", 'Cache-Control' => 'private, no-store']);
    }

    /**
     * Check and generate a report from a request, as the page and the API send it:
     * project, period, amounts and the preset (S-0953) with its work package, contract or person.
     */
    public static function generate(Request $request, User $user, Reports $reports, Permissions $permissions, bool $preview = false): ServiceReport
    {
        $request->validate([
            'project_id' => [Rule::requiredIf(fn (): bool => ! in_array($request->input('scope'), Reports::WIDE, true)), 'nullable', 'ulid'], 'period_from' => ['required', 'date_format:Y-m-d'], 'period_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:period_from'], 'with_amounts' => ['boolean'],
            'scope' => ['nullable', 'string', Rule::in([...Reports::SCOPES, ...Reports::WIDE])], 'scope_id' => ['nullable', 'ulid', Rule::requiredIf(fn (): bool => ! in_array($request->input('scope'), [null, 'project'], true))],
        ]);
        $request->validate(['period_to' => ['before_or_equal:'.CarbonImmutable::parse($request->string('period_from')->toString(), 'UTC')->addDays(366)->toDateString()]]);
        $request->validate(['keep_look' => ['boolean']]);
        $look = app(ReportLook::class)->from($request, 'look');
        $amounts = $request->boolean('with_amounts');
        $scope = $request->string('scope')->toString() ?: 'project';
        if (in_array($scope, Reports::WIDE, true)) {
            // The right in each project is asked where the projects are known.
            abort_unless(in_array('service_reports.generate', $permissions->anywhere($user), true), 403);

            return $reports->across($scope, $request->string('scope_id')->lower()->toString(), $request->string('period_from')->toString(), $request->string('period_to')->toString(), $amounts, $user, null, $preview, $look);
        }
        $project = $request->string('project_id')->lower()->toString();
        abort_unless($permissions->allows($user, 'service_reports.generate', $project), 403);
        abort_if($amounts && ! $permissions->allows($user, 'service_reports.view_amounts', $project), 403);

        return $reports->generate($project, $request->string('period_from')->toString(), $request->string('period_to')->toString(), $amounts, $user, null, $scope, $scope === 'project' ? null : $request->string('scope_id')->lower()->toString(), $preview, $look);
    }

    /**
     * @param  array<string, string>  $names
     * @return list<array{value: string, text: string}>
     */
    private static function choices(array $names): array
    {
        asort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return array_map(fn (string $id, string $name): array => ['value' => $id, 'text' => $name], array_keys($names), array_values($names));
    }

    /**
     * The last complete week, month and quarter before the day of $now.
     *
     * @return array<string, array{from: string, to: string}>
     */
    public static function periods(CarbonImmutable $now): array
    {
        $today = $now->startOfDay();
        $week = Week::first($today)->subWeek();
        $month = $today->startOfMonth()->subMonthNoOverflow();
        $quarter = $today->startOfQuarter()->subMonthsNoOverflow(3);

        return [
            'week' => ['from' => $week->toDateString(), 'to' => $week->addDays(6)->toDateString()],
            'month' => ['from' => $month->toDateString(), 'to' => $month->endOfMonth()->toDateString()],
            'quarter' => ['from' => $quarter->toDateString(), 'to' => $quarter->addMonthsNoOverflow(2)->endOfMonth()->toDateString()],
        ];
    }

    /**
     * The work package, contract or person of each report, by report id.
     *
     * @param  list<ServiceReport>  $reports
     * @return array<string, string>
     */
    private function scopeNames(array $reports, ProjectDirectory $projects, CompanyDirectory $companies): array
    {
        $ids = ['work_package' => [], 'contract' => [], 'user' => [], 'company' => [], 'person' => []];
        foreach ($reports as $r) {
            if ($r->scope_id !== null && isset($ids[$r->scope])) {
                $ids[$r->scope][$r->scope_id] = true;
            }
        }
        $names = ['work_package' => [], 'contract' => [], 'user' => [], 'company' => $companies->names(array_keys($ids['company'])), 'person' => []];
        foreach ($projects->workPackages(array_keys($ids['work_package'])) as $id => $w) {
            $names['work_package'][$id] = trim("{$w['code']} {$w['name']}");
        }
        foreach (array_keys($ids['contract']) as $id) {
            $names['contract'][$id] = $projects->contract($id)['number'] ?? '';
        }
        foreach (User::query()->whereIn('id', array_keys($ids['user'] + $ids['person']))->get(['id', 'tenant_id', 'name']) as $u) {
            $names['user'][$u->id] = $u->name;
            $names['person'][$u->id] = $u->name;
        }
        $result = [];
        foreach ($reports as $r) {
            if ($r->scope_id !== null && isset($names[$r->scope][$r->scope_id])) {
                $result[$r->id] = $names[$r->scope][$r->scope_id];
            }
        }

        return $result;
    }

    /** A report the user sees (else missing) and may approve in its project (else forbidden), with any further right there. */
    private function approvable(Request $request, string $id, string ...$also): ServiceReport
    {
        $user = $this->currentUser($request);
        $report = ServiceReport::query()->findOrFail($id);
        abort_unless($this->access->sees($user, $report), 404);
        foreach (['service_reports.approve', ...$also] as $permission) {
            abort_unless($this->access->allows($user, $permission, $report), 403);
        }

        return $report;
    }

    private function find(Request $request, string $id): ServiceReport
    {
        // The signed link holds the user it was made for; the signature is checked by the route.
        abort_unless($request->query('for') === $this->currentUser($request)->id, 403);
        $report = ServiceReport::query()->findOrFail($id);
        // Hidden reports look like missing ones.
        abort_unless($this->access->sees($this->currentUser($request), $report), 404);

        return $report;
    }
}
