<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Domain\Tax\TaxEngine;
use App\Http\Controllers\Controller;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Invoices\Domain\CatalogCsv;
use Modules\Invoices\Domain\CatalogItem;
use Modules\Invoices\Domain\Stock;
use Modules\Invoices\Domain\StockMovement;

/** Products and services to choose a line from (S-1739). A line copies the values; the catalogue never changes a document. */
class CatalogController extends Controller
{
    private const array ITEM = ['type' => 'object', 'required' => ['id', 'name', 'description', 'unit', 'unit_price', 'currency', 'locale', 'rate_class'], 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string', 'maxLength' => 120], 'description' => ['type' => 'string', 'maxLength' => 500], 'unit' => ['type' => 'string', 'enum' => CatalogItem::UNITS], 'unit_price' => ['type' => 'string', 'description' => 'A decimal text with at most four places.'], 'currency' => ['type' => 'string'], 'locale' => ['type' => 'string'], 'rate_class' => ['type' => 'string']]];

    private const array INPUT = ['type' => 'object', 'required' => ['name', 'description', 'unit', 'unit_price', 'currency', 'locale', 'rate_class'], 'properties' => ['name' => ['type' => 'string', 'maxLength' => 120], 'description' => ['type' => 'string', 'maxLength' => 500], 'unit' => ['type' => 'string', 'enum' => CatalogItem::UNITS], 'unit_price' => ['type' => 'string'], 'currency' => ['type' => 'string'], 'locale' => ['type' => 'string'], 'rate_class' => ['type' => 'string'], 'stock_kept' => ['type' => 'boolean', 'description' => 'Whether stock is kept; false for a new item, unchanged when left out.'], 'stock_negative' => ['type' => 'boolean', 'description' => 'Whether the stock may go below zero; false for a new item, unchanged when left out.']]];

    private const array MOVEMENT = ['type' => 'object', 'required' => ['id', 'kind', 'quantity', 'reason', 'note', 'at'], 'properties' => ['id' => ['type' => 'string'], 'kind' => ['type' => 'string', 'enum' => ['receipt', 'correction', 'delivery', 'delivery_reversal']], 'quantity' => ['type' => 'string', 'description' => 'Signed decimal text with at most four places.'], 'reason' => ['type' => ['string', 'null']], 'note' => ['type' => ['string', 'null'], 'description' => 'Number of the delivery note.'], 'at' => ['type' => 'string', 'format' => 'date-time']]];

    private const array IMPORTED = ['type' => 'object', 'required' => ['rows', 'added', 'failed', 'errors'], 'properties' => ['rows' => ['type' => 'integer'], 'added' => ['type' => 'integer'], 'failed' => ['type' => 'integer'], 'errors' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['row', 'field', 'message'], 'properties' => ['row' => ['type' => 'integer'], 'field' => ['type' => 'string'], 'message' => ['type' => 'string']]]]]];

    private const int ERRORS_SHOWN = 100;

    /** @return array<string, mixed> */
    private static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'], 'description' => ['required', 'string', 'max:500'], 'unit' => ['required', Rule::in(CatalogItem::UNITS)],
            'unit_price' => ['required', 'string', 'regex:/^-?\d{1,10}([.,]\d{1,4})?\z/'], 'currency' => ['required', 'string', 'regex:/^[A-Z]{3}\z/'],
            'locale' => ['required', 'string', 'max:12', 'regex:/^[A-Za-z]{2,3}([_-][A-Za-z0-9]{2,8})*$/'],
            'rate_class' => ['required', Rule::in(TaxEngine::rateClasses(app(TenantContext::class)->current()->country_code))],
        ];
    }

    /** @return array<string, string|bool> */
    private static function values(Request $request): array
    {
        $request->validate([...self::rules(), 'stock_kept' => ['sometimes', 'boolean'], 'stock_negative' => ['sometimes', 'boolean']]);
        $flags = [];
        foreach (['stock_kept', 'stock_negative'] as $flag) {
            if ($request->has($flag)) {
                $flags[$flag] = $request->boolean($flag);
            }
        }

        return ['name' => trim($request->string('name')->toString()), 'description' => trim($request->string('description')->toString()), 'unit' => $request->string('unit')->toString(), 'unit_price' => str_replace(',', '.', $request->string('unit_price')->toString()), 'currency' => $request->string('currency')->toString(), 'locale' => $request->string('locale')->toString(), 'rate_class' => $request->string('rate_class')->toString(), ...$flags];
    }

    private function save(Request $request, AuditLog $audit, ?string $id = null): CatalogItem
    {
        // An item of another tenant is missing before anything else is said about the input.
        $existing = $id === null ? null : CatalogItem::query()->findOrFail($id);
        $values = self::values($request);
        if ($existing === null && CatalogItem::query()->count() >= CatalogItem::MAX) {
            throw ValidationException::withMessages(['name' => __('invoices:catalog.full', ['max' => CatalogItem::MAX])]);
        }
        $user = $this->currentUser($request);
        $item = $existing === null ? CatalogItem::query()->create([...$values, 'created_by' => $user->id]) : tap($existing)->update($values);
        $audit->record('invoices.catalog_saved', $item, ['item' => $item->id, 'created' => $id === null, 'stock_kept' => $item->stock_kept, 'stock_negative' => $item->stock_negative], $user);

        return $item;
    }

    /**
     * The CSV file of the request as new items, all of them or none. With "preview" nothing is saved and the
     * errors of the rows are answered.
     *
     * @return array{rows: int, added: int, failed: int, errors: list<array{row: int, field: string, message: string}>}
     */
    private function importFile(Request $request, AuditLog $audit): array
    {
        $request->validate(['file' => ['required', 'file', 'max:'.CatalogCsv::MAX_KILOBYTES], 'preview' => ['sometimes', 'boolean']]);
        $file = $request->file('file');
        $rows = CatalogCsv::read($file instanceof UploadedFile ? (string) $file->get() : '');
        $rules = self::rules();
        // A file taken in twice, or an export taken back in, must not double the catalogue.
        $key = fn (string $name, string $locale, string $currency): string => mb_strtolower("{$name}\x1f{$locale}\x1f{$currency}");
        $known = [];
        foreach (CatalogItem::query()->get(['name', 'locale', 'currency']) as $item) {
            $known[$key($item->name, $item->locale, $item->currency)] = true;
        }
        $errors = [];
        foreach ($rows as $number => $row) {
            if ($row === null) {
                $errors[] = ['row' => $number, 'field' => '', 'message' => (string) __('invoices:catalog.import.error.cells')];

                continue;
            }
            foreach (Validator::make($row, $rules)->errors()->messages() as $field => $messages) {
                $errors[] = ['row' => $number, 'field' => (string) $field, 'message' => (string) $messages[0]];
            }
            $same = $key($row['name'], $row['locale'], $row['currency']);
            if (isset($known[$same])) {
                $errors[] = ['row' => $number, 'field' => 'name', 'message' => (string) __('invoices:catalog.import.error.duplicate')];
            } elseif ($row['name'] !== '') {
                $known[$same] = true;
            }
        }
        if (CatalogItem::query()->count() + count($rows) > CatalogItem::MAX) {
            throw ValidationException::withMessages(['file' => __('invoices:catalog.full', ['max' => CatalogItem::MAX])]);
        }
        $result = ['rows' => count($rows), 'added' => 0, 'failed' => count(array_unique(array_column($errors, 'row'))), 'errors' => array_slice($errors, 0, self::ERRORS_SHOWN)];
        if ($request->boolean('preview')) {
            return $result;
        }
        if ($errors !== []) {
            $messages = ['file' => [(string) __('invoices:catalog.import.error.rows', ['count' => $result['failed']])]];
            foreach ($result['errors'] as $e) {
                $messages["rows.{$e['row']}.{$e['field']}"][] = $e['message'];
            }
            throw ValidationException::withMessages($messages);
        }
        $user = $this->currentUser($request);
        DB::transaction(function () use ($rows, $user, $audit): void {
            foreach (array_filter($rows) as $row) {
                CatalogItem::query()->create([...$row, 'unit_price' => str_replace(',', '.', $row['unit_price']), 'created_by' => $user->id]);
            }
            $audit->record('invoices.catalog_imported', null, ['count' => count($rows)], $user);
        });

        return [...$result, 'added' => count($rows)];
    }

    private function exportFile(Request $request, AuditLog $audit): HttpResponse
    {
        $csv = CatalogCsv::write();
        $audit->record('invoices.catalog_exported', null, ['count' => CatalogItem::query()->count()], $this->currentUser($request));

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="catalogue.csv"', 'Cache-Control' => 'private, no-store']);
    }

    private function remove(Request $request, string $id, AuditLog $audit): void
    {
        $user = $this->currentUser($request);
        DB::transaction(function () use ($id, $audit, $user): void {
            app(Stock::class)->lockCompany();
            $item = CatalogItem::query()->lockForUpdate()->findOrFail($id);
            // The movements are a record that stays, and it is read at its item.
            if (StockMovement::query()->where('item_id', $item->id)->exists()) {
                throw ValidationException::withMessages(['item' => __('invoices:stock.errors.in_use')]);
            }
            $item->delete();
            $audit->record('invoices.catalog_removed', null, ['item' => $item->id], $user);
        });
    }

    /** A receipt or a correction of the stock of an item. */
    private function move(Request $request, string $id, Stock $stock): CatalogItem
    {
        // An item of another tenant is missing before anything else is said about the input.
        $item = CatalogItem::query()->findOrFail($id);
        $request->validate([
            'kind' => ['required', Rule::in(StockMovement::MANUAL)],
            'quantity' => ['required', 'string', 'regex:/^-?\d{1,10}([.,]\d{1,4})?\z/'],
            'reason' => ['nullable', 'required_if:kind,correction', 'string', 'max:200'],
        ]);
        $kind = $request->string('kind')->toString();
        $units = Stock::units(str_replace(',', '.', $request->string('quantity')->toString()));
        if ($units === 0 || ($kind === 'receipt' && $units < 0)) {
            throw ValidationException::withMessages(['quantity' => __('invoices:stock.errors.quantity')]);
        }
        $reason = $request->string('reason')->trim()->toString();
        $stock->record($item->id, $kind, $units, $reason === '' ? null : $reason, $this->currentUser($request));

        return $item->refresh();
    }

    /**
     * Nothing for an item that is not here: the address still names it after it was removed.
     *
     * @return array{item_id: string, movements: list<array{id: string, kind: string, quantity: string, reason: string|null, note: string|null, at: string}>}|null
     */
    private static function historyOf(string $id): ?array
    {
        $item = CatalogItem::query()->find($id);

        return $item === null ? null : ['item_id' => $item->id, 'movements' => Stock::history($item)];
    }

    public function index(Request $request): Response
    {
        $items = CatalogItem::query()->orderBy('name')->limit(CatalogItem::MAX)->get();

        return Inertia::render('Invoices::Catalog', [
            'items' => array_values($items->map(fn (CatalogItem $i): array => [...$i->row(), 'stock_kept' => $i->stock_kept, 'stock_negative' => $i->stock_negative, 'stock' => Stock::text($i->stock_quantity)])->all()),
            'history' => $request->filled('stock') ? self::historyOf($request->string('stock')->toString()) : null,
            'country' => app(TenantContext::class)->current()->country_code,
            'rateClasses' => TaxEngine::rateClasses(app(TenantContext::class)->current()->country_code),
            'currency' => app(TenantContext::class)->current()->base_currency,
            'locale' => $this->currentUser($request)->locale,
        ]);
    }

    public function store(Request $request, AuditLog $audit): RedirectResponse
    {
        $this->save($request, $audit);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('invoices:catalog.saved')]);

        return back();
    }

    public function update(Request $request, string $item, AuditLog $audit): RedirectResponse
    {
        $this->save($request, $audit, $item);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('invoices:catalog.saved')]);

        return back();
    }

    public function destroy(Request $request, string $item, AuditLog $audit): RedirectResponse
    {
        $this->remove($request, $item, $audit);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('invoices:catalog.removed')]);

        return back();
    }

    public function storeMovement(Request $request, string $item, Stock $stock): RedirectResponse
    {
        $moved = $this->move($request, $item, $stock);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('invoices:stock.recorded')]);

        return to_route('invoices.catalog.index', ['stock' => $moved->id]);
    }

    public function export(Request $request, AuditLog $audit): HttpResponse
    {
        return $this->exportFile($request, $audit);
    }

    public function import(Request $request, AuditLog $audit): RedirectResponse
    {
        $result = $this->importFile($request, $audit);
        if ($request->boolean('preview')) {
            Inertia::flash('catalogImport', $result);
        } else {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('invoices:catalog.import.done', ['count' => $result['added']])]);
        }

        return back();
    }

    #[ApiOperation(summary: 'The whole catalogue as a CSV file (UTF-8, semicolon) with the columns name, description, unit, unit_price, currency, locale and rate_class.', scope: 'invoices:read', permission: 'invoices.view', response: ['type' => 'string', 'contentMediaType' => 'text/csv'], tag: 'invoices')]
    public function apiExport(Request $request, AuditLog $audit): HttpResponse
    {
        return $this->exportFile($request, $audit);
    }

    #[ApiOperation(summary: 'Add products and services from a CSV file (multipart/form-data field "file", UTF-8, at most 2 MB and 1,000 rows, the columns of the export). All rows are added or none: a wrong row, or one whose name, language and currency are already in the catalogue, refuses the file with 422. With "preview" set nothing is saved and the errors of the rows are answered, at most 100.', scope: 'invoices:write', permission: 'invoices.create', response: self::IMPORTED, request: ['type' => 'object', 'required' => ['file'], 'properties' => ['file' => ['type' => 'string', 'contentMediaType' => 'text/csv'], 'preview' => ['type' => 'boolean']]], requestType: 'multipart/form-data', tag: 'invoices')]
    public function apiImport(Request $request, AuditLog $audit): JsonResponse
    {
        return response()->json($this->importFile($request, $audit));
    }

    #[ApiOperation(summary: 'The catalogue of products and services, at most 1,000; "locale" and "currency" narrow it to what a draft in that language and currency can use.', scope: 'invoices:read', permission: 'invoices.view', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::ITEM]]], tag: 'invoices')]
    public function apiIndex(Request $request): JsonResponse
    {
        $request->validate(['locale' => ['nullable', 'string', 'max:12'], 'currency' => ['nullable', 'string', 'size:3']]);
        $items = CatalogItem::all1000();
        if ($request->filled('locale')) {
            $items = array_values(array_filter($items, fn (array $i): bool => $i['locale'] === $request->string('locale')->toString()));
        }
        if ($request->filled('currency')) {
            $items = array_values(array_filter($items, fn (array $i): bool => $i['currency'] === $request->string('currency')->toString()));
        }

        return response()->json(['data' => $items]);
    }

    #[ApiOperation(summary: 'Add a product or service. A document line copies its values; later changes never touch a document.', scope: 'invoices:write', permission: 'invoices.create', response: ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string']]], request: self::INPUT, tag: 'invoices')]
    public function apiStore(Request $request, AuditLog $audit): JsonResponse
    {
        return response()->json(['id' => $this->save($request, $audit)->id], 201);
    }

    #[ApiOperation(summary: 'Change a product or service of the catalogue.', scope: 'invoices:write', permission: 'invoices.create', response: ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string']]], request: self::INPUT, tag: 'invoices')]
    public function apiUpdate(Request $request, string $item, AuditLog $audit): JsonResponse
    {
        return response()->json(['id' => $this->save($request, $audit, $item)->id]);
    }

    #[ApiOperation(summary: 'Remove a product or service. Documents that used it keep their lines. Refused with 422 when the item has stock movements.', scope: 'invoices:write', permission: 'invoices.create', response: ['type' => 'object', 'required' => ['done'], 'properties' => ['done' => ['type' => 'boolean']]], tag: 'invoices', invalid: true)]
    public function apiDestroy(Request $request, string $item, AuditLog $audit): JsonResponse
    {
        $this->remove($request, $item, $audit);

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'The stock of an item and its movements, the latest first, at most 200. Quantities are decimal texts with at most four places.', scope: 'invoices:read', permission: 'invoices.create', response: ['type' => 'object', 'required' => ['stock_kept', 'stock_negative', 'quantity', 'movements'], 'properties' => ['stock_kept' => ['type' => 'boolean'], 'stock_negative' => ['type' => 'boolean'], 'quantity' => ['type' => 'string'], 'movements' => ['type' => 'array', 'items' => self::MOVEMENT]]], tag: 'invoices')]
    public function apiStock(string $item): JsonResponse
    {
        $found = CatalogItem::query()->findOrFail($item);

        return response()->json(['stock_kept' => $found->stock_kept, 'stock_negative' => $found->stock_negative, 'quantity' => Stock::text($found->stock_quantity), 'movements' => Stock::history($found)]);
    }

    #[ApiOperation(summary: 'Record goods received ("receipt", a positive quantity) or a correction (signed, with a reason) for an item that keeps stock. Movements are never changed or deleted; a mistake is taken back by a correction. Refused with 422 when the stock would go below zero and the item does not allow it. Answers the new stock.', scope: 'invoices:write', permission: 'invoices.create', status: 201, response: ['type' => 'object', 'required' => ['quantity'], 'properties' => ['quantity' => ['type' => 'string']]], request: ['type' => 'object', 'required' => ['kind', 'quantity'], 'properties' => ['kind' => ['type' => 'string', 'enum' => StockMovement::MANUAL], 'quantity' => ['type' => 'string'], 'reason' => ['type' => ['string', 'null'], 'maxLength' => 200]]], tag: 'invoices')]
    public function apiMove(Request $request, string $item, Stock $stock): JsonResponse
    {
        return response()->json(['quantity' => Stock::text($this->move($request, $item, $stock)->stock_quantity)], 201);
    }
}
