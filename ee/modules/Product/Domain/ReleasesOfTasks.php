<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Models\ApiToken;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Support\Facades\Auth;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Work\Contracts\Releases;

/** Releases as the module Work sees them at a task (S-1933, ADR-0014). */
final class ReleasesOfTasks implements Releases
{
    public function __construct(private readonly TenantModules $modules, private readonly Access $access, private readonly ProjectDirectory $projects) {}

    public function shown(): bool
    {
        $viewer = Auth::user();

        // A token made for tasks does not read products.
        return $viewer instanceof User && $this->modules->isEnabled('product') && $this->access->may($viewer, 'product.view')
            && (! $viewer->currentAccessToken() instanceof ApiToken || $viewer->tokenCan('product:read'));
    }

    public function choices(string $projectId): array
    {
        $product = $this->productOf($projectId);
        if ($product === null || $product->state === 'closed') {
            return [];
        }

        return ReleasePlan::open($product);
    }

    public function sized(string $projectId): bool
    {
        return $this->shown() && $this->productOf($projectId)?->measure === 'sizes';
    }

    public function names(array $ids): array
    {
        $names = [];
        foreach ($ids === [] ? [] : Release::query()->whereIn('id', $ids)->get(Release::LISTED) as $release) {
            $names[$release->id] = $release->label();
        }

        return $names;
    }

    public function initiative(array $issueIds): ?array
    {
        $item = $this->shown() ? InitiativeItem::query()->whereIn('issue_id', $issueIds)->whereIn('initiative_id', Initiative::query()->select('id'))->first() : null;
        $initiative = $item === null ? null : Initiative::query()->find($item->initiative_id);

        return $initiative === null ? null : ['id' => $initiative->id, 'name' => $initiative->title, 'href' => route('product.initiatives.show', [$initiative->product_id, $initiative->id], false)];
    }

    public function idea(string $issueId): ?array
    {
        $idea = $this->shown() ? Idea::query()->where('issue_id', $issueId)->oldest('id')->first() : null;

        return $idea === null ? null : [
            'name' => $idea->title, 'votes' => IdeaVote::query()->where('idea_id', $idea->id)->count(), 'customers' => IdeaRequest::query()->where('idea_id', $idea->id)->distinct()->count('company_id'),
            'href' => route('product.ideas.show', [$idea->product_id, $idea->id], false),
        ];
    }

    public function order(string $projectId): ?array
    {
        $product = $this->shown() ? Product::query()->where('state', 'active')->whereIn('id', ProductProject::query()->where('project_id', $projectId)->select('product_id'))->first() : null;

        return $product === null ? null : ['name' => $product->name, 'href' => route('product.backlog.order', ['product' => $product->id, 'project' => $projectId], false)];
    }

    public function problem(string $releaseId, string $projectId): ?string
    {
        // Who may not see products is not told what release or product there is; a rule has nobody who asks.
        $viewer = Auth::user();
        if ($viewer instanceof User && ! ($this->access->may($viewer, 'product.view') && (Access::appMay($viewer, 'product:read') || Access::appMay($viewer, 'product:write')))) {
            return (string) __('work:errors.release');
        }
        $release = $this->modules->isEnabled('product') ? Release::query()->find($releaseId) : null;
        if ($release === null) {
            return (string) __('product:errors.release_unknown');
        }
        if ($this->productOf($projectId)?->id !== $release->product_id) {
            return (string) __('product:errors.release_foreign', ['project' => $this->projects->projects([$projectId])[$projectId]['name'] ?? '', 'product' => Product::query()->find($release->product_id)->name ?? '']);
        }

        return $release->open() && Product::query()->whereKey($release->product_id)->where('state', 'active')->exists() ? null : (string) __('product:errors.release_closed');
    }

    private function productOf(string $projectId): ?Product
    {
        $link = ProductProject::query()->where('project_id', $projectId)->first();

        return $link === null ? null : Product::query()->find($link->product_id);
    }
}
