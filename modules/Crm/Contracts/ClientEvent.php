<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Contracts;

use Carbon\CarbonImmutable;

/** One thing that happened with a client (S-1834). */
final readonly class ClientEvent
{
    /**
     * @param  string  $day  of the company, Y-m-d
     * @param  string  $order  puts events of one day in order, the latest is the greatest
     * @param  string  $text  id of a string
     * @param  array<string, string|int>  $args
     * @param  string  $route  name of the page or the file it leads to
     * @param  array<int|string, string>  $to
     * @param  bool  $file  whether that is a file and no page
     */
    public function __construct(public string $day, public string $order, public string $text, public array $args, public string $route, public array $to, public bool $file = false, public ?int $minor = null, public ?string $currency = null) {}

    /**
     * The day and the order of a moment stored in UTC.
     *
     * @return array{0: string, 1: string}
     */
    public static function at(mixed $moment, string $timezone): array
    {
        $utc = is_string($moment) ? $moment : '';

        return [CarbonImmutable::parse($utc, 'UTC')->setTimezone($timezone)->toDateString(), $utc];
    }
}
