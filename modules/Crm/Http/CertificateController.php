<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Files\FileStore;
use App\Http\Controllers\Controller;
use App\I18n\UsStates;
use App\Models\StoredFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\ExemptionCertificate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sales tax exemption certificates of a customer (PRD-US-02): added and taken
 * away, never changed, so an issued invoice can be explained later.
 */
class CertificateController extends Controller
{
    private const array CERTIFICATE = ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'state' => ['type' => ['string', 'null']], 'number' => ['type' => 'string'], 'reason' => ['type' => 'string'], 'valid_from' => ['type' => 'string', 'format' => 'date'], 'valid_to' => ['type' => ['string', 'null'], 'format' => 'date'], 'file' => ['type' => 'boolean']]];

    public function store(Request $request, string $company, FileStore $files, AuditLog $audit): RedirectResponse
    {
        $this->add($request, $company, $files, $audit);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('crm:saved')]);

        return to_route('crm.companies.show', $company);
    }

    public function destroy(Request $request, string $company, string $certificate, FileStore $files, AuditLog $audit): RedirectResponse
    {
        $this->remove($request, $company, $certificate, $files, $audit);

        return to_route('crm.companies.show', $company);
    }

    public function file(string $company, string $certificate, FileStore $files): StreamedResponse
    {
        $id = ExemptionCertificate::query()->where('company_id', $company)->findOrFail($certificate)->file_id ?? abort(404);

        return $files->download(StoredFile::query()->findOrFail($id), false);
    }

    #[ApiOperation(summary: 'Sales tax exemption certificates of a customer.', scope: 'crm:read', permission: 'crm.view', response: ['type' => 'object', 'properties' => ['data' => ['type' => 'array', 'items' => self::CERTIFICATE]]], tag: 'crm')]
    public function apiIndex(string $company): JsonResponse
    {
        return response()->json(['data' => self::of(Company::query()->findOrFail($company)->id)]);
    }

    #[ApiOperation(summary: 'The file of a sales tax exemption certificate, 404 when none was put on file.', scope: 'crm:read', permission: 'crm.view', response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], tag: 'crm', notFound: true)]
    public function apiFile(string $company, string $certificate, FileStore $files): StreamedResponse
    {
        return $this->file($company, $certificate, $files);
    }

    #[ApiOperation(summary: 'Put a sales tax exemption certificate on file, with a PDF or image as multipart/form-data. Without a state it counts in every state.', scope: 'crm:write', permission: 'crm.tax_profile.manage', response: self::CERTIFICATE, request: ['type' => 'object', 'required' => ['number', 'reason', 'valid_from'], 'properties' => ['state' => ['type' => ['string', 'null']], 'number' => ['type' => 'string'], 'reason' => ['type' => 'string'], 'valid_from' => ['type' => 'string', 'format' => 'date'], 'valid_to' => ['type' => ['string', 'null'], 'format' => 'date'], 'file' => ['type' => 'string', 'contentMediaType' => 'application/octet-stream']]], status: 201, tag: 'crm')]
    public function apiStore(Request $request, string $company, FileStore $files, AuditLog $audit): JsonResponse
    {
        return response()->json(self::row($this->add($request, $company, $files, $audit)), 201);
    }

    #[ApiOperation(summary: 'Take a certificate off file; issued invoices stay as they are.', scope: 'crm:write', permission: 'crm.tax_profile.manage', response: ['type' => 'object', 'properties' => ['deleted' => ['type' => 'boolean']]], tag: 'crm')]
    public function apiDestroy(Request $request, string $company, string $certificate, FileStore $files, AuditLog $audit): JsonResponse
    {
        $this->remove($request, $company, $certificate, $files, $audit);

        return response()->json(['deleted' => true]);
    }

    /** @return list<array<string, mixed>> */
    public static function of(string $companyId): array
    {
        return array_values(ExemptionCertificate::query()->where('company_id', $companyId)->orderByDesc('valid_from')->orderBy('id')->limit(200)->get()->map(self::row(...))->all());
    }

    /** @return array<string, mixed> */
    private static function row(ExemptionCertificate $c): array
    {
        return [...$c->only(['id', 'state', 'number', 'reason']), 'valid_from' => $c->valid_from->toDateString(), 'valid_to' => $c->valid_to?->toDateString(), 'file' => $c->file_id !== null];
    }

    private function add(Request $request, string $company, FileStore $files, AuditLog $audit): ExemptionCertificate
    {
        $model = Company::query()->findOrFail($company);
        $request->validate([
            'state' => ['nullable', 'string', Rule::in(array_keys(UsStates::NAMES))], 'number' => ['required', 'string', 'max:60'], 'reason' => ['required', 'string', 'max:191'],
            'valid_from' => ['required', 'date_format:Y-m-d'], 'valid_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:valid_from'], 'file' => ['nullable', 'file'],
        ]);
        $user = $this->currentUser($request);
        $upload = $request->file('file');
        $text = fn (string $key): ?string => $request->filled($key) ? $request->string($key)->toString() : null;
        $values = ['state' => $text('state'), 'number' => $text('number'), 'reason' => $text('reason'), 'valid_from' => $text('valid_from'), 'valid_to' => $text('valid_to')];

        return DB::transaction(function () use ($model, $values, $upload, $files, $audit, $user): ExemptionCertificate {
            $file = $upload instanceof UploadedFile ? $files->store($upload, 'certificates', $user)->id : null;
            $certificate = ExemptionCertificate::query()->create([...$values, 'company_id' => $model->id, 'file_id' => $file]);
            $audit->record('crm.certificate.added', $certificate, ['company' => $model->number, 'state' => $certificate->state, 'valid_from' => $certificate->valid_from->toDateString(), 'valid_to' => $certificate->valid_to?->toDateString()], $user);

            return $certificate;
        });
    }

    private function remove(Request $request, string $company, string $id, FileStore $files, AuditLog $audit): void
    {
        $user = $this->currentUser($request);
        DB::transaction(function () use ($company, $id, $files, $audit, $user): void {
            $certificate = ExemptionCertificate::query()->where('company_id', $company)->lockForUpdate()->findOrFail($id);
            $file = $certificate->file_id;
            $audit->record('crm.certificate.removed', $certificate, ['state' => $certificate->state], $user);
            $certificate->delete();
            if ($file !== null) {
                $files->delete(StoredFile::query()->findOrFail($file), $user);
            }
        });
    }
}
