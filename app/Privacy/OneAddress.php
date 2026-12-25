<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Privacy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Rows of exactly one e-mail address (S-1783). MySQL and MariaDB take an e for an é when they compare,
 * so what the database finds is compared again: a similar address belongs to somebody else.
 */
final class OneAddress
{
    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  literal-string  $column  named in the code, never by a request
     * @param  string  $email  in small letters
     * @return Collection<int, TModel> oldest first
     */
    public static function rows(Builder $query, string $column, string $email): Collection
    {
        $query->whereRaw("lower({$column}) = ?", [$email])->orderBy('id');

        $rows = [];
        foreach ($query->get() as $row) {
            $value = $row->getAttribute($column);
            if (is_string($value) && mb_strtolower($value) === $email) {
                $rows[] = $row;
            }
        }

        return new Collection($rows);
    }
}
