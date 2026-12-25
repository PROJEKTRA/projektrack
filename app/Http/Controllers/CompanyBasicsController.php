<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers;

use App\I18n\Countries;
use App\I18n\Formats;
use App\I18n\TenantLanguages;
use App\Settings\CompanyBasics;
use App\Settings\SettingDefinition;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The basics of the company on one page: the first step of the setup (S-1787). */
class CompanyBasicsController extends Controller
{
    public function edit(CompanyBasics $basics, TenantLanguages $languages, Formats $formats): Response
    {
        return Inertia::render('admin/Basics', [
            'values' => $basics->values(),
            'locked' => $basics->locked(),
            'languages' => $languages->options($languages->forOrganization()),
            'timezones' => $formats->timezones(),
            'questions' => array_map(fn (SettingDefinition $d): array => [
                'name' => $d->name,
                'label' => __($d->label),
                'dated' => array_key_exists($d->name, $basics->dated()),
                'note' => $basics->dated()[$d->name] ?? null,
                'options' => array_map(fn (string|int|float|bool $value, int $i): array => ['value' => (string) $value, 'text' => (string) __($d->enumLabels[$i] ?? (string) $value)], $d->enum ?? [], array_keys($d->enum ?? [])),
            ], $basics->questions()),
            // What a country starts with, as at the sign-up; only a suggestion for the form.
            'suggestions' => collect(Countries::CODES)->mapWithKeys(fn (string $code): array => [$code => ['currency' => Countries::currency($code), 'timezone' => Countries::timezone($code)]]),
        ]);
    }

    public function update(Request $request, CompanyBasics $basics): RedirectResponse
    {
        /** @var array<string, mixed> $input */
        $input = $request->except(['_token', '_method']);
        $basics->change($input, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:flash.settings_saved')]);

        return to_route('setup');
    }
}
