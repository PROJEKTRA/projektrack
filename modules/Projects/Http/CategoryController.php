<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\I18n\TenantLanguages;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Projects\Domain\Categories;
use Modules\Projects\Domain\WorkPackage;

/** The service categories of the company and their tax class (S-1829): the rights of the settings. */
class CategoryController extends Controller
{
    private const array SCHEMA = [
        'type' => 'object',
        'required' => ['categories'],
        'properties' => ['categories' => ['type' => 'array', 'maxItems' => Categories::MAX, 'items' => ['type' => 'object', 'properties' => [
            'key' => ['type' => ['string', 'null']], 'name' => ['type' => ['string', 'null'], 'maxLength' => 60], 'names' => ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'maxLength' => 60]],
            'hidden' => ['type' => 'boolean'], 'rate_class' => ['type' => 'string', 'enum' => ['standard', 'reduced', 'goods']],
        ]]]],
    ];

    public function __construct(private readonly Categories $categories, private readonly TenantContext $tenant, private readonly TenantLanguages $languages) {}

    public function edit(): Response
    {
        return Inertia::render('Projects::Categories', [
            // "text" is what a category without a name of its own is called.
            'categories' => array_map(fn (array $c): array => [...$c, 'names' => (object) $c['names'], 'text' => in_array($c['key'], WorkPackage::CATEGORIES, true) ? __("projects:category.{$c['key']}") : null], array_values($this->categories->all())),
            'classes' => Categories::classes($this->tenant->current()->country_code),
            'languages' => $this->languages->options(),
            'max' => Categories::MAX,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $this->categories->save($this->data($request), $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('projects:saved')]);

        return to_route('projects.categories.edit');
    }

    #[ApiOperation(summary: 'The service categories of the company in their order (S-1829). "key" is what a work package keeps; "name" is null where the name that ships is used, "names" holds other names for single languages. "rate_class" is the tax class invoice lines made from time of the category get.', scope: 'projects:read', response: self::SCHEMA, tag: 'projects')]
    public function apiShow(): JsonResponse
    {
        return response()->json(['categories' => array_map(fn (array $c): array => [...$c, 'names' => (object) $c['names']], array_values($this->categories->all()))]);
    }

    #[ApiOperation(summary: 'Replace the service categories: the order sent is the order shown, a category is named by its key, one without a key is new. One that ships or that work packages use can be hidden but not left out. Only tax classes the country of the company knows are taken. Issued invoices and approved reports stay as they are.', scope: 'core:admin', permission: 'core.settings.manage', response: self::SCHEMA, request: self::SCHEMA, tag: 'projects', invalid: true)]
    public function apiUpdate(Request $request): JsonResponse
    {
        $this->categories->save($this->data($request), $this->currentUser($request));

        return $this->apiShow();
    }

    /** @return list<array{key: string|null, name: string|null, names: array<string, string>, hidden: bool, rate_class: string}> */
    private function data(Request $request): array
    {
        $request->validate([
            'categories' => ['required', 'list', 'max:'.Categories::MAX],
            'categories.*' => ['array:key,name,names,hidden,rate_class'],
            'categories.*.key' => ['nullable', 'string', 'max:32', 'distinct:strict'],
            'categories.*.name' => ['nullable', 'string', 'max:60'],
            'categories.*.names' => ['nullable', 'array:'.implode(',', array_column($this->languages->options(), 'value'))],
            'categories.*.names.*' => ['nullable', 'string', 'max:60'],
            'categories.*.hidden' => ['sometimes', 'boolean'],
            'categories.*.rate_class' => ['sometimes', Rule::in(Categories::classes($this->tenant->current()->country_code))],
        ]);
        $text = fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;

        return array_values(array_map(function (mixed $row) use ($text): array {
            $row = is_array($row) ? $row : [];
            $names = [];
            foreach (is_array($row['names'] ?? null) ? $row['names'] : [] as $locale => $name) {
                if (($name = $text($name)) !== null) {
                    $names[(string) $locale] = $name;
                }
            }

            return [
                'key' => $text($row['key'] ?? null), 'name' => $text($row['name'] ?? null), 'names' => $names,
                'hidden' => filter_var($row['hidden'] ?? false, FILTER_VALIDATE_BOOL), 'rate_class' => $text($row['rate_class'] ?? null) ?? 'standard',
            ];
        }, $request->array('categories')));
    }
}
