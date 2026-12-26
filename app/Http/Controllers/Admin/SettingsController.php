<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\I18n\Formats;
use App\I18n\TenantLanguages;
use App\Modules\ModuleRegistry;
use App\Settings\SettingDefinition;
use App\Settings\Settings;
use App\Users\OwnApproval;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin > Settings (S-0912): one form per component, rendered from the
 * settings schemas of the core and the enabled modules.
 */
class SettingsController extends Controller
{
    public function index(Request $request, Settings $settings, ModuleRegistry $registry, OwnApproval $own): Response
    {
        $groups = [];
        // Settings that cannot be switched on now, with the reason.
        $blocked = $own->alone($this->currentUser($request)) ? [] : [OwnApproval::SETTING => __('core:admin_settings.own_approval.not_alone')];

        foreach ($settings->definitions() as $component => $definitions) {
            $groups[] = [
                'component' => $component,
                'title' => $component === 'core'
                    ? __('core:admin_settings.core_title')
                    : __($registry->get($component)->nameString),
                'fields' => array_map(fn (SettingDefinition $definition): array => [...$this->field($definition, $settings), 'blocked' => $blocked[$definition->key()] ?? null], $definitions),
            ];
        }

        return Inertia::render('admin/Settings', ['groups' => $groups]);
    }

    public function update(Request $request, Settings $settings, string $component): RedirectResponse
    {
        abort_unless(array_key_exists($component, $settings->definitions()), 404);

        /** @var array<string, mixed> $input */
        $input = $request->except(['_token', '_method']);
        try {
            $settings->save($component, $input, $this->currentUser($request));
        } catch (ValidationException $e) {
            // Never flash a secret into the session with the other old input.
            $secrets = array_map(
                fn (SettingDefinition $definition): string => $definition->name,
                array_filter($settings->definitions()[$component], fn (SettingDefinition $definition): bool => $definition->secret),
            );

            return back()->withErrors($e->errors())->withInput($request->except([...$secrets, '_token', '_method']));
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:flash.settings_saved')]);

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    private function field(SettingDefinition $definition, Settings $settings): array
    {
        return [
            'name' => $definition->name,
            'type' => $definition->type,
            'label' => __($definition->label),
            'help' => $definition->help !== null ? __($definition->help) : null,
            'nullable' => $definition->nullable,
            'nullLabel' => $definition->nullLabel !== null ? __($definition->nullLabel) : null,
            // A secret never leaves the server; the form only learns whether one is set.
            'value' => $definition->secret ? null : $settings->get($definition->key()),
            'secret' => $definition->secret,
            'isSet' => $definition->secret && $settings->isSet($definition->key()),
            'minimum' => $definition->minimum,
            'maximum' => $definition->maximum,
            'maxLength' => $definition->maxLength,
            'options' => $this->options($definition),
        ];
    }

    /**
     * @return list<array{value: string|int|float|bool, label: string}>|null
     */
    private function options(SettingDefinition $definition): ?array
    {
        return match ($definition->options) {
            'languages' => app(TenantLanguages::class)->options(app(TenantLanguages::class)->forOrganization()),
            'formats' => array_map(
                fn (array $format): array => ['value' => $format['value'], 'label' => __('core:settings.profile.format_option', ['name' => $format['label'], 'example' => $format['example']])],
                app(Formats::class)->options(App::getLocale(), Formats::forOrganization()),
            ),
            'timezones' => app(Formats::class)->timezones(),
            default => $definition->enum === null ? null : array_map(
                fn (string|int|float|bool $value, int $index): array => [
                    'value' => $value,
                    'label' => isset($definition->enumLabels[$index]) ? __($definition->enumLabels[$index]) : (string) $value,
                ],
                $definition->enum,
                array_keys($definition->enum),
            ),
        };
    }
}
