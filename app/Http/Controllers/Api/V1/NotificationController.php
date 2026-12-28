<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Settings\NotificationSettingsController;
use App\I18n\Strings;
use App\Models\AppNotification;
use App\Notifications\AppNotice;
use App\Notifications\NotificationPreferences;
use App\Settings\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * The token user's notifications (S-0913, same data as the UI of S-0912).
 */
class NotificationController extends Controller
{
    private const array KINDS = ['type' => 'object', 'required' => ['mail', 'types'], 'properties' => ['mail' => ['type' => 'boolean', 'description' => 'Whether the company sends mails at all.'], 'types' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['type', 'label', 'mandatory', 'frequency'], 'properties' => ['type' => ['type' => 'string'], 'label' => ['type' => 'string'], 'mandatory' => ['type' => 'boolean'], 'frequency' => ['type' => 'string', 'enum' => NotificationPreferences::FREQUENCIES]]]]]];

    #[ApiOperation(
        summary: 'The newest 50 notifications of the token user, written in their language.',
        scope: 'core:read',
        response: [
            'type' => 'object',
            'required' => ['data'],
            'properties' => [
                'data' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'required' => ['id', 'type', 'message', 'read', 'created_at'],
                    'properties' => [
                        'id' => ['type' => 'string'],
                        'type' => ['type' => 'string'],
                        'message' => ['type' => 'string'],
                        'url' => ['type' => ['string', 'null']],
                        'read' => ['type' => 'boolean'],
                        'created_at' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                    ],
                ]],
            ],
        ],
    )]
    public function index(Request $request, Strings $strings): JsonResponse
    {
        $user = $this->currentUser($request);
        $data = AppNotification::query()
            ->where('user_id', $user->id)
            ->latest('created_at')
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (AppNotification $notification): array => [
                'id' => $notification->id,
                'type' => $notification->type,
                'message' => $strings->get($notification->data['message'], AppNotice::dated($notification->data['args'] ?? [], $user), $user->preferredLocale()),
                'url' => $notification->data['url'] ?? null,
                'read' => $notification->read_at !== null,
                'created_at' => $notification->created_at?->toIso8601String(),
            ])
            ->all();

        return response()->json(['data' => $data]);
    }

    #[ApiOperation(
        summary: 'Mark one notification of the token user as read.',
        scope: 'core:write',
        status: 204,
    )]
    public function read(Request $request, string $notification): Response
    {
        $item = AppNotification::query()->where('user_id', $this->currentUser($request)->id)->findOrFail($notification);
        $item->read_at ??= now();
        $item->save();

        return response()->noContent();
    }

    #[ApiOperation(
        summary: 'What the token user gets by mail: each kind at once ("instant"), in the daily summary ("digest") or not at all ("off"). A mandatory kind always comes by mail.',
        scope: 'core:read',
        response: self::KINDS,
    )]
    public function preferences(Request $request, NotificationPreferences $preferences, Settings $settings): JsonResponse
    {
        return response()->json([
            'mail' => $settings->get('core.email_notifications') === true,
            'types' => array_map(fn (array $type): array => ['type' => $type['type'], 'label' => __($type['label']), 'mandatory' => $type['mandatory'], 'frequency' => $type['frequency']], $preferences->of($this->currentUser($request))),
        ]);
    }

    #[ApiOperation(
        summary: 'Choose what the token user gets by mail; kinds that are left out stay as they are.',
        scope: 'core:write',
        request: ['type' => 'object', 'required' => ['frequency'], 'properties' => ['frequency' => ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'enum' => NotificationPreferences::FREQUENCIES], 'description' => 'By the kinds the list gives.']]],
        response: self::KINDS,
    )]
    public function prefer(Request $request, NotificationPreferences $preferences, AuditLog $audit, Settings $settings): JsonResponse
    {
        $user = $this->currentUser($request);
        $request->validate(['frequency' => ['required', 'array']]);
        // A kind by mistake must not look like one that was taken.
        if (array_diff(array_keys($request->array('frequency')), array_column($preferences->of($user), 'type')) !== []) {
            throw ValidationException::withMessages(['frequency' => __('validation.in', ['attribute' => 'frequency'])]);
        }
        NotificationSettingsController::keep($request, $user, $preferences, $audit);

        return $this->preferences($request, $preferences, $settings);
    }

    #[ApiOperation(
        summary: 'Mark every notification of the token user as read.',
        scope: 'core:write',
        response: ['type' => 'object', 'required' => ['marked'], 'properties' => ['marked' => ['type' => 'integer']]],
    )]
    public function readAll(Request $request): JsonResponse
    {
        $marked = AppNotification::query()
            ->where('user_id', $this->currentUser($request)->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['marked' => $marked]);
    }
}
