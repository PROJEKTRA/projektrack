<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\Support\TableFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Clients from a CSV or spreadsheet file (S-1753, S-1795). The file is sent for the check and once more for the import, which
 * reads and checks it again: nothing the check answered is trusted.
 *
 * @phpstan-import-type Result from CompanyImport
 */
class CompanyImportController extends Controller
{
    /** The keys of CompanyImport::FIELDS, as an attribute takes constants only. */
    public const array FIELDS = ['name', 'legal_name', 'line1', 'line2', 'postal_code', 'city', 'region', 'country_code', 'vat_id', 'tax_number', 'tax_status', 'kind', 'document_locale', 'currency', 'payment_days', 'einvoice_format', 'leitweg_id', 'delivery_channel', 'first_name', 'last_name', 'email', 'phone'];

    private const array RESULT = ['type' => 'object', 'required' => ['rows', 'created', 'new', 'double', 'failed', 'stopped', 'tax_statuses', 'tax_assumed', 'columns', 'mapping', 'items'], 'properties' => [
        'rows' => ['type' => 'integer'], 'created' => ['type' => 'integer'], 'new' => ['type' => 'integer'], 'double' => ['type' => 'integer'], 'failed' => ['type' => 'integer'],
        'stopped' => ['type' => 'boolean', 'description' => 'An error stopped the import after some rows. The customers counted in "created" stay; send the file again to go on.'],
        'tax_statuses' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer'], 'description' => 'The number of new rows per tax status.'],
        'tax_assumed' => ['type' => 'integer', 'description' => 'New rows without a tax status in the file: domestic in the own country, a business abroad with a VAT ID.'],
        'columns' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The headings of the file.'],
        'mapping' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer'], 'description' => 'The column used for each field, counted from 0.'],
        'items' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['row', 'status', 'name', 'city', 'country_code', 'tax_status', 'tax_assumed', 'messages'], 'properties' => [
            'row' => ['type' => 'integer'], 'status' => ['type' => 'string', 'enum' => ['new', 'double', 'error']], 'name' => ['type' => 'string'], 'city' => ['type' => 'string'], 'country_code' => ['type' => 'string'], 'tax_status' => ['type' => 'string'], 'tax_assumed' => ['type' => 'boolean'], 'messages' => ['type' => 'array', 'items' => ['type' => 'string']],
        ]]],
    ]];

    /** @return Result */
    private function import(Request $request, CompanyImport $import): array
    {
        $request->validate([
            'file' => ['required', 'file', 'max:'.TableFile::MAX_KILOBYTES], 'preview' => ['sometimes', 'boolean'],
            'mapping' => ['sometimes', 'array:'.implode(',', array_keys(CompanyImport::FIELDS))], 'mapping.*' => ['nullable', 'integer', 'min:0', 'max:'.(TableFile::MAX_COLUMNS - 1)],
        ]);
        $file = $request->file('file');
        $mapping = null;
        if ($request->has('mapping')) {
            $mapping = [];
            foreach (array_keys(CompanyImport::FIELDS) as $field) {
                if ($request->filled("mapping.{$field}")) {
                    $mapping[$field] = $request->integer("mapping.{$field}");
                }
            }
        }
        $arguments = [$file instanceof UploadedFile ? (string) $file->get() : '', $mapping, $this->currentUser($request)];

        return $request->boolean('preview') ? $import->check(...$arguments) : $import->run(...$arguments);
    }

    public function store(Request $request, CompanyImport $import): RedirectResponse
    {
        $result = $this->import($request, $import);
        if ($request->boolean('preview')) {
            Inertia::flash('companyImport', $result);
        } elseif ($result['stopped']) {
            throw ValidationException::withMessages(['file' => __('crm:import.stopped', ['created' => $result['created']])]);
        } else {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('crm:import.done', ['created' => $result['created'], 'double' => $result['double'], 'failed' => $result['failed']])]);
        }

        return back();
    }

    #[ApiOperation(summary: 'Create customers from a CSV file in UTF-8 or the first sheet of an XLSX file (multipart/form-data field "file", at most 2 MB, 500 rows and 60 columns, the first row holds the headings). "mapping" names the column of each field, counted from 0; left out, columns whose heading is the name of a field are used. Each row is checked like a customer that is entered by hand, and what a row leaves open starts with the values of the form. The valid new rows are created, 50 at a time; faulty rows and customers known by name or VAT ID are left out and never changed. With "preview" set nothing is saved. Answers all counts and at most 100 rows of each kind. Needs crm.tax_profile.manage, and crm.contacts.manage for contacts.', scope: 'crm:write', permission: 'crm.manage', response: self::RESULT, request: ['type' => 'object', 'required' => ['file'], 'properties' => ['file' => ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], 'preview' => ['type' => 'boolean'], 'mapping' => ['type' => 'object', 'propertyNames' => ['enum' => self::FIELDS], 'additionalProperties' => ['type' => 'integer', 'minimum' => 0, 'maximum' => TableFile::MAX_COLUMNS - 1]]]], requestType: 'multipart/form-data', tag: 'crm')]
    public function apiStore(Request $request, CompanyImport $import): JsonResponse
    {
        $result = $this->import($request, $import);

        return response()->json([...$result, 'mapping' => (object) $result['mapping'], 'tax_statuses' => (object) $result['tax_statuses']]);
    }
}
