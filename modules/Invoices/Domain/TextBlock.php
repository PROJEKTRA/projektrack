<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A saved text for the opening, the closing or the internal note of a draft (S-1740).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $kind intro, closing or note
 * @property string $locale
 * @property string $name
 * @property string $body
 * @property string $created_by
 */
#[Fillable(['kind', 'locale', 'name', 'body', 'created_by'])]
class TextBlock extends Model
{
    use BelongsToTenant, HasUlids;

    public const array KINDS = ['intro', 'closing', 'note'];

    protected $table = 'invoice_text_blocks';

    /**
     * The blocks of a language, for the editor of a draft, by kind and name; at most 200.
     *
     * @return list<array{id: string, kind: string, locale: string, name: string, body: string}>
     */
    public static function forDraft(string $locale): array
    {
        $out = [];
        foreach (self::query()->where('locale', $locale)->orderBy('kind')->orderBy('name')->limit(200)->get() as $b) {
            $out[] = ['id' => $b->id, 'kind' => $b->kind, 'locale' => $b->locale, 'name' => $b->name, 'body' => $b->body];
        }

        return $out;
    }
}
