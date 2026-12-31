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
use App\Models\StoredFile;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Modules\Crm\Domain\Company;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The logo of a customer: one image per customer, replaced or taken away,
 * with the same rules for type and size as the logo of the tenant.
 */
class CompanyLogoController extends Controller
{
    public function show(string $company, FileStore $files): StreamedResponse
    {
        $id = Company::query()->findOrFail($company)->logo_file_id ?? abort(404);
        $response = $files->download(StoredFile::query()->findOrFail($id), inline: true, name: 'logo');
        // Behind the sign-in; the URL carries the file, so a new logo is a new URL.
        $response->headers->set('Cache-Control', 'private, max-age=86400');

        return $response;
    }

    public function store(Request $request, string $company, FileStore $files, AuditLog $audit): RedirectResponse
    {
        $this->put($request, $company, $files, $audit);

        return to_route('crm.companies.show', $company);
    }

    public function destroy(Request $request, string $company, FileStore $files, AuditLog $audit): RedirectResponse
    {
        $this->remove($request, $company, $files, $audit);

        return to_route('crm.companies.show', $company);
    }

    #[ApiOperation(summary: 'The logo of a customer as a picture, 404 without one.', scope: 'crm:read', permission: 'crm.view', response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], tag: 'crm', notFound: true)]
    public function apiShow(string $company, FileStore $files): StreamedResponse
    {
        return $this->show($company, $files);
    }

    #[ApiOperation(summary: 'Put the logo of a customer, a PNG, JPEG or WebP image as multipart/form-data in the field logo. It replaces the one before.', scope: 'crm:write', permission: 'crm.manage', response: ['type' => 'object', 'properties' => ['logo' => ['type' => 'boolean']]], request: ['type' => 'object', 'required' => ['logo'], 'properties' => ['logo' => ['type' => 'string', 'contentMediaType' => 'application/octet-stream']]], tag: 'crm')]
    public function apiStore(Request $request, string $company, FileStore $files, AuditLog $audit): JsonResponse
    {
        $this->put($request, $company, $files, $audit);

        return response()->json(['logo' => true]);
    }

    #[ApiOperation(summary: 'Take the logo of a customer away.', scope: 'crm:write', permission: 'crm.manage', response: ['type' => 'object', 'properties' => ['logo' => ['type' => 'boolean']]], tag: 'crm')]
    public function apiDestroy(Request $request, string $company, FileStore $files, AuditLog $audit): JsonResponse
    {
        $this->remove($request, $company, $files, $audit);

        return response()->json(['logo' => false]);
    }

    /** The address of the logo for a page, or null. */
    public static function url(Company $company): ?string
    {
        return $company->logo_file_id === null ? null : route('crm.companies.logo.show', ['company' => $company->id, 'v' => $company->logo_file_id], false);
    }

    private function put(Request $request, string $company, FileStore $files, AuditLog $audit): void
    {
        // First the customer, so another tenant's one is missing whatever is sent.
        Company::query()->findOrFail($company);
        $request->validate(['logo' => ['required', 'file']]);
        $user = $this->currentUser($request);
        $upload = $request->file('logo');
        abort_unless($upload instanceof UploadedFile, 422);

        DB::transaction(function () use ($company, $upload, $files, $audit, $user): void {
            $model = Company::query()->lockForUpdate()->findOrFail($company);
            $previous = $model->logo_file_id;
            $model->logo_file_id = $files->store($upload, 'logos', $user, 'logo')->id;
            $model->save();
            $audit->record('crm.company.logo_set', $model, ['company' => $model->number], $user);
            $this->drop($previous, $files, $user);
        });
    }

    private function remove(Request $request, string $company, FileStore $files, AuditLog $audit): void
    {
        $user = $this->currentUser($request);

        DB::transaction(function () use ($company, $files, $audit, $user): void {
            $model = Company::query()->lockForUpdate()->findOrFail($company);
            $previous = $model->logo_file_id;
            if ($previous === null) {
                return;
            }
            $model->logo_file_id = null;
            $model->save();
            $audit->record('crm.company.logo_removed', $model, ['company' => $model->number], $user);
            $this->drop($previous, $files, $user);
        });
    }

    private function drop(?string $id, FileStore $files, User $user): void
    {
        $old = $id === null ? null : StoredFile::query()->find($id);
        if ($old !== null) {
            $files->delete($old, $user);
        }
    }
}
