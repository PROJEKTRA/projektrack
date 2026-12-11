<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Quotes\Contracts\QuoteMaterial;

final class PastQuotes implements QuoteMaterial
{
    private const int MAX = 200;

    public function __construct(private readonly CompanyDirectory $companies, private readonly TenantContext $tenant) {}

    public function about(string $quoteId): ?array
    {
        $quote = Quote::query()->find($quoteId);

        return $quote === null ? null : [
            'title' => $quote->title, 'company' => $this->companies->names([$quote->company_id])[$quote->company_id] ?? '',
            'locale' => $this->companies->billing($quote->company_id, now()->toDateString())['document_locale'] ?? $this->tenant->current()->default_locale,
        ];
    }

    public function past(): array
    {
        return array_values(Quote::query()->whereHas('versions', fn (Builder $q) => $q->where('status', '!=', 'draft'))->orderByDesc('number')->limit(self::MAX)->get()
            ->map(fn (Quote $q): array => ['value' => $q->id, 'text' => "{$q->number} {$q->title}"])->all());
    }

    public function content(string $quoteId): ?array
    {
        $quote = Quote::query()->find($quoteId);
        $version = $quote?->lastSent();

        return $quote === null || $version === null ? null : [
            'title' => $quote->title, 'company' => $this->companies->names([$quote->company_id])[$quote->company_id] ?? '', 'project_id' => $quote->project_id,
            'lines' => array_values($version->lines()->get()->map(fn (QuoteLine $l): array => ['kind' => $l->kind, 'description' => $l->description, 'quantity' => (string) (float) $l->quantity, 'unit' => $l->unit])->all()),
        ];
    }
}
