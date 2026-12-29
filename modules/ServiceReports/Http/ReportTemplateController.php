<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Http;

use App\Api\ApiOperation;
use App\Authorization\Permissions;
use App\Http\Controllers\Controller;
use App\I18n\TenantLanguages;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\ServiceReports\Domain\ReportDoc;
use Modules\ServiceReports\Domain\ReportTemplate;
use Modules\ServiceReports\Domain\ReportTemplates;

/** The own DOCX templates of service reports (S-1850), in the user interface and over REST. */
class ReportTemplateController extends Controller
{
    private const string DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    private const array ROW = ['type' => 'object', 'required' => ['id', 'company_id', 'locale', 'name', 'usable', 'saved_at'], 'properties' => [
        'id' => ['type' => 'string'],
        'company_id' => ['type' => ['string', 'null'], 'description' => 'Null: for every customer.'],
        'locale' => ['type' => ['string', 'null'], 'description' => 'Null: for every language.'],
        'name' => ['type' => 'string', 'description' => 'The name of the file.'],
        'usable' => ['type' => 'boolean', 'description' => 'False when the virus scan locked the file; reports it is for can not be made as DOCX until it is removed or replaced.'],
        'saved_at' => ['type' => ['string', 'null'], 'format' => 'date-time'],
    ]];

    private const array SAVED = [...self::ROW, 'required' => [...self::ROW['required'], 'unused_parts'], 'properties' => [...self::ROW['properties'], 'unused_parts' => ['type' => 'integer', 'description' => 'How many parts of the file nothing in the document refers to; no report gives them out.']]];

    private const array LIST = ['type' => 'object', 'required' => ['data', 'placeholders'], 'properties' => [
        'data' => ['type' => 'array', 'items' => self::ROW],
        'placeholders' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['name', 'meaning', 'required'], 'properties' => ['name' => ['type' => 'string'], 'meaning' => ['type' => 'string'], 'required' => ['type' => 'boolean']]]],
    ]];

    private const array UPLOAD = ['type' => 'object', 'required' => ['file'], 'properties' => [
        'file' => ['type' => 'string', 'format' => 'binary', 'description' => 'DOCX, up to 5 MB, without macros, comments, tracked changes and parts from elsewhere.'],
        'company_id' => ['type' => ['string', 'null'], 'description' => 'A customer with a project; without it the template is for every customer.'],
        'locale' => ['type' => ['string', 'null'], 'description' => 'Without it the template is for every language.'],
    ]];

    private const array FILE = ['type' => 'string', 'format' => 'binary', 'description' => 'DOCX'];

    public function __construct(
        private readonly ReportTemplates $templates,
        private readonly ReportDoc $doc,
        private readonly TenantLanguages $languages,
        private readonly ProjectDirectory $projects,
        private readonly CompanyDirectory $companies,
        private readonly Permissions $permissions,
        private readonly TenantContext $tenant,
    ) {}

    public function index(Request $request): Response
    {
        $companies = $this->customers($this->currentUser($request));

        return Inertia::render('ServiceReports::Templates', [
            'templates' => array_map(fn (array $row): array => [...$row, 'company' => $companies[$row['company_id'] ?? ''] ?? null], $this->rows($companies)),
            'placeholders' => $this->placeholders(),
            'companies' => array_map(fn (string $id, string $name): array => ['value' => $id, 'text' => $name], array_keys($companies), $companies),
            'languages' => array_map(fn (string $locale): array => ['value' => $locale, 'text' => locale_get_display_name($locale, $locale) ?: $locale], $this->languages->forOrganization()),
            'locale' => $this->tenant->current()->default_locale,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $template = $this->templates->open($this->save($request)->load('file')->file);
        $unused = $template->unused;
        $notes = array_filter([
            ReportTemplates::unnamed($template) ? __('service_reports:template.unnamed') : null,
            $unused > 0 ? __('service_reports:template.unused', ['count' => $unused]) : null,
        ]);
        Inertia::flash('toast', ['type' => $notes === [] ? 'success' : 'warning', 'message' => implode(' ', [__('service_reports:template.saved'), ...$notes])]);

        return to_route('service_reports.templates.index');
    }

    public function destroy(Request $request, string $template): RedirectResponse
    {
        $this->templates->remove($this->find($request, $template), $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('service_reports:template.removed')]);

        return to_route('service_reports.templates.index');
    }

    /** The template filled with invented data. */
    public function sample(Request $request, string $template): HttpResponse
    {
        $model = $this->find($request, $template);
        $locale = $model->locale ?? $this->tenant->current()->default_locale;

        return self::file($this->doc->filled($this->templates->open($model->file), $this->templates->sample($locale)), "sample-{$locale}.docx");
    }

    /** A template that works, to start from. */
    public function starter(string $locale): HttpResponse
    {
        abort_unless(in_array($locale, $this->languages->forOrganization(), true), 404);

        return self::file($this->doc->starter($locale), "template-{$locale}.docx");
    }

    #[ApiOperation(summary: 'The own DOCX templates of service reports, and the placeholders one can have. A report takes that of its customer in its language, else of its customer, of its language or of the company. The PDF keeps the look of the program.', scope: 'service_reports:read', permission: 'core.settings.manage', response: self::LIST, tag: 'service_reports')]
    public function apiIndex(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->rows($this->customers($this->currentUser($request))), 'placeholders' => $this->placeholders()]);
    }

    #[ApiOperation(summary: 'Save an own DOCX template of service reports for a customer, a language, both or all. It replaces the one that was there for the same; approved reports keep their files.', scope: 'core:admin', permission: 'core.settings.manage', response: self::SAVED, request: self::UPLOAD, requestType: 'multipart/form-data', status: 201, tag: 'service_reports')]
    public function apiStore(Request $request): JsonResponse
    {
        $template = $this->save($request)->load('file');

        return response()->json([...self::row($template), 'unused_parts' => $this->templates->open($template->file)->unused], 201);
    }

    #[ApiOperation(summary: 'Remove an own DOCX template of service reports; approved reports keep their files.', scope: 'core:admin', permission: 'core.settings.manage', status: 204, tag: 'service_reports', notFound: true)]
    public function apiDestroy(Request $request, string $template): HttpResponse
    {
        $this->templates->remove($this->find($request, $template), $this->currentUser($request));

        return response()->noContent();
    }

    #[ApiOperation(summary: 'The template filled with invented data, as DOCX.', scope: 'service_reports:read', permission: 'core.settings.manage', response: self::FILE, tag: 'service_reports', notFound: true)]
    public function apiSample(Request $request, string $template): HttpResponse
    {
        return $this->sample($request, $template);
    }

    #[ApiOperation(summary: 'A template that works in this language of the company, as DOCX, to start from.', scope: 'service_reports:read', permission: 'core.settings.manage', response: self::FILE, tag: 'service_reports', notFound: true)]
    public function apiStarter(string $locale): HttpResponse
    {
        return $this->starter($locale);
    }

    private function save(Request $request): ReportTemplate
    {
        $user = $this->currentUser($request);
        $request->merge(['company_id' => is_string($request->input('company_id')) ? strtolower($request->input('company_id')) : null]);
        $request->validate([
            'file' => ['required', 'file', 'max:5120'],
            'company_id' => ['nullable', 'string', Rule::in(array_map(strval(...), array_keys($this->customers($user))))],
            'locale' => ['nullable', 'string', Rule::in($this->languages->forOrganization())],
        ]);
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);

        return $this->templates->save($file, $request->string('company_id')->value() ?: null, $request->string('locale')->value() ?: null, $user);
    }

    private function find(Request $request, string $id): ReportTemplate
    {
        $template = ReportTemplate::query()->with('file')->findOrFail(strtolower($id));
        abort_if($template->company_id !== null && ! isset($this->customers($this->currentUser($request))[$template->company_id]), 404);

        return $template;
    }

    /** @return array<string, string> id => name of the customers whose reports the person may see */
    private function customers(User $user): array
    {
        $ids = array_column(array_filter($this->projects->all(), fn (array $p): bool => $this->permissions->allows($user, 'service_reports.view', $p['id'])), 'company_id');
        $names = $this->companies->names(array_values(array_unique($ids)));
        asort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return $names;
    }

    /**
     * @param  array<string, string>  $companies  those the person may see
     * @return list<array{id: string, company_id: string|null, locale: string|null, name: string, usable: bool, saved_at: string|null}>
     */
    private function rows(array $companies): array
    {
        return array_values(ReportTemplate::query()->with('file')->orderBy('place')->get()
            ->filter(fn (ReportTemplate $t): bool => $t->company_id === null || isset($companies[$t->company_id]))
            ->map(self::row(...))->all());
    }

    /** @return array{id: string, company_id: string|null, locale: string|null, name: string, usable: bool, saved_at: string|null} */
    private static function row(ReportTemplate $template): array
    {
        return ['id' => $template->id, 'company_id' => $template->company_id, 'locale' => $template->locale, 'name' => $template->file->original_name, 'usable' => ! $template->file->isInfected(), 'saved_at' => $template->created_at?->toIso8601String()];
    }

    /** @return list<array{name: string, meaning: string, required: bool}> */
    private function placeholders(): array
    {
        return array_map(fn (string $name, bool $required): array => ['name' => "\${{$name}}", 'meaning' => (string) __("service_reports:template.means_{$name}"), 'required' => $required], array_keys(ReportTemplates::PLACEHOLDERS), ReportTemplates::PLACEHOLDERS);
    }

    private static function file(string $bytes, string $name): HttpResponse
    {
        return response($bytes, 200, ['Content-Type' => self::DOCX, 'Content-Disposition' => "attachment; filename=\"{$name}\"", 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
