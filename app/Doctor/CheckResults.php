<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Doctor;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The last result of a scheduled check, kept in the database for the doctor:
 * clearing the cache or deploying must not hide a failure (BL-031).
 */
final class CheckResults
{
    /** @param array<string, mixed> $result */
    public function put(string $key, array $result): void
    {
        DB::table('check_results')->upsert([['check_key' => $key, 'result' => json_encode($result, JSON_THROW_ON_ERROR), 'checked_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s')]], ['check_key'], ['result', 'checked_at']);
    }

    /** @return array{result: array<array-key, mixed>, at: CarbonImmutable}|null */
    public function get(string $key): ?array
    {
        $row = DB::table('check_results')->where('check_key', $key)->first(['result', 'checked_at']);
        if ($row === null || ! is_string($row->result) || ! is_string($row->checked_at)) {
            return null;
        }
        $result = json_decode($row->result, true);

        return is_array($result) ? ['result' => $result, 'at' => CarbonImmutable::parse($row->checked_at, 'UTC')] : null;
    }
}
