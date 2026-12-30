<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Admin;

use App\Branding\Brand;
use App\Files\FileStore;
use App\Http\Controllers\Controller;
use App\Licensing\EditionGate;
use App\Models\StoredFile;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Fluent;
use Illuminate\Validation\ConditionalRules;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin > Brand (S-0911): product name, logo, primary color and e-mail
 * sender name of the tenant. Empty values use the instance brand.
 */
class BrandController extends Controller
{
    /** Own addresses (S-1884). */
    private const array LINKS = ['help_address' => [], 'legal_notice_url' => self::LINK, 'privacy_url' => self::LINK, 'terms_url' => self::LINK];

    private const array LINK = ['nullable', 'string', 'max:500', 'url:https'];

    public function edit(Brand $brand, EditionGate $gate): Response
    {
        $profile = $brand->profile();

        return Inertia::render('admin/Brand', [
            'profile' => [
                'product_name' => $profile?->product_name,
                'primary_color' => $profile?->primary_color,
                'email_sender_name' => $profile?->email_sender_name,
                'logo_light' => $profile !== null && $profile->logo_light,
                'help_address' => $profile?->help_address,
                'legal_notice_url' => $profile?->legal_notice_url,
                'privacy_url' => $profile?->privacy_url,
                'terms_url' => $profile?->terms_url,
            ],
            // The switch for the line of the maker, only with the license for it (S-1884).
            'showPoweredBy' => $gate->whiteLabel() ? $brand->current()['poweredBy'] : null,
            'instanceName' => config()->string('brand.name'),
            'logoUrl' => $brand->logoUrl(),
            'faviconUrl' => $brand->faviconUrl(),
        ]);
    }

    public function update(Request $request, Brand $brand, FileStore $files): RedirectResponse
    {
        /** @var array{product_name?: string|null, primary_color?: string|null, email_sender_name?: string|null, help_address?: string|null, legal_notice_url?: string|null, privacy_url?: string|null, terms_url?: string|null} $valid */
        $valid = $request->validate([
            ...self::rules(),
            'logo' => ['nullable', 'file'],
            'remove_logo' => ['sometimes', 'boolean'],
            'favicon' => ['nullable', 'file'],
            'remove_favicon' => ['sometimes', 'boolean'],
        ]);

        $user = $this->currentUser($request);
        /** @var array{product_name?: string|null, primary_color?: string|null, email_sender_name?: string|null, logo_file_id?: string|null, favicon_file_id?: string|null, logo_light?: bool, help_address?: string|null, legal_notice_url?: string|null, privacy_url?: string|null, terms_url?: string|null, show_powered_by?: bool} $values */
        $values = [
            'product_name' => is_string($valid['product_name'] ?? null) ? trim($valid['product_name']) : null,
            'primary_color' => isset($valid['primary_color']) ? strtolower($valid['primary_color']) : null,
            'email_sender_name' => is_string($valid['email_sender_name'] ?? null) ? trim($valid['email_sender_name']) : null,
            ...array_intersect_key($valid, self::LINKS),
            ...($request->has('logo_light') ? ['logo_light' => $request->boolean('logo_light')] : []),
            ...($request->has('show_powered_by') ? ['show_powered_by' => $request->boolean('show_powered_by')] : []),
        ];

        $pictures = [];
        foreach (['logo', 'favicon'] as $kind) {
            $file = $request->file($kind);
            if ($file instanceof UploadedFile || $request->boolean("remove_{$kind}")) {
                $pictures[$kind] = $file instanceof UploadedFile ? $file : null;
            }
        }
        self::keep($brand, $files, $user, $values, $pictures);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:flash.brand_saved')]);

        return back();
    }

    /**
     * @param  array{product_name?: string|null, primary_color?: string|null, email_sender_name?: string|null, logo_file_id?: string|null, favicon_file_id?: string|null, logo_light?: bool, help_address?: string|null, legal_notice_url?: string|null, privacy_url?: string|null, terms_url?: string|null, show_powered_by?: bool}  $values  what is left out stays
     * @param  array{logo?: UploadedFile|null, favicon?: UploadedFile|null}  $pictures  null takes one away
     * @param  string|null  $field  where a refused picture is told, by default at its own name
     */
    public static function keep(Brand $brand, FileStore $files, User $user, array $values, array $pictures = [], ?string $field = null): void
    {
        $favicon = $pictures['favicon'] ?? null;
        if ($favicon !== null) {
            // A square image: a wide one would be squeezed in the tab, which is what this field is for.
            // Anything that is not an image is refused by the file store with its own message.
            $size = @getimagesize((string) $favicon->getRealPath());
            if ($size !== false && $size[0] !== $size[1]) {
                throw ValidationException::withMessages([$field ?? 'favicon' => __('core:brand.favicon_square')]);
            }
        }
        $profile = $brand->profile();
        $previous = ['logo' => $profile?->logo_file_id, 'favicon' => $profile?->favicon_file_id];

        // One step: a refused icon also takes back the logo stored with it (the store removes its file on rollback).
        DB::transaction(function () use ($files, $brand, $user, $pictures, $field, &$values): void {
            if (array_key_exists('logo', $pictures)) {
                $values['logo_file_id'] = $pictures['logo'] === null ? null : $files->store($pictures['logo'], 'logos', $user, $field ?? 'logo')->id;
            }
            if (array_key_exists('favicon', $pictures)) {
                $values['favicon_file_id'] = $pictures['favicon'] === null ? null : $files->store($pictures['favicon'], 'favicons', $user, $field ?? 'favicon')->id;
            }
            $brand->save($values, $user);
        });

        // A replaced or removed picture is deleted, content and record.
        foreach (array_keys($pictures) as $kind) {
            $old = $previous[$kind] === null ? null : StoredFile::query()->find($previous[$kind]);
            if ($old !== null) {
                $files->delete($old, $user);
            }
        }
    }

    /** @return array<string, list<string|ConditionalRules>> */
    public static function rules(): array
    {
        return [
            // No markup, Markdown or control and direction characters: names go into e-mails.
            'product_name' => ['nullable', 'string', 'max:60', 'not_regex:/[<>{}\[\]()*_`\\\\#|~!]|\p{C}/u'],
            'primary_color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}\z/'],
            'email_sender_name' => ['nullable', 'string', 'max:80', 'not_regex:/[<>{}\[\]()*_`\\\\#|~!"@]|\p{C}/u'],
            'logo_light' => ['sometimes', 'boolean'],
            ...self::LINKS,
            'help_address' => ['nullable', 'string', 'max:500', Rule::when(fn (Fluent $input): bool => str_contains($input->string('help_address')->value(), '://'), ['url:https'], ['email'])],
            'show_powered_by' => ['sometimes', 'boolean'],
        ];
    }
}
