<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\SQLiteConnection;

/**
 * Text in a column, whatever the case, with "%" and "_" as plain characters.
 * Every database but SQLite takes the backslash for that by itself.
 */
final class Contains
{
    /**
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @param  'title'|'description'|'body'|'value_string'|'name'|'number'  $column  raw SQL stays literal
     * @param  bool  $whole  the text is all there is in the column
     */
    public static function where(Builder $query, string $column, string $text, bool $whole = false): void
    {
        $like = addcslashes($text, '%_\\');
        $like = $whole ? $like : "%{$like}%";
        if ($query->getConnection() instanceof SQLiteConnection) {
            match ($column) {
                'title' => $query->whereRaw("title like ? escape '\\'", [$like]),
                'description' => $query->whereRaw("description like ? escape '\\'", [$like]),
                'body' => $query->whereRaw("body like ? escape '\\'", [$like]),
                'value_string' => $query->whereRaw("value_string like ? escape '\\'", [$like]),
                'name' => $query->whereRaw("name like ? escape '\\'", [$like]),
                'number' => $query->whereRaw("number like ? escape '\\'", [$like]),
            };
        } else {
            $query->whereLike($column, $like);
        }
    }
}
