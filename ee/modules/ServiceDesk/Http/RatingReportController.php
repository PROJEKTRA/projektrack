<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Http;

use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use App\I18n\Strings;
use App\Models\User;
use App\Support\TextTable;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\ServiceDesk\Domain\RatingReport;

/** How satisfied customers are, by month, customer and kind of request (S-2005). */
class RatingReportController extends Controller
{
    public function index(Request $request, RatingReport $report): Response
    {
        $user = $this->currentUser($request);

        return Inertia::render('ServiceDesk::RatingReport', [
            ...self::figures($request, $report, $user), 'any' => $report->any($user), 'most' => RatingReport::LISTED,
            'may' => ['kinds' => $user->can('servicedesk.request_types.manage'), 'targets' => $user->can(TargetsController::MANAGE), 'settings' => $user->can('servicedesk.portal.manage')],
        ]);
    }

    public function export(Request $request, RatingReport $report, TenantContext $tenant, AuditLog $audit): HttpResponse
    {
        return self::file($request, $report, $tenant, $audit, $this->currentUser($request));
    }

    /** @return array<string, mixed> */
    public static function figures(Request $request, RatingReport $report, User $user): array
    {
        [$from, $to, $company, $kind] = $asked = self::asked($request, $report);

        return ['from' => $from, 'to' => $to, 'only' => ['company_id' => $company, 'request_type_id' => $kind], ...$report->of($user, ...$asked)];
    }

    /** The numbers of the page by month, customer and kind, without comments. */
    public static function file(Request $request, RatingReport $report, TenantContext $tenant, AuditLog $audit, User $user): HttpResponse
    {
        [$from, $to] = $asked = self::asked($request, $report);
        $request->validate(['format' => ['nullable', Rule::in(TextTable::FORMATS)]]);
        $format = $request->query('format') === 'csv' ? 'csv' : 'xlsx';
        $zone = $tenant->current()->timezone;
        $made = now($zone)->toDateString();
        $rows = array_map(fn (array $l): array => [$l['month'], $l['company'], $l['kind'], (string) $l['satisfied'], (string) $l['answers'], (string) $l['questions'], (string) $l['percent'], $zone, $made], $report->lines($user, ...$asked));
        $audit->record('servicedesk.exported', null, ['format' => $format, 'count' => count($rows), 'filters' => ['satisfaction']], $user);
        $head = array_map(fn (string $c): string => __("servicedesk:satisfaction.{$c}"), ['month', 'company', 'kind', 'satisfied', 'answers', 'questions', 'percent', 'zone', 'made']);

        return TextTable::response("satisfaction-{$from}-{$to}", $format, $head, $rows, app(Strings::class)->direction(app()->getLocale()) === 'rtl');
    }

    /** @return array{0: string, 1: string, 2: string|null, 3: string|null} days, else this month, and one customer or kind */
    private static function asked(Request $request, RatingReport $report): array
    {
        $request->validate(['from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'], 'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'], 'company_id' => ['nullable', 'string', 'size:26'], 'request_type_id' => ['nullable', 'string', 'size:26']]);

        return [
            ...($request->filled('from') ? [$request->string('from')->toString(), $request->string('to')->toString()] : $report->month()),
            $request->string('company_id')->toString() ?: null, $request->string('request_type_id')->toString() ?: null,
        ];
    }
}
