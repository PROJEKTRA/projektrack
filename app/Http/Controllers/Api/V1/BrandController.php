<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiOperation;
use App\Branding\Brand;
use App\Files\FileStore;
use App\Http\Controllers\Admin\BrandController as BrandPage;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * The brand of the company by API (S-1870), with the checks of the page.
 */
class BrandController extends Controller
{
    private const array FIELDS = [
        'product_name' => ['type' => ['string', 'null'], 'maxLength' => 60, 'description' => 'Empty: the name of the installation.'],
        'primary_color' => ['type' => ['string', 'null'], 'description' => 'Such as #0a4d8c.'],
        'email_sender_name' => ['type' => ['string', 'null'], 'maxLength' => 80],
        'logo_light' => ['type' => 'boolean', 'description' => 'The logo is made for a light ground.'],
        'help_address' => ['type' => ['string', 'null'], 'maxLength' => 500, 'description' => 'Own help: an https address or an e-mail address.'],
        'legal_notice_url' => ['type' => ['string', 'null'], 'maxLength' => 500, 'description' => 'https only.'],
        'privacy_url' => ['type' => ['string', 'null'], 'maxLength' => 500, 'description' => 'https only.'],
        'terms_url' => ['type' => ['string', 'null'], 'maxLength' => 500, 'description' => 'https only.'],
        'show_powered_by' => ['type' => 'boolean', 'description' => 'The line of the maker. Switching it off needs the Enterprise edition or the add-on "white_label"; otherwise 422.'],
    ];

    private const array RESPONSE = ['type' => 'object', 'required' => ['product_name', 'primary_color', 'email_sender_name', 'logo_light', 'help_address', 'legal_notice_url', 'privacy_url', 'terms_url', 'show_powered_by', 'logo', 'icon'], 'properties' => [...self::FIELDS, 'logo' => ['type' => 'boolean', 'description' => 'Whether there is an own one.'], 'icon' => ['type' => 'boolean']]];

    private const array FILE = ['type' => 'object', 'required' => ['file'], 'properties' => ['file' => ['type' => 'string', 'contentMediaType' => 'application/octet-stream']]];

    #[ApiOperation(summary: 'Name, color, sender of e-mails, own addresses, and whether there is an own logo and icon.', scope: 'core:admin', permission: 'core.branding.manage', response: self::RESPONSE)]
    public function show(Brand $brand): JsonResponse
    {
        $profile = $brand->profile();

        return response()->json([
            'product_name' => $profile?->product_name, 'primary_color' => $profile?->primary_color, 'email_sender_name' => $profile?->email_sender_name,
            'logo_light' => $profile !== null && $profile->logo_light, 'logo' => $profile?->logo_file_id !== null, 'icon' => $profile?->favicon_file_id !== null,
            'help_address' => $profile?->help_address, 'legal_notice_url' => $profile?->legal_notice_url, 'privacy_url' => $profile?->privacy_url, 'terms_url' => $profile?->terms_url,
            'show_powered_by' => $brand->current()['poweredBy'],
        ]);
    }

    #[ApiOperation(summary: 'Change the brand; what is left out stays as it is.', scope: 'core:admin', permission: 'core.branding.manage', response: self::RESPONSE, request: ['type' => 'object', 'properties' => self::FIELDS])]
    public function update(Request $request, Brand $brand, FileStore $files): JsonResponse
    {
        /** @var array{product_name?: string|null, primary_color?: string|null, email_sender_name?: string|null, logo_light?: bool, help_address?: string|null, legal_notice_url?: string|null, privacy_url?: string|null, terms_url?: string|null, show_powered_by?: bool} $values */
        $values = $request->validate(BrandPage::rules());
        if (is_string($values['primary_color'] ?? null)) {
            $values['primary_color'] = strtolower($values['primary_color']);
        }
        foreach (['logo_light', 'show_powered_by'] as $switch) {
            if (isset($values[$switch])) {
                $values[$switch] = $request->boolean($switch);
            }
        }
        BrandPage::keep($brand, $files, $this->currentUser($request), $values);

        return $this->show($brand);
    }

    #[ApiOperation(summary: 'Set the logo (multipart/form-data, field "file"), with the checks of the page. An earlier one is deleted.', scope: 'core:admin', permission: 'core.branding.manage', response: self::RESPONSE, request: self::FILE, requestType: 'multipart/form-data')]
    public function storeLogo(Request $request, Brand $brand, FileStore $files): JsonResponse
    {
        BrandPage::keep($brand, $files, $this->currentUser($request), [], ['logo' => self::file($request)], 'file');

        return $this->show($brand);
    }

    #[ApiOperation(summary: 'Set the icon of the browser tab, a square picture (multipart/form-data, field "file"). An earlier one is deleted.', scope: 'core:admin', permission: 'core.branding.manage', response: self::RESPONSE, request: self::FILE, requestType: 'multipart/form-data')]
    public function storeIcon(Request $request, Brand $brand, FileStore $files): JsonResponse
    {
        BrandPage::keep($brand, $files, $this->currentUser($request), [], ['favicon' => self::file($request)], 'file');

        return $this->show($brand);
    }

    #[ApiOperation(summary: 'Delete the own logo.', scope: 'core:admin', permission: 'core.branding.manage', response: self::RESPONSE)]
    public function destroyLogo(Request $request, Brand $brand, FileStore $files): JsonResponse
    {
        BrandPage::keep($brand, $files, $this->currentUser($request), [], ['logo' => null]);

        return $this->show($brand);
    }

    #[ApiOperation(summary: 'Delete the own icon.', scope: 'core:admin', permission: 'core.branding.manage', response: self::RESPONSE)]
    public function destroyIcon(Request $request, Brand $brand, FileStore $files): JsonResponse
    {
        BrandPage::keep($brand, $files, $this->currentUser($request), [], ['favicon' => null]);

        return $this->show($brand);
    }

    private static function file(Request $request): UploadedFile
    {
        $request->validate(['file' => ['required', 'file']]);
        $file = $request->file('file');

        return $file instanceof UploadedFile ? $file : throw ValidationException::withMessages(['file' => __('validation.file', ['attribute' => 'file'])]);
    }
}
