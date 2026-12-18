<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Notifications;

use App\Models\NotificationPreference;
use App\Models\User;
use App\Settings\Settings;

/**
 * How a user gets a notification type by e-mail (S-0912, PRD-CORE-07):
 * instant (the default, one e-mail at once), digest (one e-mail a day with all
 * unsent notices) or off. In-app notifications always arrive. An admin may
 * turn e-mail off for the organization (setting core.email_notifications).
 * Mandatory types are always e-mailed at once. Only digest and off are stored.
 */
final class NotificationPreferences
{
    public const string CHANNEL = 'mail';

    public const string INSTANT = 'instant';

    public const string DIGEST = 'digest';

    public const string OFF = 'off';

    /** @var list<string> */
    public const array FREQUENCIES = [self::INSTANT, self::DIGEST, self::OFF];

    public function __construct(
        private readonly NotificationTypes $types,
        private readonly Settings $settings,
    ) {}

    /** One e-mail at once for this notice. */
    public function wantsMail(User $user, string $type): bool
    {
        return $this->frequency($user, $type) === self::INSTANT;
    }

    /** What the user gets for the type, with the mandatory and organization rules applied. */
    public function frequency(User $user, string $type): string
    {
        if ($this->types->get($type)['mandatory'] ?? false) {
            return self::INSTANT;
        }

        if ($this->settings->get('core.email_notifications') !== true) {
            return self::OFF;
        }

        $stored = NotificationPreference::query()
            ->where('user_id', $user->id)
            ->where('type', $type)
            ->where('channel', self::CHANNEL)
            ->value('frequency');

        return is_string($stored) && in_array($stored, [self::DIGEST, self::OFF], true) ? $stored : self::INSTANT;
    }

    /**
     * Each type with the user's e-mail choice.
     *
     * @return list<array{type: string, label: string, mandatory: bool, mail: bool, frequency: string}>
     */
    public function of(User $user): array
    {
        $stored = NotificationPreference::query()
            ->where('user_id', $user->id)
            ->where('channel', self::CHANNEL)
            ->pluck('frequency', 'type')
            ->all();

        return array_map(function (array $type) use ($stored): array {
            $frequency = $type['mandatory'] ? self::INSTANT : (in_array($stored[$type['type']] ?? null, [self::DIGEST, self::OFF], true) ? $stored[$type['type']] : self::INSTANT);

            return [...$type, 'mail' => $frequency !== self::OFF, 'frequency' => $frequency];
        }, $this->types->all());
    }

    /**
     * Store the user's e-mail choice per type as on or off; mandatory and
     * unknown types are ignored.
     *
     * @param  array<string, bool>  $mail
     */
    public function save(User $user, array $mail): void
    {
        $this->saveFrequencies($user, array_map(fn (bool $on): string => $on ? self::INSTANT : self::OFF, $mail));
    }

    /**
     * Store the user's choice per type; mandatory and unknown types are
     * ignored. A row is written only where the choice changes, so its time is
     * the time of the choice (a digest never lists what was e-mailed before).
     *
     * @param  array<string, string>  $frequencies  type => instant, digest or off
     */
    public function saveFrequencies(User $user, array $frequencies): void
    {
        foreach ($this->types->all() as $type) {
            $frequency = $frequencies[$type['type']] ?? null;

            if ($type['mandatory'] || ! in_array($frequency, self::FREQUENCIES, true)) {
                continue;
            }

            $query = NotificationPreference::query()
                ->where('user_id', $user->id)
                ->where('type', $type['type'])
                ->where('channel', self::CHANNEL);

            if ($frequency === self::INSTANT) {
                $query->delete();

                continue;
            }

            $row = $query->first();

            if ($row === null) {
                NotificationPreference::query()->create([
                    'user_id' => $user->id,
                    'type' => $type['type'],
                    'channel' => self::CHANNEL,
                    'frequency' => $frequency,
                ]);
            } elseif ($row->frequency !== $frequency) {
                $row->update(['frequency' => $frequency]);
            }
        }
    }
}
