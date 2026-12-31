<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use App\Figures\Figure;
use App\Figures\FigureList;
use App\Figures\FigureSource;
use App\Models\User;
use App\Tenancy\TenantContext;

/** The utilization in the list of all figures (S-1919, S-2044): of the person who asks, of nobody else. */
final readonly class OwnFigures implements FigureSource
{
    private const array FIGURES = [
        'available_minutes' => ['minutes', 'available_minutes'],
        'customer_minutes' => ['minutes', 'customer_minutes'],
        'booked_percent' => ['percent', 'booked_percent'],
        'utilization' => ['percent', 'utilization_percent'],
    ];

    public function __construct(private Utilization $utilization, private TenantContext $tenant) {}

    public static function addTo(FigureList $list): void
    {
        foreach (self::FIGURES as $key => [$unit]) {
            $list->add('timesheets', self::class, new Figure($key, $unit, ['person', 'month'], ['timesheets.view'], ['timesheets:read']));
        }
    }

    public function rows(array $keys, bool $people, array $periods, User $user): array
    {
        $today = now($this->tenant->current()->timezone)->toDateString();

        return array_map(function (array $period) use ($keys, $user, $today): array {
            if ($period[0] > $today) {
                // Of a month that has not begun nothing is counted, as of the rest of the one that runs.
                return [];
            }
            $own = $this->utilization->of([$user->id], ...$period)[$user->id];

            return array_map(fn (string $key): array => ['figure' => $key, 'of' => ['person' => ['id' => $user->id, 'name' => $user->name]], 'currency' => null, 'value' => $own[self::FIGURES[$key][1]] ?? null, 'missing' => 0], $keys);
        }, $periods);
    }
}
