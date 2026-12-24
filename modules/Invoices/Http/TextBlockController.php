<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Modules\Invoices\Domain\TextBlock;

/** Saved texts for the opening, the closing and the internal note of a draft (S-1740). Inserting is a copy made in the editor. */
class TextBlockController extends Controller
{
    private const array ITEM = ['type' => 'object', 'required' => ['id', 'kind', 'locale', 'name', 'body'], 'properties' => ['id' => ['type' => 'string'], 'kind' => ['type' => 'string', 'enum' => TextBlock::KINDS], 'locale' => ['type' => 'string'], 'name' => ['type' => 'string', 'maxLength' => 80], 'body' => ['type' => 'string', 'maxLength' => 5000]]];

    /** @return array<string, mixed> */
    private static function rules(): array
    {
        return ['name' => ['required', 'string', 'max:80'], 'kind' => ['required', Rule::in(TextBlock::KINDS)], 'locale' => ['required', 'string', 'max:12', 'regex:/^[A-Za-z]{2,3}([_-][A-Za-z0-9]{2,8})*$/'], 'body' => ['required', 'string', 'max:5000']];
    }

    private function save(Request $request, AuditLog $audit): TextBlock
    {
        $request->validate(self::rules());
        $user = $this->currentUser($request);
        $block = TextBlock::query()->create(['kind' => $request->string('kind')->toString(), 'locale' => $request->string('locale')->toString(), 'name' => trim($request->string('name')->toString()), 'body' => $request->string('body')->toString(), 'created_by' => $user->id]);
        $audit->record('invoices.text_block_saved', $block, ['kind' => $block->kind, 'locale' => $block->locale], $user);

        return $block;
    }

    public function store(Request $request, AuditLog $audit): RedirectResponse
    {
        $this->save($request, $audit);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('invoices:blocks.saved')]);

        return back();
    }

    public function update(Request $request, string $block, AuditLog $audit): RedirectResponse
    {
        $this->change($request, $block, $audit);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('invoices:blocks.saved')]);

        return back();
    }

    /** Name and text only: the kind and the language stay as saved. */
    private function change(Request $request, string $block, AuditLog $audit): void
    {
        $row = TextBlock::query()->findOrFail($block);
        $request->validate(array_intersect_key(self::rules(), ['name' => true, 'body' => true]));
        $row->update(['name' => trim($request->string('name')->toString()), 'body' => $request->string('body')->toString()]);
        $audit->record('invoices.text_block_changed', $row, ['kind' => $row->kind, 'locale' => $row->locale], $this->currentUser($request));
    }

    public function destroy(Request $request, string $block, AuditLog $audit): RedirectResponse
    {
        $this->remove($request, $block, $audit);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('invoices:blocks.removed')]);

        return back();
    }

    private function remove(Request $request, string $block, AuditLog $audit): void
    {
        $row = TextBlock::query()->findOrFail($block);
        $row->delete();
        $audit->record('invoices.text_block_removed', null, ['block' => $row->id, 'kind' => $row->kind], $this->currentUser($request));
    }

    #[ApiOperation(summary: 'The saved text blocks of a language ("locale", default: the language of the user), for the opening, the closing and the internal note of a draft, at most 200.', scope: 'invoices:read', permission: 'invoices.view', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::ITEM]]], tag: 'invoices')]
    public function apiIndex(Request $request): JsonResponse
    {
        $request->validate(['locale' => ['nullable', 'string', 'max:12']]);

        return response()->json(['data' => TextBlock::forDraft($request->filled('locale') ? $request->string('locale')->toString() : (string) $this->currentUser($request)->locale)]);
    }

    #[ApiOperation(summary: 'Save a text block for the opening ("intro"), the closing ("closing") or the internal note ("note") of drafts in a language.', scope: 'invoices:write', permission: 'invoices.create', response: ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string']]], request: ['type' => 'object', 'required' => ['name', 'kind', 'locale', 'body'], 'properties' => ['name' => ['type' => 'string', 'maxLength' => 80], 'kind' => ['type' => 'string', 'enum' => TextBlock::KINDS], 'locale' => ['type' => 'string'], 'body' => ['type' => 'string', 'maxLength' => 5000]]], tag: 'invoices')]
    public function apiStore(Request $request, AuditLog $audit): JsonResponse
    {
        return response()->json(['id' => $this->save($request, $audit)->id], 201);
    }

    #[ApiOperation(summary: 'Rename a text block or change its text. Kind and language stay; documents that took its text keep it.', scope: 'invoices:write', permission: 'invoices.create', response: ['type' => 'object', 'required' => ['done'], 'properties' => ['done' => ['type' => 'boolean']]], request: ['type' => 'object', 'required' => ['name', 'body'], 'properties' => ['name' => ['type' => 'string', 'maxLength' => 80], 'body' => ['type' => 'string', 'maxLength' => 5000]]], tag: 'invoices')]
    public function apiUpdate(Request $request, string $block, AuditLog $audit): JsonResponse
    {
        $this->change($request, $block, $audit);

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Remove a text block. Documents that took its text keep it.', scope: 'invoices:write', permission: 'invoices.create', response: ['type' => 'object', 'required' => ['done'], 'properties' => ['done' => ['type' => 'boolean']]], tag: 'invoices')]
    public function apiDestroy(Request $request, string $block, AuditLog $audit): JsonResponse
    {
        $this->remove($request, $block, $audit);

        return response()->json(['done' => true]);
    }
}
