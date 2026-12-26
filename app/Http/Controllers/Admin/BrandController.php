<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Admin;

use App\Branding\Brand;
use App\Files\FileStore;
use App\Http\Controllers\Controller;
use App\Models\StoredFile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin > Brand (S-0911): product name, logo, primary color and e-mail
 * sender name of the tenant. Empty values use the instance brand.
 */
class BrandController extends Controller
{
    public function edit(Brand $brand): Response
    {
        $profile = $brand->profile();

        return Inertia::render('admin/Brand', [
            'profile' => [
                'product_name' => $profile?->product_name,
                'primary_color' => $profile?->primary_color,
                'email_sender_name' => $profile?->email_sender_name,
                'logo_light' => $profile !== null && $profile->logo_light,
            ],
            'instanceName' => config()->string('brand.name'),
            'logoUrl' => $brand->logoUrl(),
            'faviconUrl' => $brand->faviconUrl(),
        ]);
    }

    public function update(Request $request, Brand $brand, FileStore $files): RedirectResponse
    {
        /** @var array{product_name?: string|null, primary_color?: string|null, email_sender_name?: string|null} $valid */
        $valid = $request->validate([
            // No markup, Markdown or control and direction characters: names go into e-mails.
            'product_name' => ['nullable', 'string', 'max:60', 'not_regex:/[<>{}\[\]()*_`\\\\#|~!]|\p{C}/u'],
            'primary_color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}\z/'],
            'email_sender_name' => ['nullable', 'string', 'max:80', 'not_regex:/[<>{}\[\]()*_`\\\\#|~!"@]|\p{C}/u'],
            'logo' => ['nullable', 'file'],
            'remove_logo' => ['sometimes', 'boolean'],
            'logo_light' => ['sometimes', 'boolean'],
            'favicon' => ['nullable', 'file'],
            'remove_favicon' => ['sometimes', 'boolean'],
        ]);

        $user = $this->currentUser($request);
        /** @var array{product_name?: string|null, primary_color?: string|null, email_sender_name?: string|null, logo_file_id?: string|null, favicon_file_id?: string|null, logo_light?: bool} $values */
        $values = [
            'product_name' => is_string($valid['product_name'] ?? null) ? trim($valid['product_name']) : null,
            'primary_color' => isset($valid['primary_color']) ? strtolower($valid['primary_color']) : null,
            'email_sender_name' => is_string($valid['email_sender_name'] ?? null) ? trim($valid['email_sender_name']) : null,
            ...($request->has('logo_light') ? ['logo_light' => $request->boolean('logo_light')] : []),
        ];

        $favicon = $request->file('favicon');
        if ($favicon instanceof UploadedFile) {
            // A square image: a wide one would be squeezed in the tab, which is what this field is for.
            // Anything that is not an image is refused by the file store with its own message.
            $size = @getimagesize((string) $favicon->getRealPath());
            if ($size !== false && $size[0] !== $size[1]) {
                throw ValidationException::withMessages(['favicon' => __('core:brand.favicon_square')]);
            }
        }
        $logo = $request->file('logo');
        $previous = $brand->profile()?->logo_file_id;
        $previousFavicon = $brand->profile()?->favicon_file_id;

        // One step: a refused icon also takes back the logo stored with it (the store removes its file on rollback).
        DB::transaction(function () use ($files, $brand, $user, $logo, $favicon, $request, &$values): void {
            if ($logo instanceof UploadedFile) {
                $values['logo_file_id'] = $files->store($logo, 'logos', $user, 'logo')->id;
            } elseif ($request->boolean('remove_logo')) {
                $values['logo_file_id'] = null;
            }

            if ($favicon instanceof UploadedFile) {
                $values['favicon_file_id'] = $files->store($favicon, 'favicons', $user, 'favicon')->id;
            } elseif ($request->boolean('remove_favicon')) {
                $values['favicon_file_id'] = null;
            }

            $brand->save($values, $user);
        });

        // A replaced or removed logo is deleted, content and record.
        if ($previous !== null && array_key_exists('logo_file_id', $values) && $values['logo_file_id'] !== $previous) {
            $old = StoredFile::query()->find($previous);
            if ($old !== null) {
                $files->delete($old, $user);
            }
        }
        if ($previousFavicon !== null && array_key_exists('favicon_file_id', $values) && $values['favicon_file_id'] !== $previousFavicon) {
            $old = StoredFile::query()->find($previousFavicon);
            if ($old !== null) {
                $files->delete($old, $user);
            }
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:flash.brand_saved')]);

        return back();
    }
}
