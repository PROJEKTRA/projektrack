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

/**
 * A wish for a product, before it is work (S-1941).
 *
 * @property string $id
 * @property string $product_id
 * @property string $title
 * @property string|null $description
 * @property string $state
 * @property string $author_id
 * @property string|null $answer everybody who asked reads it
 * @property string|null $internal_note stays with those who decide
 * @property string|null $issue_id the task or epic it became
 * @property string|null $initiative_id the initiative it became
 * @property string|null $company_id the customer who sent it from the portal; never set for an idea of the team (S-2071)
 * @property bool $outside whether every customer in the portal sees it
 * @property string|null $outside_title what they read instead of the title
 * @property CarbonInterface $created_at
 */
#[Fillable(['product_id', 'title', 'description', 'state', 'author_id', 'answer', 'internal_note', 'issue_id', 'initiative_id', 'company_id', 'outside', 'outside_title'])]
class Idea extends Model
{
    use BelongsToTenant, HasUlids;

    public const array STATES = ['new', 'considered', 'planned', 'done', 'declined'];

    protected $table = 'product_ideas';

    /** Whether a customer reads its state and answer in the portal. */
    public function isReadOutside(): bool
    {
        return $this->outside || $this->company_id !== null;
    }

    /**
     * The title a customer may read: the inner one is for the customer who sent the idea, or whom the team named on its
     * own; everybody else knows only the one for outside. Null when there is none.
     */
    public function titleFor(?string $companyId, bool $voted): ?string
    {
        return $this->company_id === $companyId || ($this->company_id === null && ! $voted) ? $this->title : $this->outside_title;
    }

    protected function casts(): array
    {
        return ['outside' => 'boolean'];
    }
}
