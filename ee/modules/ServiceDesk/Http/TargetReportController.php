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
use Modules\ServiceDesk\Domain\ServiceClock;
use Modules\ServiceDesk\Domain\TargetReport;

/** How many targets were met, by customer and contract (S-1907). */
class TargetReportController extends Controller
{
    public function index(Request $request, TargetReport $report): Response
    {
        $user = $this->currentUser($request);

        return Inertia::render('ServiceDesk::TargetReport', [
            ...self::figures($request, $report, $user), 'any' => $report->any($user),
            'may' => ['kinds' => $user->can('servicedesk.request_types.manage'), 'targets' => $user->can(TargetsController::MANAGE), 'settings' => $user->can('servicedesk.portal.manage')],
        ]);
    }

    public function export(Request $request, TargetReport $report, TenantContext $tenant, AuditLog $audit): HttpResponse
    {
        return self::file($request, $report, $tenant, $audit, $this->currentUser($request));
    }

    /** @return array{from: string, to: string, rows: list<array<string, mixed>>, late: array<string, mixed>|null} */
    public static function figures(Request $request, TargetReport $report, User $user): array
    {
        [$from, $to] = self::days($request, $report);
        $request->validate(['late' => ['nullable', Rule::in(ServiceClock::KINDS)], 'company_id' => ['nullable', 'required_with:late', 'string', 'size:26'], 'contract_id' => ['nullable', 'string', 'size:26']]);
        $late = null;
        if ($request->filled('late')) {
            $company = $request->string('company_id')->toString();
            $contract = $request->filled('contract_id') ? $request->string('contract_id')->toString() : null;
            $kind = $request->string('late')->toString();
            $late = ['company_id' => $company, 'contract_id' => $contract, 'kind' => $kind, 'requests' => $report->late($user, $from, $to, $company, $contract, $kind), 'most' => TargetReport::LISTED];
        }

        return ['from' => $from, 'to' => $to, 'rows' => $report->rows($user, $from, $to), 'late' => $late];
    }

    /** The numbers of the page, with the time zone they are counted in and the day the file was made. */
    public static function file(Request $request, TargetReport $report, TenantContext $tenant, AuditLog $audit, User $user): HttpResponse
    {
        [$from, $to] = self::days($request, $report);
        $request->validate(['format' => ['nullable', Rule::in(TextTable::FORMATS)]]);
        $format = $request->query('format') === 'csv' ? 'csv' : 'xlsx';
        $zone = $tenant->current()->timezone;
        $made = now($zone)->toDateString();
        $rows = array_map(fn (array $r): array => [
            $r['company'], $r['contract'] ?? '',
            ...array_merge(...array_map(fn (array $f): array => [(string) $f['met'], (string) $f['due'], $f['percent'] === null ? '' : number_format($f['percent'], 1, '.', '')], [$r['reply'], $r['solve']])),
            $r['median_reply_minutes'] === null ? '' : sprintf('%d:%02d', intdiv($r['median_reply_minutes'], 60), $r['median_reply_minutes'] % 60),
            $from, $to, $zone, $made,
        ], $report->rows($user, $from, $to));
        $audit->record('servicedesk.exported', null, ['format' => $format, 'count' => count($rows), 'filters' => ['targets']], $user);
        $of = fn (string $kind): array => array_map(fn (string $c): string => __("servicedesk:report.file.{$c}", ['target' => __("servicedesk:clock.{$kind}")]), ['met', 'due', 'percent']);
        $head = [__('servicedesk:report.company'), __('servicedesk:report.contract'), ...$of('reply'), ...$of('solve'), __('servicedesk:report.file.median'), __('servicedesk:report.from'), __('servicedesk:report.to'), __('servicedesk:report.file.zone'), __('servicedesk:report.file.made')];

        return TextTable::response("targets-{$from}-{$to}", $format, $head, $rows, app(Strings::class)->direction(app()->getLocale()) === 'rtl');
    }

    /** @return array{0: string, 1: string} what was asked for, else this month */
    private static function days(Request $request, TargetReport $report): array
    {
        $request->validate(['from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'], 'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from']]);

        return $request->filled('from') ? [$request->string('from')->toString(), $request->string('to')->toString()] : $report->month();
    }
}
