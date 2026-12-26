<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Files\FileStore;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Settings\Settings;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Invoices\Domain\DocumentLooks;
use Modules\Invoices\Domain\InvoiceDesign;
use Modules\Invoices\Domain\InvoiceDesignVersion;
use Modules\Invoices\Domain\InvoicePdf;
use Modules\Invoices\Domain\PaymentQr;
use Modules\Invoices\Domain\Seller;

/**
 * The look of the invoice and the own fields (BL-067, BL-068). The texts reach
 * every invoice, so changing them needs the same rights and fresh password as
 * the invoicing settings.
 */
class InvoiceDesignController extends Controller
{
    private const array SCHEMA = [
        'type' => 'object',
        'properties' => [
            'layout' => ['type' => 'string', 'enum' => Seller::LAYOUTS],
            'color' => ['type' => ['string', 'null']],
            'font' => ['type' => ['string', 'null']],
            'size' => ['type' => ['string', 'null']],
            'logo_position' => ['type' => ['string', 'null']],
            'logo_size' => ['type' => ['string', 'null']],
            'address_position' => ['type' => ['string', 'null']],
            'columns' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => InvoiceDesign::COLUMNS]],
            'intro' => ['type' => ['string', 'null']],
            'outro' => ['type' => ['string', 'null']],
            'header_line' => ['type' => ['string', 'null'], 'maxLength' => InvoiceDesign::MAX_LINE, 'description' => 'Header text at the top of the first page, up to four lines.'],
            'footer_line' => ['type' => ['string', 'null'], 'maxLength' => InvoiceDesign::MAX_LINE, 'description' => 'Footer text below the company data on every page, up to four lines. For quotes and reports with an own look, empty takes the text of invoices.'],
            'payment_qr' => ['type' => ['string', 'null']],
            'fields' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['label', 'type'], 'properties' => [
                'key' => ['type' => ['string', 'null']], 'label' => ['type' => 'string'], 'type' => ['type' => 'string', 'enum' => InvoiceDesign::FIELD_TYPES],
                'options' => ['type' => 'array', 'items' => ['type' => 'string']], 'print' => ['type' => 'boolean'],
            ]]],
        ],
    ];

    /** The same request for quotes and service reports: only the five choices of their look (S-1704). */
    private const array REQUEST = [
        'type' => 'object',
        'properties' => [
            'document' => ['type' => 'string', 'enum' => ['invoices', ...InvoiceDesign::DOCUMENTS], 'default' => 'invoices'],
            'same' => ['type' => 'boolean', 'description' => 'For quotes and reports: true looks like invoices, false takes color, font, size, logo_position, logo_size, header_line and footer_line of this request.'],
            ...self::SCHEMA['properties'],
        ],
    ];

    private const array COLOR = ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}\z/'];

    /** The versions the page lists, newest first; all are kept. */
    private const int SHOWN = 10;

    private const array OWN = ['type' => 'object', 'properties' => [
        'same' => ['type' => 'boolean'], 'color' => ['type' => ['string', 'null']], 'font' => ['type' => ['string', 'null']], 'size' => ['type' => ['string', 'null']],
        'logo_position' => ['type' => ['string', 'null']], 'logo_size' => ['type' => ['string', 'null']],
        'header_line' => self::SCHEMA['properties']['header_line'], 'footer_line' => self::SCHEMA['properties']['footer_line'],
    ]];

    private const array RESPONSE = [
        'type' => 'object',
        'properties' => [
            ...self::SCHEMA['properties'],
            'documents' => ['type' => 'object', 'description' => 'The look of quotes and reports.', 'properties' => [
                'quotes' => self::OWN, 'reports' => self::OWN,
            ]],
            'looks' => DocumentLookController::LIST,
            'versions' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                'id' => ['type' => 'string'], 'document' => ['type' => 'string', 'enum' => ['invoices', ...InvoiceDesign::DOCUMENTS]], 'replaced_at' => ['type' => 'string', 'format' => 'date-time'], 'by' => ['type' => ['string', 'null']], 'options' => ['type' => 'object'],
            ]]],
        ],
    ];

    public function edit(Settings $settings): Response
    {
        return Inertia::render('Invoices::Design', ['design' => self::data($settings), 'qrImage' => PaymentQr::own(InvoiceDesign::current()->options['payment_qr_file'] ?? null), 'choices' => ['layouts' => Seller::LAYOUTS, ...InvoiceDesign::CHOICES, 'columns' => InvoiceDesign::COLUMNS, 'field_types' => InvoiceDesign::FIELD_TYPES]]);
    }

    public function update(Request $request, Settings $settings, AuditLog $audit): RedirectResponse
    {
        $this->save($request, $settings, $audit, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('invoices:design.saved')]);

        return to_route('invoices.design.edit');
    }

    #[ApiOperation(summary: 'The look of the invoice document, of quotes and service reports, and the own fields.', scope: 'invoices:read', permission: 'core.settings.manage', response: self::RESPONSE, tag: 'invoices')]
    public function apiShow(Settings $settings): JsonResponse
    {
        return response()->json(self::data($settings));
    }

    #[ApiOperation(summary: 'Replace the look of the invoice document and the own fields, or with "document" the look of quotes or service reports. A field keeps its values on drafts when its key is sent back.', scope: 'core:admin', permission: 'core.settings.manage', response: self::RESPONSE, request: self::REQUEST, tag: 'invoices')]
    public function apiUpdate(Request $request, Settings $settings, AuditLog $audit): JsonResponse
    {
        $this->save($request, $settings, $audit, $this->currentUser($request));

        return response()->json(self::data($settings));
    }

    /** The company's own payment code (S-1745). The earlier picture stays: issued invoices print it. */
    public function uploadQr(Request $request, FileStore $files, AuditLog $audit): RedirectResponse
    {
        $this->storeQr($request, $files, $audit);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('invoices:design.saved')]);

        return to_route('invoices.design.edit');
    }

    public function removeQr(Request $request, AuditLog $audit): RedirectResponse
    {
        $this->changeQr(null, $audit, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('invoices:design.saved')]);

        return to_route('invoices.design.edit');
    }

    #[ApiOperation(summary: 'Upload the own payment code (PNG or JPEG, multipart field "image") and use it on new invoices. Invoices issued before keep theirs.', scope: 'core:admin', permission: 'core.settings.manage', response: self::RESPONSE, tag: 'invoices')]
    public function apiUploadQr(Request $request, Settings $settings, FileStore $files, AuditLog $audit): JsonResponse
    {
        $this->storeQr($request, $files, $audit);

        return response()->json(self::data($settings));
    }

    #[ApiOperation(summary: 'Remove the own payment code from new invoices.', scope: 'core:admin', permission: 'core.settings.manage', response: self::RESPONSE, tag: 'invoices')]
    public function apiRemoveQr(Request $request, Settings $settings, AuditLog $audit): JsonResponse
    {
        $this->changeQr(null, $audit, $this->currentUser($request));

        return response()->json(self::data($settings));
    }

    public function restoreDefault(Request $request, Settings $settings, AuditLog $audit): RedirectResponse
    {
        $this->applyDefault($request, $settings, $audit);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('invoices:design.restored')]);

        return to_route('invoices.design.edit');
    }

    public function restore(Request $request, string $version, Settings $settings, AuditLog $audit): RedirectResponse
    {
        $this->applyVersion($request, $version, $settings, $audit);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('invoices:design.restored')]);

        return to_route('invoices.design.edit');
    }

    #[ApiOperation(summary: 'Set the delivered design again; with "document" quotes or reports, make that document look like invoices. The look before is kept in the history; the own fields and the uploaded payment code stay, documents sealed before do not change.', scope: 'core:admin', permission: 'core.settings.manage', response: self::RESPONSE, request: ['type' => 'object', 'properties' => ['document' => self::REQUEST['properties']['document']]], tag: 'invoices')]
    public function apiRestoreDefault(Request $request, Settings $settings, AuditLog $audit): JsonResponse
    {
        $this->applyDefault($request, $settings, $audit);

        return response()->json(self::data($settings));
    }

    #[ApiOperation(summary: 'Restore a version of the design (versions of GET /invoices/design). The look before is kept in the history; the own fields and the uploaded payment code stay.', scope: 'core:admin', permission: 'core.settings.manage', response: self::RESPONSE, tag: 'invoices')]
    public function apiRestore(Request $request, string $version, Settings $settings, AuditLog $audit): JsonResponse
    {
        $this->applyVersion($request, $version, $settings, $audit);

        return response()->json(self::data($settings));
    }

    #[ApiOperation(summary: 'A sample invoice as a PDF with the given look and the saved own fields; nothing is stored and a generated code holds nothing to pay (the own picture is shown as it is).', scope: 'invoices:read', permission: 'core.settings.manage', response: ['type' => 'string', 'contentMediaType' => 'application/pdf'], request: self::SCHEMA, tag: 'invoices')]
    public function apiSample(Request $request, InvoiceController $invoices, InvoicePdf $pdf): HttpResponse
    {
        return $invoices->liveSample($request, $pdf);
    }

    private function applyDefault(Request $request, Settings $settings, AuditLog $audit): void
    {
        $request->validate(['document' => ['sometimes', Rule::in(['invoices', ...InvoiceDesign::DOCUMENTS])]]);
        $document = $request->string('document', 'invoices')->toString();
        $user = $this->currentUser($request);
        if ($document === 'invoices') {
            $this->apply(['layout' => 'classic'], 'default', $settings, $audit, $user);
        } else {
            $this->changeDocument($document, null, ['restored' => 'default'], $audit, $user);
        }
    }

    private function applyVersion(Request $request, string $id, Settings $settings, AuditLog $audit): void
    {
        $version = InvoiceDesignVersion::query()->findOrFail($id);
        $user = $this->currentUser($request);
        if (in_array($version->document, InvoiceDesign::DOCUMENTS, true)) {
            $this->changeDocument($version->document, ($version->options['same'] ?? true) === false ? $version->options : null, ['restored' => $id], $audit, $user);
        } else {
            $this->apply($version->options, $id, $settings, $audit, $user);
        }
    }

    /**
     * The look of quotes or of service reports (S-1704); null: the same as invoices.
     *
     * @param  array<array-key, mixed>|null  $own
     * @param  array<string, string>  $context  for the audit entry
     */
    private function changeDocument(string $document, ?array $own, array $context, AuditLog $audit, User $user): void
    {
        DB::transaction(function () use ($document, $own, $context, $audit, $user): void {
            InvoiceDesign::query()->lockForUpdate()->first();
            $design = InvoiceDesign::current();
            $before = self::ownLook($design, $document);
            $documents = $design->documents ?? [];
            unset($documents[$document]);
            if ($own !== null) {
                $documents[$document] = InvoiceDesign::ownOptions($own);
            }
            $design->documents = $documents;
            $design->save();
            $after = self::ownLook($design, $document);
            self::keep($before, $after, $user, $document);
            $audit->record('invoices.design_changed', null, [...$context, 'document' => $document, 'changes' => ['from' => $before, 'to' => $after]], $user);
        });
    }

    /** @return array<string, mixed> */
    private static function ownLook(InvoiceDesign $design, string $document): array
    {
        $own = $design->own($document);

        return ['same' => $own === null, ...$own ?? []];
    }

    /**
     * Puts a kept look in place. Only the look: the own fields define data, and
     * the uploaded payment code stays.
     *
     * @param  array<array-key, mixed>  $look
     */
    private function apply(array $look, string $from, Settings $settings, AuditLog $audit, User $user): void
    {
        DB::transaction(function () use ($look, $from, $settings, $audit, $user): void {
            InvoiceDesign::query()->lockForUpdate()->first();
            $design = InvoiceDesign::current();
            $before = self::look($settings, $design);
            $layout = in_array($look['layout'] ?? null, Seller::LAYOUTS, true) ? $look['layout'] : 'classic';
            if ($layout !== $before['layout']) {
                self::saveLayout($layout, $settings, $user);
            }
            $design->options = InvoiceDesign::clean([...$look, 'payment_qr_file' => $design->options['payment_qr_file'] ?? null]);
            $design->save();
            $after = self::look($settings, $design);
            self::keep($before, $after, $user);
            $audit->record('invoices.design_changed', null, ['restored' => $from, 'changes' => ['from' => $before, 'to' => $after]], $user);
        });
    }

    private static function saveLayout(string $layout, Settings $settings, User $user): void
    {
        $settings->save('invoices', [...$settings->values('invoices'), 'design' => $layout === 'classic' ? null : $layout], $user);
    }

    private static function layout(Settings $settings): string
    {
        $layout = $settings->get('invoices.design');

        return is_string($layout) ? $layout : 'classic';
    }

    /**
     * What a version keeps: the layout and the options, without uploaded files.
     *
     * @return array<string, mixed>
     */
    private static function look(Settings $settings, InvoiceDesign $design): array
    {
        return $design->look(self::layout($settings));
    }

    /**
     * The look before goes into the history, if it changed (S-1704).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private static function keep(array $before, array $after, User $user, string $document = 'invoices'): void
    {
        if ($before !== $after) {
            InvoiceDesignVersion::query()->create(['document' => $document, 'options' => $before, 'created_by' => $user->id]);
        }
    }

    /** @return list<array{id: string, document: string, replaced_at: string, by: string|null, options: array<array-key, mixed>}> */
    private static function versions(): array
    {
        $versions = InvoiceDesignVersion::query()->orderByDesc('id')->limit(self::SHOWN)->get();
        $names = User::query()->whereKey($versions->pluck('created_by')->all())->pluck('name', 'id');

        return array_values($versions->map(fn (InvoiceDesignVersion $v): array => [
            'id' => $v->id, 'document' => $v->document, 'replaced_at' => $v->created_at->toIso8601String(), 'by' => is_string($name = $names[$v->created_by] ?? null) ? $name : null, 'options' => $v->options,
        ])->all());
    }

    private function storeQr(Request $request, FileStore $files, AuditLog $audit): void
    {
        $request->validate(['image' => ['required', 'file']]);
        $upload = $request->file('image');
        abort_unless($upload instanceof UploadedFile, 422);
        $user = $this->currentUser($request);
        // Stored outside the transaction: a refused file is audited and that entry stays.
        $file = $files->store($upload, 'payment_qr', $user, 'image');
        $this->changeQr($file->id, $audit, $user);
    }

    /** The code decides where money goes, so every change is traceable. */
    private function changeQr(?string $id, AuditLog $audit, User $user): void
    {
        DB::transaction(function () use ($id, $audit, $user): void {
            InvoiceDesign::query()->lockForUpdate()->first();
            $design = InvoiceDesign::current();
            $before = $design->options['payment_qr_file'] ?? null;
            $settings = app(Settings::class);
            $look = self::look($settings, $design);
            // An uploaded picture is used at once: nobody has to save the choice as well.
            $design->options = InvoiceDesign::clean([...$design->options, 'payment_qr_file' => $id, ...($id === null ? [] : ['payment_qr' => 'own'])]);
            $design->save();
            self::keep($look, self::look($settings, $design), $user);
            $audit->record('invoices.payment_qr_changed', null, ['changes' => ['from' => $before, 'to' => $id]], $user);
        });
    }

    /** @return array<string, mixed> */
    private static function data(Settings $settings): array
    {
        $design = InvoiceDesign::current();

        return [
            'layout' => self::layout($settings),
            ...array_fill_keys(['color', 'intro', 'outro', 'header_line', 'footer_line', ...array_keys(InvoiceDesign::CHOICES)], null),
            ...InvoiceDesign::clean($design->options),
            'columns' => InvoiceDesign::columns($design->options['columns'] ?? null),
            'fields' => $design->fieldList(),
            'documents' => array_combine(InvoiceDesign::DOCUMENTS, array_map(fn (string $document): array => [
                ...array_fill_keys(InvoiceDesign::OWN, null),
                ...self::ownLook($design, $document),
            ], InvoiceDesign::DOCUMENTS)),
            'looks' => app(DocumentLooks::class)->all(),
            'versions' => self::versions(),
        ];
    }

    /** @return array<string, list<mixed>> the rules of the choices of InvoiceDesign::OWN */
    public static function ownRules(): array
    {
        $choices = array_map(fn (array $values): array => ['nullable', Rule::in($values)], array_intersect_key(InvoiceDesign::CHOICES, array_flip(InvoiceDesign::OWN)));

        return ['color' => self::COLOR, 'header_line' => self::text(), 'footer_line' => self::text(), ...$choices];
    }

    /** @return list<mixed> the rules of a header or footer text */
    private static function text(): array
    {
        return ['nullable', 'string', 'max:'.InvoiceDesign::MAX_LINE, static function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && count(InvoiceDesign::lines($value)) > InvoiceDesign::MAX_LINES) {
                $fail(__('invoices:errors.lines', ['count' => InvoiceDesign::MAX_LINES]));
            }
        }];
    }

    private function save(Request $request, Settings $settings, AuditLog $audit, User $user): void
    {
        $choices = array_map(fn (array $values): array => ['nullable', Rule::in($values)], InvoiceDesign::CHOICES);
        $request->validate(['document' => ['sometimes', Rule::in(['invoices', ...InvoiceDesign::DOCUMENTS])]]);
        $document = $request->string('document', 'invoices')->toString();
        if ($document !== 'invoices') {
            $request->validate(['same' => ['required', 'boolean'], ...self::ownRules()]);
            $this->changeDocument($document, $request->boolean('same') ? null : $request->only(InvoiceDesign::OWN), [], $audit, $user);

            return;
        }
        $request->validate([
            'layout' => ['required', Rule::in(Seller::LAYOUTS)],
            'color' => self::COLOR,
            ...$choices,
            'columns' => ['required', 'list'],
            'columns.*' => ['distinct', Rule::in(InvoiceDesign::COLUMNS)],
            'intro' => ['nullable', 'string', 'max:'.InvoiceDesign::MAX_TEXT],
            'outro' => ['nullable', 'string', 'max:'.InvoiceDesign::MAX_TEXT],
            'header_line' => self::text(),
            'footer_line' => self::text(),
            'fields' => ['present', 'list', 'max:'.InvoiceDesign::MAX_FIELDS],
            'fields.*' => ['array:key,label,type,options,print'],
            'fields.*.key' => ['nullable', 'string', 'ulid', 'distinct:ignore_case'],
            'fields.*.label' => ['required', 'string', 'max:60'],
            'fields.*.type' => ['required', Rule::in(InvoiceDesign::FIELD_TYPES)],
            'fields.*.options' => ['required_if:fields.*.type,select', 'list', 'max:30'],
            'fields.*.options.*' => ['required', 'string', 'max:100'],
            'fields.*.print' => ['required', 'boolean'],
        ]);

        $fields = array_values(array_map(function (mixed $field): array {
            /** @var array{key?: string|null, label: string, type: string, options?: list<string>, print: bool|int|string} $field */
            return [
                'key' => strtolower($field['key'] ?? (string) Str::ulid()), 'label' => $field['label'], 'type' => $field['type'],
                'options' => $field['type'] === 'select' ? array_values(array_unique($field['options'] ?? [])) : [], 'print' => (bool) $field['print'],
            ];
        }, $request->array('fields')));

        DB::transaction(function () use ($request, $settings, $audit, $user, $fields): void {
            // Locked, so a save never writes back a payment code changed meanwhile.
            InvoiceDesign::query()->lockForUpdate()->first();
            $design = InvoiceDesign::current();
            $look = self::look($settings, $design);
            self::saveLayout($request->string('layout')->toString(), $settings, $user);
            $before = ['options' => $design->options, 'fields' => $design->fields];
            // The uploaded payment code stays: the form does not carry it.
            $design->options = InvoiceDesign::clean([...$request->only(['color', 'columns', 'intro', 'outro', 'header_line', 'footer_line', ...array_keys(InvoiceDesign::CHOICES)]), 'payment_qr_file' => $design->options['payment_qr_file'] ?? null]);
            $design->fields = $fields;
            $design->save();
            self::keep($look, self::look($settings, $design), $user);
            // The texts reach every invoice, so old and new are both traceable.
            $audit->record('invoices.design_changed', null, ['changes' => ['from' => $before, 'to' => ['options' => $design->options, 'fields' => $fields]]], $user);
        });
    }
}
