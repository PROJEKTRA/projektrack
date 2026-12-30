<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as Page;
use Modules\Controlling\Domain\Cards;
use Modules\Controlling\Domain\MovingPeriod;
use Modules\Controlling\Domain\ReportFile;
use Modules\Controlling\Domain\Reports;

/**
 * The fixed reports on the page, over the API and as a file (S-2049).
 *
 * @phpstan-import-type Table from Reports
 */
class ReportController extends Controller
{
    /** Rows on the page; the files have all. */
    private const int ON_PAGE = 200;

    private const array LINE = ['type' => 'object', 'required' => ['cells', 'currency'], 'properties' => [
        'cells' => ['type' => 'array', 'items' => ['type' => ['string', 'integer', 'null']], 'description' => 'One for each column. Null is not known, an empty text has nothing to say.'], 'currency' => ['type' => ['string', 'null'], 'description' => 'Of the amounts of this row, which are minor units.'],
    ]];

    private const array REPORT = ['type' => 'object', 'required' => ['key', 'name', 'about', 'from', 'to', 'of', 'columns', 'rows', 'totals', 'notes'], 'properties' => [
        'key' => ['type' => 'string', 'enum' => Reports::KEYS], 'name' => ['type' => 'string'], 'about' => ['type' => 'string'], 'from' => ['type' => 'string', 'format' => 'date'], 'to' => ['type' => 'string', 'format' => 'date'], 'of' => ['type' => ['string', 'null']],
        'columns' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['name', 'kind'], 'properties' => ['name' => ['type' => 'string'], 'kind' => ['type' => 'string', 'enum' => ['text', 'minutes', 'amount', 'percent']], 'beside' => ['type' => 'string']]]],
        'rows' => ['type' => 'array', 'items' => self::LINE], 'totals' => ['type' => 'array', 'items' => self::LINE, 'description' => 'One for each currency; null while a part is not known.'], 'notes' => ['type' => 'array', 'items' => ['type' => 'string']],
    ]];

    private const array LIST = ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['key', 'name', 'about', 'of'], 'properties' => [
        'key' => ['type' => 'string', 'enum' => Reports::KEYS], 'name' => ['type' => 'string'], 'about' => ['type' => 'string'], 'of' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'What it can be narrowed to: project, customer.'],
    ]]]]];

    public function __construct(private readonly Reports $reports, private readonly Cards $cards, private readonly ReportFile $files, private readonly AuditLog $audit) {}

    public function index(Request $request): Page
    {
        $user = $this->currentUser($request);
        $all = $this->reports->for($user);
        $key = $request->string('report')->toString();
        $key = array_any($all, fn (array $r): bool => $r['key'] === $key) ? $key : ($all[0]['key'] ?? null);
        $table = $problem = null;
        $asked = $this->asked($request);
        if ($key !== null) {
            try {
                $table = $this->cards->oneAtATime($user, fn (): array => $this->reports->table($key, $user, $asked['from'], $asked['to'], $asked['of']));
            } catch (ValidationException $e) {
                // Too much to count at once: said on the page, so another period can be chosen.
                $problem = $e->getMessage();
            }
        }

        return Inertia::render('Controlling::Reports', [
            'reports' => $all, 'report' => $table === null ? null : [...$table, 'rows' => array_slice($table['rows'], 0, self::ON_PAGE)], 'more' => max(0, count($table['rows'] ?? []) - self::ON_PAGE),
            'asked' => ['report' => $key, ...$asked], 'problem' => $problem, 'periods' => MovingPeriod::NAMES, 'targets' => $this->cards->targets($user),
        ]);
    }

    public function file(Request $request, string $report): Response
    {
        $user = $this->currentUser($request);
        $format = $request->validate(['format' => ['required', Rule::in(array_keys(ReportFile::FORMATS))]])['format'];
        $format = is_string($format) ? $format : 'pdf';
        $asked = $this->asked($request);
        $file = $this->cards->oneAtATime($user, fn (): array => $this->files->make($table = $this->reports->table($report, $user, $asked['from'], $asked['to'], $asked['of']), $format, $user, $this->reports->today()) + ['count' => count($table['rows'])]);
        $this->audit->record('controlling.report_exported', null, ['report' => $report, 'format' => $format, 'from' => $asked['from'], 'to' => $asked['to'], 'filter' => $asked['of'], 'count' => $file['count']], $user);

        return new Response($file['bytes'], 200, ['Content-Type' => $file['mime'], 'Content-Disposition' => "attachment; filename=\"{$file['name']}\"", 'Cache-Control' => 'private, no-store']);
    }

    #[ApiOperation(summary: 'The fixed reports the token user may open. Those of projects, customers and amounts need the scope projects:read, the utilization timesheets:read.', scope: 'controlling:read', permission: 'controlling.view', response: self::LIST, tag: 'controlling')]
    public function apiIndex(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->reports->for($this->currentUser($request))]);
    }

    #[ApiOperation(summary: 'A report as the token user may see it now (query: "period", a moving one such as last_quarter, or "from" and "to" as dates; "of" as "customer:<id>" or "project:<id>"). A column of a figure that needs a right or a scope the token lacks is not there. Too much to count at once is 422.', scope: 'controlling:read', permission: 'controlling.view', response: self::REPORT, tag: 'controlling', notFound: true, invalid: true)]
    public function show(Request $request, string $report): JsonResponse
    {
        $user = $this->currentUser($request);
        $asked = $this->asked($request);

        return response()->json($this->cards->oneAtATime($user, fn (): array => $this->reports->table($report, $user, $asked['from'], $asked['to'], $asked['of'])));
    }

    #[ApiOperation(summary: 'The same report as a file (query: also "format", xlsx with real numbers or pdf). Written to the audit log.', scope: 'controlling:read', permission: 'controlling.view', response: ['type' => 'string', 'contentMediaType' => 'application/pdf'], tag: 'controlling', notFound: true, invalid: true)]
    public function apiFile(Request $request, string $report): Response
    {
        return $this->file($request, $report);
    }

    /** @return array{period: string|null, from: string, to: string, of: string|null} */
    private function asked(Request $request): array
    {
        $request->validate([
            'period' => ['nullable', Rule::in(MovingPeriod::NAMES)], 'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'], 'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
            'of' => ['nullable', 'string', 'regex:/^(project|customer):[0-9a-z]{26}\z/'],
        ]);
        $of = $request->string('of')->toString() ?: null;
        if ($request->filled('from')) {
            return ['period' => null, 'from' => $request->string('from')->toString(), 'to' => $request->string('to')->toString(), 'of' => $of];
        }
        $period = $request->string('period')->toString() ?: 'this_year';

        return ['period' => $period, 'from' => ($days = MovingPeriod::days($period, $this->reports->today()))[0], 'to' => $days[1], 'of' => $of];
    }
}
