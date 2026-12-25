<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Http;

use App\Audit\AuditLog;
use App\Documents\Pdf;
use App\Http\Controllers\Controller;
use App\I18n\TenantLanguages;
use App\Models\User;
use App\Support\TextTable;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;
use Brick\Money\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Bank\Domain\CashBook;
use Modules\Bank\Domain\CashEntry;

/**
 * The cash book (S-1733). Amounts typed by a person become integer minor units here; the rules are in CashBook.
 */
class CashController extends Controller
{
    private const string MONTH = 'regex:/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D';

    public function index(Request $request, CashBook $book): Response
    {
        $user = $this->currentUser($request);
        $request->validate(['month' => ['nullable', 'string', self::MONTH]]);
        $current = substr($book->today(), 0, 7);
        $month = $request->filled('month') ? $request->string('month')->toString() : $current;
        $report = $book->month($month);
        $write = $user->can('bank.cash.write');
        // Reversed also by an entry of a later month.
        $reversed = CashEntry::query()->whereIn('reverses_id', array_column($report['entries'], 'id'))->pluck('reverses_id')->all();
        $report['entries'] = array_map(fn (array $e): array => [...$e, 'reversed' => in_array($e['id'], $reversed, true), 'correctable' => $write && $e['reverses'] === null && ! in_array($e['id'], $reversed, true)], $report['entries']);

        return Inertia::render('Bank::Cash', [
            'report' => $report,
            'balance' => $book->balance(),
            'months' => $book->months(),
            'today' => $book->today(),
            'can' => ['write' => $write, 'seal' => $write && ! $report['sealed'] && $month < $current],
        ]);
    }

    public function store(Request $request, CashBook $book): RedirectResponse
    {
        $entry = $book->enter(self::typed($request, $book->currency()), $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('bank:toast.cash_entered')]);

        return to_route('bank.cash.index', ['month' => $entry->day->format('Y-m')]);
    }

    public function correct(Request $request, string $cash, CashBook $book): RedirectResponse
    {
        $request->validate(['reason' => ['required', 'string', 'max:200'], 'with_new' => ['nullable', 'boolean']]);
        $entry = CashEntry::query()->findOrFail($cash);
        $new = $request->boolean('with_new') ? self::typed($request, $entry->currency) : null;
        $book->correct($entry->id, $request->string('reason')->toString(), $new, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('bank:toast.cash_corrected')]);

        return to_route('bank.cash.index', ['month' => $entry->day->format('Y-m')]);
    }

    public function seal(Request $request, CashBook $book): RedirectResponse
    {
        $month = self::chosenMonth($request);
        $book->seal($month, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('bank:toast.cash_sealed')]);

        return to_route('bank.cash.index', ['month' => $month]);
    }

    public function export(Request $request, CashBook $book, Pdf $pdf, AuditLog $audit): HttpResponse
    {
        return self::file($request, $book, $pdf, $audit, $this->currentUser($request));
    }

    /** The month as a file, from the sealed content once it is sealed. Shared with the API. */
    public static function file(Request $request, CashBook $book, Pdf $pdf, AuditLog $audit, User $by): HttpResponse
    {
        $request->validate(['format' => ['required', 'string', 'in:csv,pdf']]);
        $month = self::chosenMonth($request);
        $report = $book->month($month);
        $format = $request->string('format')->toString();
        $name = "cash-book-{$month}";
        if ($format === 'csv') {
            $response = TextTable::response($name, 'csv', ...self::table($report));
        } else {
            $bytes = $pdf->render('bank::cash', ['report' => $report], $locale = app(TenantLanguages::class)->official(app()->getLocale()), $name, watermark: $report['sealed'] ? null : (string) __('bank:cash.not_sealed', [], $locale));
            $response = new HttpResponse($bytes, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "attachment; filename=\"{$name}.pdf\"", 'Cache-Control' => 'private, no-store']);
        }
        $audit->record('bank.cash_exported', null, ['month' => $month, 'format' => $format, 'hash' => $report['hash']], $by);

        return $response;
    }

    public static function chosenMonth(Request $request): string
    {
        $request->validate(['month' => ['required', 'string', self::MONTH]]);

        return $request->string('month')->toString();
    }

    /**
     * Money in and money out stand in their own columns, so no amount carries a sign.
     *
     * @param  array{opening_minor: int, closing_minor: int, currency: string, entries: list<array{number: string, day: string, amount_minor: int, balance_minor: int, description: string, reference: string|null, reverses: string|null, reason: string|null}>}  $report
     * @return array{0: list<string>, 1: list<list<string>>} head and rows
     */
    private static function table(array $report): array
    {
        $locale = app(TenantLanguages::class)->official(app()->getLocale());
        $text = fn (string $id): string => (string) __("bank:cash.{$id}", [], $locale);
        $amount = fn (int $minor): string => BankController::amount($minor, $report['currency']);
        $head = array_map($text, ['col.number', 'col.day', 'col.description', 'col.document_no', 'col.in', 'col.out', 'col.balance', 'col.currency', 'col.reverses', 'col.reason']);
        $sum = fn (string $label, int $minor): array => ['', '', $label, '', '', '', $amount($minor), $report['currency'], '', ''];
        $rows = [$sum($text('opening'), $report['opening_minor'])];
        foreach ($report['entries'] as $e) {
            $rows[] = [
                $e['number'], $e['day'], $e['description'], $e['reference'] ?? '',
                $e['amount_minor'] > 0 ? $amount($e['amount_minor']) : '', $e['amount_minor'] < 0 ? $amount(-$e['amount_minor']) : '',
                $amount($e['balance_minor']), $report['currency'], $e['reverses'] ?? '', $e['reason'] ?? '',
            ];
        }
        $rows[] = $sum($text('closing'), $report['closing_minor']);

        return [$head, $rows];
    }

    /** @return array{day: string, amount_minor: int, description: string, reference: string|null} */
    private static function typed(Request $request, string $currency): array
    {
        $request->validate([
            'day' => ['required', 'string', 'date_format:Y-m-d'],
            'flow' => ['required', 'string', 'in:in,out'],
            'amount' => ['required', 'string', 'regex:/^\d{1,9}([.,]\d{1,3})?$/D'],
            'description' => ['required', 'string', 'max:200'],
            'document_no' => ['nullable', 'string', 'max:64'],
        ]);
        try {
            $minor = Money::of(str_replace(',', '.', $request->string('amount')->toString()), $currency, roundingMode: RoundingMode::Unnecessary)->getMinorAmount()->toInt();
        } catch (RoundingNecessaryException) {
            // More decimals than the currency has: nothing is rounded in a cash book.
            throw ValidationException::withMessages(['amount' => __('bank:cash.refused.amount')]);
        }

        return [
            'day' => $request->string('day')->toString(),
            'amount_minor' => $request->string('flow')->toString() === 'out' ? -$minor : $minor,
            'description' => $request->string('description')->toString(),
            'reference' => $request->filled('document_no') ? $request->string('document_no')->toString() : null,
        ];
    }
}
