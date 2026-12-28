<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\I18n\StringCatalog;
use App\I18n\StringEditor;
use App\I18n\TenantLanguages;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin > Languages > Texts (S-0918): search the strings of one language and
 * replace any of them with the tenant's own text. Every route requires
 * core.strings.customize; legal notices also tax.legal_notice.override.
 */
class StringController extends Controller
{
    public function index(Request $request, StringEditor $editor, TenantLanguages $languages, string $locale): Response
    {
        [$filters, $result] = self::found($request, $editor, $locale);
        $locale = $languages->knownLocale($locale);

        return Inertia::render('admin/Strings', [
            'language' => [
                'locale' => $locale,
                'name' => $languages->label($locale),
                'direction' => $languages->locales()->direction($locale),
            ],
            'filters' => $filters,
            ...$result,
        ]);
    }

    /** @return array{array{q: string, component: string, filter: string}, array{rows: list<array{identifier: string, component: string, source: string, original: string|null, override: string|null, needs_review: bool, source_changed: bool, protected: bool}>, total: int, page: int, pages: int, components: list<string>}} what was asked for, and one page of it */
    public static function found(Request $request, StringEditor $editor, string $locale): array
    {
        $request->validate([
            'q' => ['nullable', 'string', 'max:200'],
            'component' => ['nullable', 'string', 'max:41'],
            'filter' => ['nullable', Rule::in(StringEditor::FILTERS)],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $filters = [
            'q' => $request->string('q')->toString(),
            'component' => $request->string('component')->toString(),
            'filter' => $request->string('filter', 'all')->toString(),
        ];

        return [$filters, LanguageController::refusalsAsErrors(fn () => $editor->search(
            $locale,
            $filters['q'],
            $filters['component'],
            $filters['filter'],
            $request->integer('page', 1),
        ))];
    }

    /** Replace one string with the tenant's own text. */
    public function update(Request $request, StringEditor $editor, string $locale): RedirectResponse
    {
        self::kept($request, $editor, $locale, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:strings.saved')]);

        return back();
    }

    public static function kept(Request $request, StringEditor $editor, string $locale, User $user): void
    {
        $request->validate([
            'identifier' => ['required', 'string', 'max:160', 'regex:'.StringCatalog::IDENTIFIER],
            'value' => ['required', 'string'],
        ]);

        LanguageController::refusalsAsErrors(fn () => $editor->save(
            $locale,
            $request->string('identifier')->toString(),
            $request->string('value')->toString(),
            $user,
        ));
    }

    /** Remove the tenant's text, so the shipped one applies again. */
    public function destroy(Request $request, StringEditor $editor, string $locale): RedirectResponse
    {
        self::shipped($request, $editor, $locale, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:strings.reset_done')]);

        return back();
    }

    /** The shipped text again. */
    public static function shipped(Request $request, StringEditor $editor, string $locale, User $user): void
    {
        $request->validate([
            'identifier' => ['required', 'string', 'max:160', 'regex:'.StringCatalog::IDENTIFIER],
        ]);

        LanguageController::refusalsAsErrors(fn () => $editor->reset($locale, $request->string('identifier')->toString(), $user));
    }
}
