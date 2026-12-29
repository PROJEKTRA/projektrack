<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Notes of a release in the languages of the company (S-2065). What is published is kept as it is; a correction is
 * a new version.
 *
 * @property string $id
 * @property string $release_id
 * @property int|null $version null for the draft
 * @property array<string, string> $texts by language
 * @property list<string> $tasks finished tasks that were offered for it
 * @property string|null $actor_id
 * @property CarbonInterface|null $published_at
 * @property CarbonInterface $updated_at
 */
#[Fillable(['release_id', 'version', 'texts', 'tasks', 'actor_id', 'published_at'])]
class ReleaseNote extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'product_release_notes';

    protected static function booted(): void
    {
        static::updating(fn (self $note) => $note->getOriginal('version') === null ?: throw new LogicException('Published notes are kept.'));
        static::deleting(fn (self $note) => $note->version === null ?: throw new LogicException('Published notes are kept.'));
    }

    protected function casts(): array
    {
        return ['texts' => 'array', 'tasks' => 'array', 'published_at' => 'datetime'];
    }
}
