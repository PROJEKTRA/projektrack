<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Invoices\Domain\InvoiceDesign;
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
            'fields' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['label', 'type'], 'properties' => [
                'key' => ['type' => ['string', 'null']], 'label' => ['type' => 'string'], 'type' => ['type' => 'string', 'enum' => InvoiceDesign::FIELD_TYPES],
                'options' => ['type' => 'array', 'items' => ['type' => 'string']], 'print' => ['type' => 'boolean'],
            ]]],
        ],
    ];

    public function edit(Settings $settings): Response
    {
        return Inertia::render('Invoices::Design', ['design' => self::data($settings), 'choices' => ['layouts' => Seller::LAYOUTS, ...InvoiceDesign::CHOICES, 'columns' => InvoiceDesign::COLUMNS, 'field_types' => InvoiceDesign::FIELD_TYPES]]);
    }

    public function update(Request $request, Settings $settings, AuditLog $audit): RedirectResponse
    {
        $this->save($request, $settings, $audit, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('invoices:design.saved')]);

        return to_route('invoices.design.edit');
    }

    #[ApiOperation(summary: 'The look of the invoice document and the own fields.', scope: 'invoices:read', permission: 'core.settings.manage', response: self::SCHEMA, tag: 'invoices')]
    public function apiShow(Settings $settings): JsonResponse
    {
        return response()->json(self::data($settings));
    }

    #[ApiOperation(summary: 'Replace the look of the invoice document and the own fields. A field keeps its values on drafts when its key is sent back.', scope: 'core:admin', permission: 'core.settings.manage', response: self::SCHEMA, request: self::SCHEMA, tag: 'invoices')]
    public function apiUpdate(Request $request, Settings $settings, AuditLog $audit): JsonResponse
    {
        $this->save($request, $settings, $audit, $this->currentUser($request));

        return response()->json(self::data($settings));
    }

    /** @return array<string, mixed> */
    private static function data(Settings $settings): array
    {
        $design = InvoiceDesign::current();
        $layout = $settings->get('invoices.design');

        return [
            'layout' => is_string($layout) ? $layout : 'classic',
            ...array_fill_keys(['color', 'intro', 'outro', ...array_keys(InvoiceDesign::CHOICES)], null),
            ...InvoiceDesign::clean($design->options),
            'columns' => InvoiceDesign::columns($design->options['columns'] ?? null),
            'fields' => $design->fieldList(),
        ];
    }

    private function save(Request $request, Settings $settings, AuditLog $audit, User $user): void
    {
        $choices = array_map(fn (array $values): array => ['nullable', Rule::in($values)], InvoiceDesign::CHOICES);
        $request->validate([
            'layout' => ['required', Rule::in(Seller::LAYOUTS)],
            'color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}\z/'],
            ...$choices,
            'columns' => ['required', 'list'],
            'columns.*' => ['distinct', Rule::in(InvoiceDesign::COLUMNS)],
            'intro' => ['nullable', 'string', 'max:'.InvoiceDesign::MAX_TEXT],
            'outro' => ['nullable', 'string', 'max:'.InvoiceDesign::MAX_TEXT],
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
            $layout = $request->string('layout')->toString();
            $settings->save('invoices', [...$settings->values('invoices'), 'design' => $layout === 'classic' ? null : $layout], $user);

            $design = InvoiceDesign::current();
            $before = ['options' => $design->options, 'fields' => $design->fields];
            $design->options = InvoiceDesign::clean($request->only(['color', 'columns', 'intro', 'outro', ...array_keys(InvoiceDesign::CHOICES)]));
            $design->fields = $fields;
            $design->save();
            // The texts reach every invoice, so old and new are both traceable.
            $audit->record('invoices.design_changed', null, ['changes' => ['from' => $before, 'to' => ['options' => $design->options, 'fields' => $fields]]], $user);
        });
    }
}
