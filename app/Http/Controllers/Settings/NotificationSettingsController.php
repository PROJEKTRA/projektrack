<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Settings;

use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\NotificationPreferences;
use App\Settings\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings > Notifications (S-0912, PRD-CORE-07): e-mail instant, in the daily
 * digest or off per notification type.
 */
class NotificationSettingsController extends Controller
{
    public function edit(Request $request, NotificationPreferences $preferences, Settings $settings): Response
    {
        $types = array_map(fn (array $type): array => [...$type, 'label' => __($type['label'])], $preferences->of($this->currentUser($request)));

        return Inertia::render('settings/Notifications', [
            'types' => $types,
            // The organization may have turned e-mail off for everything but security notices.
            'emailEnabled' => $settings->get('core.email_notifications') === true,
        ]);
    }

    public function update(Request $request, NotificationPreferences $preferences, AuditLog $audit): RedirectResponse
    {
        self::keep($request, $this->currentUser($request), $preferences, $audit);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:flash.settings_saved')]);

        return back();
    }

    /** What is left out stays as it is; also for the API. */
    public static function keep(Request $request, User $user, NotificationPreferences $preferences, AuditLog $audit): void
    {
        /** @var array{mail?: array<string, mixed>, frequency?: array<string, string>} $valid */
        $valid = $request->validate([
            'mail' => ['sometimes', 'array'],
            'mail.*' => ['boolean'],
            'frequency' => ['sometimes', 'array'],
            'frequency.*' => ['string', Rule::in(NotificationPreferences::FREQUENCIES)],
        ]);

        $mail = [];
        foreach ($valid['mail'] ?? [] as $type => $on) {
            $mail[(string) $type] = filter_var($on, FILTER_VALIDATE_BOOLEAN);
        }
        $preferences->save($user, $mail);
        $preferences->saveFrequencies($user, $valid['frequency'] ?? []);

        // Which types the user now gets by e-mail, and which in the digest; types only, no content.
        $types = $preferences->of($user);
        $digest = array_column(array_values(array_filter($types, fn (array $type): bool => $type['frequency'] === NotificationPreferences::DIGEST)), 'type');
        $audit->record('notifications.preferences_changed', $user, [
            'mail_off' => array_column(array_values(array_filter($types, fn (array $type): bool => ! $type['mail'])), 'type'),
            ...($digest === [] ? [] : ['digest' => $digest]),
        ]);
    }
}
