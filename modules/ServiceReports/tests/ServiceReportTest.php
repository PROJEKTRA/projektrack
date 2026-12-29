<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Api\OpenApiDocument;
use App\Audit\CanonicalJson;
use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Automation\Automations;
use App\Automation\Happened;
use App\Branding\Brand;
use App\Files\FileStore;
use App\Http\Middleware\SetSecurityHeaders;
use App\I18n\Locales;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Company;
use Modules\Invoices\Domain\InvoiceDesign;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackage;
use Modules\Rates\Domain\JobRole;
use Modules\Rates\Domain\Rates;
use Modules\Rates\Domain\UserJobRole;
use Modules\ServiceReports\Contracts\ApprovedReports;
use Modules\ServiceReports\Domain\ReportBatch;
use Modules\ServiceReports\Domain\ReportFiles;
use Modules\ServiceReports\Domain\Reports;
use Modules\ServiceReports\Domain\ReportsReady;
use Modules\ServiceReports\Domain\ServiceReport;
use Modules\ServiceReports\Domain\ServiceReportFile;
use Modules\Timesheets\Contracts\ApprovedTime;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timesheets;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/*
 * S-0953 engine and totals, S-0954 PDF, S-0955 built-in template, S-0956 XLSX
 * and CSV, S-0957 sealed content; S-0950 rate change in a report.
 */

beforeEach(function () {
    $this->travelTo('2026-11-05 09:00:00');
    $this->tenant->update(['base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('rates');
    app(TenantModules::class)->enable('service_reports');
    $this->controller = srUser('controller');
    $this->company = Company::query()->create(['number' => 'C-00001', 'name' => 'Synthetic Client GmbH', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $this->project = Project::query()->create(['number' => 'P-00001', 'name' => 'GG Operations', 'company_id' => $this->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $this->contract = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'SOW-2026-03', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    $this->package = app(WorkBreakdown::class)->add($this->project, ['name' => 'Consulting', 'billable' => true, 'contract_id' => $this->contract->id], null);
    $this->employee = srMember('employee');
    // An approval in the browser asks for the password again, as the finalization of an invoice does.
    $this->withSession(['auth.password_confirmed_at' => time()]);
});

function srUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

/** A person of the project in a project role. */
function srMember(string $role, string $projectRole = 'project_member'): User
{
    $user = srUser($role);
    ProjectMember::query()->create(['project_id' => test()->project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', $projectRole)->firstOrFail()->id]);
    app()->forgetScopedInstances();

    return $user;
}

/** Book, submit and approve one entry. */
function srBook(User $user, string $date, int $minutes, string $description, ?WorkPackage $package = null): TimeEntry
{
    $entry = app(Timesheets::class)->book($user, ($package ?? test()->package)->id, $date, $minutes, $description);
    app(Timesheets::class)->submitWeek($user, $date);
    app(Timesheets::class)->approve(test()->controller, [(string) $entry?->id]);

    return $entry->refresh();
}

/** A job role with a sales rate from 2026-01-01, held by the user from then on. */
function srRole(User $user, string $name, string $rate): JobRole
{
    $role = JobRole::query()->create(['name' => $name]);
    UserJobRole::query()->create(['user_id' => $user->id, 'job_role_id' => $role->id, 'valid_from' => '2026-01-01']);
    app(Rates::class)->add('job_role', $role->id, $rate, 'EUR', '2026-01-01', test()->controller);

    return $role;
}

/** @param array<string, mixed> $changes */
function srReport(array $changes = [], ?User $as = null): ServiceReport
{
    test()->actingAs($as ?? test()->controller)->post('/service-reports', array_replace(['project_id' => test()->project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31', 'with_amounts' => true], $changes))->assertSessionHasNoErrors();

    return ServiceReport::query()->orderByDesc('number')->firstOrFail();
}

/** A signed download link of a report, made for the user (S-0954). */
function srUrl(ServiceReport $report, string $as, ?User $for = null, int $minutes = 5): string
{
    return URL::temporarySignedRoute("service_reports.{$as}", now()->addMinutes($minutes), ['report' => $report->id, 'for' => ($for ?? test()->controller)->id]);
}

function srSheet(ServiceReport $report): Worksheet
{
    $file = (string) tempnam(sys_get_temp_dir(), 'sr');
    file_put_contents($file, (string) test()->actingAs(test()->controller)->get(srUrl($report, 'xlsx'))->assertOk()->getContent());
    try {
        return IOFactory::load($file)->getActiveSheet();
    } finally {
        @unlink($file);
    }
}

function srDocx(ServiceReport $report): string
{
    $file = (string) tempnam(sys_get_temp_dir(), 'sr');
    file_put_contents($file, (string) test()->actingAs(test()->controller)->get(srUrl($report, 'docx'))->assertOk()->getContent());
    $zip = new ZipArchive;
    $zip->open($file);
    $xml = (string) $zip->getFromName('word/document.xml');
    $zip->close();
    @unlink($file);

    return $xml;
}

/**
 * The HTML the PDF is made of, with the data and helpers the PDF used.
 *
 * @return array{0: string, 1: array<string, mixed>, 2: string}
 */
function srHtml(ServiceReport $report): array
{
    $data = null;
    View::composer('service_reports::report', function ($view) use (&$data): void {
        $data ??= $view->getData();
    });
    $pdf = (string) test()->actingAs(test()->controller)->get(srUrl($report, 'pdf'))->assertOk()->getContent();
    expect($data)->toBeArray();

    return [view('service_reports::report', $data)->render(), $data, $pdf];
}

/** Coordinate of the bold total row: the first row after the entries. */
function srTotalRow(Worksheet $sheet): int
{
    // The grand total follows the rows; the subtotals come after it.
    for ($row = 2; $row <= $sheet->getHighestDataRow('E'); $row++) {
        if (str_starts_with((string) $sheet->getCell("E{$row}")->getValue(), '=SUM(E2:')) {
            return $row;
        }
    }

    return 0;
}

/**
 * The calculated subtotals of the workbook over one column of the rows, in
 * minutes by name; the amount groups (which also compare the rate) are left out.
 *
 * @return array<string, int>
 */
function srSubtotals(Worksheet $sheet, string $column): array
{
    $sums = [];
    for ($row = srTotalRow($sheet) + 1; $row <= $sheet->getHighestDataRow('A'); $row++) {
        $formula = (string) $sheet->getCell("E{$row}")->getValue();
        if (str_contains($formula, "EXACT({$column}\$2:") && ! str_contains($formula, 'F$2')) {
            $sums[(string) $sheet->getCell("A{$row}")->getValue()] = (int) round((float) $sheet->getCell("E{$row}")->getCalculatedValue() * 1440);
        }
    }

    return $sums;
}

it('offers the previous month to a project lead and generates from it in one step', function () {
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $lead = srMember('project_lead', 'project_lead');

    $this->actingAs($lead)->get('/service-reports')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
        ->where('from', '2026-10-01')->where('to', '2026-10-31')
        ->has('projects', 1)->where('projects.0.value', $this->project->id)->where('projects.0.amounts', false));
    $report = srReport(['with_amounts' => false], $lead);

    expect([$report->number, $report->period_from->toDateString(), $report->period_to->toDateString(), $report->with_amounts])->toBe(['SR-2026-0001', '2026-10-01', '2026-10-31', false]);
});

it('lists the entries of three people by date with totals per person, per package and in all', function () {
    $junior = $this->employee;
    $senior = srMember('employee');
    $architect = srMember('employee');
    srRole($junior, 'Junior Consultant', '80');
    srRole($senior, 'Senior IT Project Lead', '100');
    srRole($architect, 'Technical Architect', '130');
    // Booked out of order on purpose.
    srBook($architect, '2026-10-20', 60, 'Design');
    srBook($junior, '2026-10-05', 120, 'Setup');
    srBook($senior, '2026-10-12', 90, 'Planning');
    srBook($junior, '2026-10-20', 30, 'Review');

    $content = srReport()->content();
    expect(array_column($content['lines'], 'date'))->toBe(['2026-10-05', '2026-10-12', '2026-10-20', '2026-10-20'])
        ->and(array_column($content['lines'], 'rate'))->toBe(['80.0000', '100.0000', '130.0000', '80.0000'])
        ->and($content['totals']['user'])->toEqual([$junior->name => 150, $senior->name => 90, $architect->name => 60])
        ->and($content['totals']['package'])->toEqual(['1 Consulting' => 300])
        ->and($content['minutes'])->toBe(300)
        // 150 minutes at 80, 90 at 100, 60 at 130.
        ->and($content['amounts'])->toBe(['EUR' => 48000]);
});

it('shows neither cost rates nor margins in a report with amounts', function () {
    app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', $this->controller);
    app(Rates::class)->add('tenant', null, '41.37', 'EUR', '2026-01-01', $this->controller, 'cost');
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $report = srReport();
    $content = $report->content();

    expect(array_keys($content['lines'][0]))->toEqualCanonicalizing(['date', 'user', 'package', 'role', 'category', 'minutes', 'description', 'correction', 'rate', 'currency', 'amount_minor'])
        ->and($content['lines'][0]['rate'])->toBe('100.0000')
        ->and($report->snapshot)->not->toContain('41.37')->not->toContain('4137')->not->toContain('cost')->not->toContain('margin');
    [$html] = srHtml($report);
    expect($html)->not->toContain('41.37')->not->toContain('41,37')
        ->and((string) $this->get(srUrl($report, 'csv'))->getContent())->not->toContain('41.37');
});

it('heads the report with number, seller, customer, project and period', function () {
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $report = srReport();
    $content = $report->content();
    expect([$content['number'], $content['seller'], $content['company'], $content['project'], $content['from'], $content['to']])
        ->toBe(['SR-2026-0001', $this->tenant->name, 'Synthetic Client GmbH', 'P-00001 GG Operations', '2026-10-01', '2026-10-31']);
    [$html, $data] = srHtml($report);
    expect($html)->toContain('SR-2026-0001')->toContain(e($this->tenant->name))->toContain('Synthetic Client GmbH')->toContain('P-00001 GG Operations')
        ->toContain(e($data['format']->day('2026-10-01')).' - '.e($data['format']->day('2026-10-31')));
});

it('writes a report in the document language of the client, whatever the language of the user', function () {
    $this->company->update(['document_locale' => 'de']);
    $this->controller->update(['locale' => 'bs']);
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $report = srReport();

    expect($report->locale)->toBe('de')->and($report->content()['labels']['service_reports:document.title'])->toBe('Leistungsnachweis');
    [$html] = srHtml($report);
    expect($html)->toContain('Leistungsnachweis')->toContain('05.10.2026')->toContain('01.10.2026 - 31.10.2026')
        ->and(srDocx($report))->toContain('Leistungsnachweis')->toContain('05.10.2026');
});

it('values October and November of a role with the rate of each month', function () {
    $role = srRole($this->employee, 'Senior IT Project Lead', '100');
    app(Rates::class)->add('job_role', $role->id, '110', 'EUR', '2026-11-01', $this->controller);
    srBook($this->employee, '2026-10-30', 60, 'October work');
    srBook($this->employee, '2026-11-02', 60, 'November work');

    $content = srReport(['period_to' => '2026-11-30'])->content();
    expect(array_map(fn (array $l): array => [$l['date'], $l['rate'], $l['amount_minor']], $content['lines']))->toBe([['2026-10-30', '100.0000', 10000], ['2026-11-02', '110.0000', 11000]])
        ->and($content['amounts'])->toBe(['EUR' => 21000]);
});

it('produces a PDF with header, entries, totals and signature fields, never indexed', function () {
    app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', $this->controller);
    srBook($this->employee, '2026-10-05', 90, 'Setup of the synthetic system');
    $report = srReport();
    [$html, $data, $pdf] = srHtml($report);

    expect($pdf)->toStartWith('%PDF-')
        ->and($html)->toContain('Setup of the synthetic system')->toContain('<strong>1:30</strong>')
        ->toContain(e($data['format']->money(15000, 'EUR')));
    $sign = (string) strstr($html, 'class="sign"');
    expect($sign)->toContain('____________________________<br>'.e($this->tenant->name))->toContain('____________________________<br>Synthetic Client GmbH');

    $this->get(srUrl($report, 'pdf'))->assertHeader('X-Robots-Tag', SetSecurityHeaders::ROBOTS)->assertHeader('Content-Type', 'application/pdf');
    expect((string) $this->get(srUrl($report, 'pdf'))->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
});

it('lays out the PDF of an Arabic report right to left', function () {
    srArabic();
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    [, $data, $pdf] = srHtml(srReport());
    expect([$data['dir'], $data['end']])->toBe(['rtl', 'left'])->and($pdf)->toStartWith('%PDF-');
});

it('writes the built-in Word template in bs, en and de, with signature lines', function () {
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $titles = [];
    foreach (['bs' => 'Servisni izvještaj', 'en' => 'Service report', 'de' => 'Leistungsnachweis'] as $locale => $title) {
        $this->company->update(['document_locale' => $locale]);
        $xml = srDocx(srReport());
        expect(@simplexml_load_string($xml))->not->toBeFalse()->and($xml)->toContain('____________________________')->toContain('Synthetic Client GmbH');
        $titles[$locale] = str_contains($xml, $title);
    }
    expect($titles)->toBe(['bs' => true, 'en' => true, 'de' => true]);
});

it('sums the hours of the workbook with a formula equal to the PDF', function () {
    app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', $this->controller);
    $second = srMember('employee');
    srBook($this->employee, '2026-10-05', 95, 'Setup');
    srBook($second, '2026-10-06', 50, 'Review');
    srBook($this->employee, '2026-10-07', 7, 'Call');
    $report = srReport();
    $content = $report->content();
    $sheet = srSheet($report);
    $total = srTotalRow($sheet);
    [$html, $data] = srHtml($report);

    expect($total)->toBe(5)
        ->and($sheet->getCell('E5')->getValue())->toBe('=SUM(E2:E4)')
        ->and((int) round($sheet->getCell('E5')->getCalculatedValue() * 1440))->toBe($content['minutes'])->toBe(152)
        ->and($html)->toContain('<strong>'.$data['hours']($content['minutes']).'</strong>')->toContain('<strong>2:32</strong>');
});

it('recalculates the hours total after one hour cell changes', function () {
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    srBook($this->employee, '2026-10-06', 30, 'Review');
    $sheet = srSheet(srReport());
    $sheet->getCell('E2')->setValue('=240/1440');

    expect((int) round($sheet->getCell('E4')->getCalculatedValue() * 1440))->toBe(270);
});

it('writes the amount total of the workbook as a formula equal to the PDF', function () {
    app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', $this->controller);
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    srBook($this->employee, '2026-10-06', 30, 'Review');
    $report = srReport();
    $sheet = srSheet($report);
    [$html, $data] = srHtml($report);
    $cell = $sheet->getCell('G4');

    expect((string) $cell->getValue())->toStartWith('=')
        ->and((int) round((float) $cell->getCalculatedValue() * 100))->toBe($report->content()['amounts']['EUR'])->toBe(15000)
        ->and($html)->toContain(e($data['format']->money(15000, 'EUR')));
});

it('writes the subtotals per person and per package of the workbook as formulas', function () {
    $second = srMember('employee');
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    srBook($second, '2026-10-06', 30, 'Review');
    $sheet = srSheet(srReport());
    $formulas = [];
    foreach ($sheet->getCellCollection()->getCoordinates() as $coordinate) {
        $value = $sheet->getCell($coordinate)->getValue();
        if (is_string($value) && str_starts_with($value, '=') && str_contains(strtoupper($value), 'SUMPRODUCT')) {
            $formulas[] = $value;
        }
    }

    // One subtotal per person (2) and per package (1).
    expect(count($formulas))->toBeGreaterThanOrEqual(3);
});

it('keeps the formulas of the workbook equal to the PDF for wildcard names and rounding per rate', function () {
    $star = $this->employee;
    $star->update(['name' => 'Ana*']);
    srRole($star, 'Junior Consultant', '1');
    $plain = srMember('employee');
    $plain->update(['name' => 'Ana']);
    srRole($plain, 'Technical Architect', '0.3');
    foreach (['2026-10-05', '2026-10-06', '2026-10-07'] as $date) {
        srBook($star, $date, 1, 'Call');
    }
    srBook($plain, '2026-10-08', 1, 'Call');
    $report = srReport();
    $content = $report->content();
    $sheet = srSheet($report);
    $total = srTotalRow($sheet);

    // Rounded once per rate: 3 minutes at 1 EUR are 0.05 (the rows alone give 0.06),
    // 1 minute at 0.30 EUR is 0.005, rounded half up to 0.01.
    expect($content['amounts'])->toBe(['EUR' => 6])
        ->and((int) round((float) $sheet->getCell("G{$total}")->getCalculatedValue() * 100))->toBe(6);

    $subtotals = [];
    for ($row = $total + 1; $row <= $sheet->getHighestDataRow('A'); $row++) {
        $name = (string) $sheet->getCell("A{$row}")->getValue();
        if (str_contains((string) $sheet->getCell("E{$row}")->getValue(), 'B$2')) {
            $subtotals[$name] = (int) round((float) $sheet->getCell("E{$row}")->getCalculatedValue() * 1440);
        }
    }
    expect($subtotals)->toEqual($content['totals']['user'])->toEqual(['Ana*' => 3, 'Ana' => 1]);
});

it('keeps workbook subtotals apart for names that differ in case only and for long names', function () {
    app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', $this->controller);
    $this->package->update(['name' => str_repeat('?*', 95)]);
    $this->employee->update(['name' => 'Ana Kovac']);
    $upper = srMember('employee');
    $upper->update(['name' => 'ANA KOVAC']);
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    srBook($upper, '2026-10-06', 30, 'Review');
    $report = srReport();
    $content = $report->content();
    $sheet = srSheet($report);
    $total = srTotalRow($sheet);

    $subtotals = ['user' => [], 'package' => []];
    for ($row = $total + 1; $row <= $sheet->getHighestDataRow('A'); $row++) {
        $formula = (string) $sheet->getCell("E{$row}")->getValue();
        $by = str_contains($formula, 'B$2') ? 'user' : (str_contains($formula, 'C$2') && ! str_contains($formula, 'F$2') ? 'package' : null);
        if ($by !== null) {
            $subtotals[$by][(string) $sheet->getCell("A{$row}")->getValue()] = (int) round((float) $sheet->getCell("E{$row}")->getCalculatedValue() * 1440);
        }
    }

    expect($subtotals['user'])->toEqual($content['totals']['user'])->toEqual(['Ana Kovac' => 60, 'ANA KOVAC' => 30])
        ->and($subtotals['package'])->toEqual($content['totals']['package'])
        ->and((int) round((float) $sheet->getCell("G{$total}")->getCalculatedValue() * 100))->toBe($content['amounts']['EUR'])->toBe(15000);
});

it('shows the hours of a correction as negative hours in the workbook, not as ########', function () {
    $entry = srBook($this->employee, '2026-10-05', 120, 'Setup');
    $this->actingAs($this->controller)->post("/timesheets/entries/{$entry->id}/corrections", ['minutes' => 60, 'reason' => 'typing error'])->assertSessionHasNoErrors();
    $sheet = srSheet(srReport());
    $negative = null;
    for ($row = 2; $row < srTotalRow($sheet); $row++) {
        if ((float) $sheet->getCell("E{$row}")->getCalculatedValue() < 0) {
            $negative = $row;
        }
    }

    // Spreadsheets show a negative time as ######## in the 1900 calendar; the 1904
    // calendar shows it with a minus sign. Every date of the workbook is text.
    expect($negative)->not->toBeNull()
        ->and($sheet->getParentOrThrow()->getExcelCalendar())->toBe(Date::CALENDAR_MAC_1904)
        ->and($sheet->getCell("E{$negative}")->getFormattedValue())->toBe('-1:00');
});

it('turns the sheet right to left for an Arabic report only', function () {
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $english = srSheet(srReport());
    srArabic();
    $arabic = srSheet(srReport());
    expect([$english->getRightToLeft(), $arabic->getRightToLeft()])->toBe([false, true]);
});

it('exports CSV as UTF-8 with BOM and escapes every formula start', function () {
    foreach (['2026-10-05' => '+SUM(A1)', '2026-10-06' => '-2+3', '2026-10-07' => '@cmd', '2026-10-08' => '=1+1', '2026-10-09' => 'Čišćenje đubreta'] as $date => $text) {
        srBook($this->employee, $date, 30, $text);
    }
    $report = srReport();
    $response = $this->get(srUrl($report, 'csv'))->assertOk();
    $csv = (string) $response->getContent();

    expect($response->headers->get('Content-Type'))->toBe('text/csv; charset=UTF-8')
        ->and($csv)->toStartWith("\xEF\xBB\xBF")
        ->toContain('"\'+SUM(A1)"')->toContain('"\'-2+3"')->toContain('"\'@cmd"')->toContain('"\'=1+1"')->toContain('"Čišćenje đubreta"')
        ->and(mb_check_encoding($csv, 'UTF-8'))->toBeTrue();
});

it('seals the content of a report with its SHA-256 hash and refuses changed content', function () {
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $report = srReport();
    expect($report->content_hash)->toBe(hash('sha256', $report->snapshot))->and(strlen($report->content_hash))->toBe(64);

    // A change outside the application is noticed, never shown.
    $changed = str_replace('Setup', 'Forged', $report->snapshot);
    DB::table('service_reports')->where('id', $report->id)->update(['snapshot' => $changed]);
    expect(fn () => $report->refresh()->content())->toThrow(LogicException::class);
    $this->actingAs($this->controller)->get(srUrl($report, 'pdf'))->assertServerError();
});

it('keeps reports in their tenant', function () {
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $report = srReport();
    $other = Tenant::factory()->withDomain('other.test')->create();
    $foreign = app(TenantContext::class)->run($other, function (): User {
        app(TenantModules::class)->enable('service_reports');
        app()->forgetScopedInstances();

        return srUser('controller');
    });
    app()->forgetScopedInstances();

    $formats = ['pdf', 'xlsx', 'docx', 'csv'];
    // Signed on this tenant's host, before any request goes to the other one.
    $ours = array_map(fn (string $as): string => srUrl($report, $as, $foreign), $formats);
    URL::forceRootUrl('http://other.test');
    $theirs = array_map(fn (string $as): string => srUrl($report, $as, $foreign), $formats);
    URL::forceRootUrl(null);
    expect($ours[0])->not->toStartWith('http://other.test');
    foreach (array_keys($formats) as $i) {
        // A link signed on the other host for its own user finds nothing.
        $this->actingAs($foreign)->get($theirs[$i])->assertNotFound();
        // A link of this tenant does not work on another host.
        $this->actingAs($foreign)->get((string) preg_replace('#^https?://[^/]+#', 'http://other.test', $ours[$i]))->assertForbidden();
    }
    $status = $this->post('http://other.test/service-reports', ['project_id' => $this->project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31'])->status();
    expect($status)->toBeIn([403, 404]);
    app(TenantContext::class)->set($this->tenant);
    expect(ServiceReport::query()->count())->toBe(1);
});

it('refuses a report whose total no amount holds, and keeps whole numbers below (QA-07)', function () {
    app(Rates::class)->add('tenant', null, '400000000', 'EUR', '2026-01-01', $this->controller);
    $second = app(WorkBreakdown::class)->add($this->project, ['name' => 'Support', 'billable' => true, 'contract_id' => $this->contract->id], null);
    srBook($this->employee, '2026-10-05', 1440, 'Day one');
    $entry = app(Timesheets::class)->book($this->employee, $second->id, '2026-10-06', 1440, 'Day two');
    app(Timesheets::class)->submitWeek($this->employee, '2026-10-06');
    app(Timesheets::class)->approve($this->controller, [(string) $entry?->id]);

    // Each day is 960000000000 minor units; both together are more than an amount holds.
    $this->actingAs($this->controller)->post('/service-reports', ['project_id' => $this->project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31', 'with_amounts' => true])
        ->assertSessionHasErrors(['period_from' => 'The amounts of this period are too large for one report. Choose a shorter period.']);
    expect(ServiceReport::query()->count())->toBe(0);

    $report = srReport(['period_to' => '2026-10-05']);
    expect($report->content()['amounts'])->toBe(['EUR' => 960_000_000_000])->and($report->snapshot)->toContain('"EUR":960000000000');
});

it('lists the reports a person may see, also behind 500 newer ones of other projects (QA-07)', function () {
    $other = Project::query()->create(['number' => 'P-00002', 'name' => 'Other', 'company_id' => $this->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $lead = srUser('project_lead');
    ProjectMember::query()->create(['project_id' => $other->id, 'user_id' => $lead->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id]);
    app()->forgetScopedInstances();
    $row = fn (string $project, int $n, string $at, bool $amounts): array => [
        'id' => strtolower((string) Str::ulid()), 'tenant_id' => $this->tenant->id, 'number' => sprintf('SR-2026-%04d', $n), 'project_id' => $project, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31',
        'locale' => 'en', 'with_amounts' => $amounts, 'snapshot' => '{}', 'content_hash' => hash('sha256', '{}'), 'created_by' => $this->controller->id, 'created_at' => $at, 'updated_at' => $at,
    ];
    // The own report is the oldest; one with amounts stays hidden from a lead without amounts.
    DB::table('service_reports')->insert([$row($other->id, 1, '2026-11-01 08:00:00', false), $row($other->id, 2, '2026-11-01 09:00:00', true)]);
    foreach (array_chunk(range(3, 502), 100) as $chunk) {
        DB::table('service_reports')->insert(array_map(fn (int $n): array => $row($this->project->id, $n, '2026-11-02 08:00:00', false), $chunk));
    }

    $this->actingAs($lead)->get('/service-reports')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
        ->has('reports', 1)->where('reports.0.number', 'SR-2026-0001'));
    $this->actingAs($this->controller)->get('/service-reports')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->has('reports', 500));
});

it('totals the hours per job role and per service category, equal in the sealed content, the PDF and the workbook', function () {
    $this->package->update(['service_category' => 'development']);
    $support = app(WorkBreakdown::class)->add($this->project, ['name' => 'Support', 'billable' => true, 'contract_id' => $this->contract->id], null);
    $junior = $this->employee;
    $senior = srMember('employee');
    $nobody = srMember('employee');
    srRole($junior, 'Junior Consultant', '80');
    srRole($senior, 'Senior IT Project Lead', '100');
    app(Rates::class)->add('tenant', null, '50', 'EUR', '2026-01-01', $this->controller);
    srBook($junior, '2026-10-05', 120, 'Setup');
    srBook($senior, '2026-10-06', 90, 'Planning', $support);
    srBook($nobody, '2026-10-07', 45, 'Call', $support);
    srBook($junior, '2026-10-08', 30, 'Review', $support);
    $report = srReport();
    $content = $report->content();

    expect($content['totals']['role'])->toEqual(['Junior Consultant' => 150, 'Senior IT Project Lead' => 90, 'No job role' => 45])
        ->and($content['totals']['category'])->toEqual(['Development' => 120, 'No service category' => 165])
        ->and(array_sum($content['totals']['role']))->toBe($content['minutes'])
        ->and(array_sum($content['totals']['category']))->toBe($content['minutes']);

    // The workbook adds the rows up by formula and gets the sealed totals.
    $sheet = srSheet($report);
    expect(srSubtotals($sheet, 'H'))->toEqual($content['totals']['role'])
        ->and(srSubtotals($sheet, 'I'))->toEqual($content['totals']['category']);

    [$html, $data] = srHtml($report);
    expect($html)->toContain('Hours per job role')->toContain('Hours per service category')
        ->toContain('<tr><td>Junior Consultant</td><td class="num">'.$data['hours'](150).'</td></tr>')
        ->toContain('<tr><td>No service category</td><td class="num">2:45</td></tr>');
    expect(srDocx($report))->toContain('Hours per job role')->toContain('Hours per service category')->toContain('No job role')->toContain('Development');
});

it('counts the hours of a person under the job role of each day when the role changes mid month', function () {
    $consultant = JobRole::query()->create(['name' => 'Junior Consultant']);
    $architect = JobRole::query()->create(['name' => 'Technical Architect']);
    UserJobRole::query()->create(['user_id' => $this->employee->id, 'job_role_id' => $consultant->id, 'valid_from' => '2026-01-01', 'valid_to' => '2026-10-15']);
    UserJobRole::query()->create(['user_id' => $this->employee->id, 'job_role_id' => $architect->id, 'valid_from' => '2026-10-16']);
    srBook($this->employee, '2026-10-15', 60, 'Last day as consultant');
    srBook($this->employee, '2026-10-16', 30, 'First day as architect');
    $report = srReport(['with_amounts' => false]);
    $content = $report->content();

    expect(array_column($content['lines'], 'role'))->toBe(['Junior Consultant', 'Technical Architect'])
        ->and($content['totals']['role'])->toEqual(['Junior Consultant' => 60, 'Technical Architect' => 30])
        ->and(srSubtotals(srSheet($report), 'H'))->toEqual($content['totals']['role']);
});

it('puts entries without job role or service category into a group named in the document language', function () {
    $this->company->update(['document_locale' => 'de']);
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $report = srReport();
    $content = $report->content();

    expect($content['totals']['role'])->toEqual(['Keine Rolle' => 60])
        ->and($content['totals']['category'])->toEqual(['Keine Leistungsart' => 60])
        ->and(srSubtotals(srSheet($report), 'I'))->toEqual(['Keine Leistungsart' => 60]);
    [$html] = srHtml($report);
    expect($html)->toContain('Stunden je Rolle')->toContain('Stunden je Leistungsart')->toContain('Keine Rolle');
});

it('still renders a report sealed before the totals per job role and service category', function () {
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $report = srReport();
    $old = $report->content();
    unset($old['totals']['role'], $old['totals']['category']);
    $old['lines'] = array_map(fn (array $l): array => array_diff_key($l, ['role' => 0, 'category' => 0]), $old['lines']);
    $snapshot = CanonicalJson::encode($old);
    DB::table('service_reports')->where('id', $report->id)->update(['snapshot' => $snapshot, 'content_hash' => hash('sha256', $snapshot)]);
    $report->refresh();

    [$html, , $pdf] = srHtml($report);
    $sheet = srSheet($report);
    expect($pdf)->toStartWith('%PDF-')->and($html)->toContain('Hours per person')->not->toContain('Hours per job role')
        ->and(srTotalRow($sheet))->toBe(3)->and((string) $sheet->getCell('H1')->getValue())->toBe('')
        ->and(srDocx($report))->toContain('Hours per person')->not->toContain('Hours per job role');
});

it('puts the tenant logo into the PDF and the Word document', function () {
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $report = srReport();
    [$html, , $pdf] = srHtml($report);
    expect($html)->not->toContain('<img')->and($pdf)->not->toContain('/Subtype /Image');

    Storage::fake('local');
    $logo = app(FileStore::class)->store(UploadedFile::fake()->image('logo.png', 120, 40), 'logos', $this->controller, 'logo');
    app(Brand::class)->save(['logo_file_id' => $logo->id], $this->controller);
    [$html, $data, $pdf] = srHtml($report);

    // Embedded in the file, never fetched from a URL.
    expect($data['logo'])->toStartWith('data:image/png;base64,')
        ->and($html)->toContain('<img src="data:image/png;base64,')
        ->and($pdf)->toContain('/Subtype /Image')
        ->and(srDocx($report))->toContain('<v:imagedata');
});

it('puts a WebP logo into the PDF and the Word document as well', function () {
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $report = srReport();
    Storage::fake('local');
    $logo = app(FileStore::class)->store(UploadedFile::fake()->image('logo.webp', 120, 40), 'logos', $this->controller, 'logo');
    app(Brand::class)->save(['logo_file_id' => $logo->id], $this->controller);
    [$html, , $pdf] = srHtml($report);

    expect($logo->mime_type)->toBe('image/webp')
        ->and($html)->toContain('<img src="data:image/')
        ->and($pdf)->toContain('/Subtype /Image')
        ->and(srDocx($report))->toContain('<v:imagedata');
});

it('links the list to downloads that stay valid and lead to a fresh signed link that expires, never indexed', function () {
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $report = srReport();
    $links = [];
    $this->actingAs($this->controller)->get('/service-reports')->assertInertia(function (AssertableInertia $p) use (&$links): void {
        $p->where('reports.0.downloads', function (mixed $d) use (&$links): bool {
            $links = collect($d)->all();

            return true;
        });
    });

    expect(array_keys($links))->toEqualCanonicalizing(['pdf', 'xlsx', 'docx', 'csv']);
    $signed = [];
    foreach ($links as $as => $link) {
        // The link of the list holds no signature, so it does not die with the page.
        expect($link)->toBe("/service-reports/{$report->id}/download/{$as}");
        $signed[$as] = (string) $this->get($link)->assertRedirect()->headers->get('Location');
        expect($signed[$as])->toContain("/service-reports/{$report->id}/{$as}?")->toContain('expires=')->toContain("for={$this->controller->id}")->toContain('signature=');
        $this->get($signed[$as])->assertOk()->assertHeader('X-Robots-Tag', SetSecurityHeaders::ROBOTS);
    }

    // A page open for longer: the old signed links expire, the links of the list still work.
    $this->travel(6)->minutes();
    foreach ($links as $as => $link) {
        $this->get($signed[$as])->assertForbidden();
        $this->get((string) $this->get($link)->assertRedirect()->headers->get('Location'))->assertOk();
    }
});

it('checks permission and tenant before it hands out a signed link', function () {
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $priced = srReport();
    $lead = srMember('project_lead', 'project_lead');
    $outsider = srUser('employee');

    $this->actingAs($this->controller)->get("/service-reports/{$priced->id}/download/pdf")->assertRedirect();
    // Refused as the file routes refuse: hidden reports look like missing ones.
    $this->actingAs($lead)->get("/service-reports/{$priced->id}/download/pdf")->assertNotFound();
    $this->actingAs($outsider)->get("/service-reports/{$priced->id}/download/csv")->assertNotFound();
    $this->actingAs($this->controller)->get("/service-reports/{$priced->id}/download/exe")->assertNotFound();

    $other = Tenant::factory()->withDomain('other.test')->create();
    $foreign = app(TenantContext::class)->run($other, function (): User {
        app(TenantModules::class)->enable('service_reports');
        app()->forgetScopedInstances();

        return srUser('controller');
    });
    app()->forgetScopedInstances();
    foreach (['pdf', 'xlsx', 'docx', 'csv'] as $as) {
        $this->actingAs($foreign)->get("http://other.test/service-reports/{$priced->id}/download/{$as}")->assertNotFound();
    }
});

it('refuses report downloads without a valid signature', function () {
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $report = srReport();
    $other = srReport();
    $this->actingAs($this->controller);

    foreach (['pdf', 'xlsx', 'docx', 'csv'] as $as) {
        $this->get("/service-reports/{$report->id}/{$as}")->assertForbidden();
        $this->get(srUrl($report, $as).'0')->assertForbidden();
        $this->get(str_replace($report->id, $other->id, srUrl($report, $as)))->assertForbidden();
        $this->get(srUrl($report, $as, minutes: -1))->assertForbidden();
    }
});

it('still checks the permission and the user behind a signed link', function () {
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $priced = srReport();
    $lead = srMember('project_lead', 'project_lead');
    $outsider = srUser('employee');

    // A report with amounts stays hidden from a lead without the right to amounts, and every report from an outsider.
    $this->actingAs($lead)->get(srUrl($priced, 'pdf', $lead))->assertNotFound();
    $this->actingAs($outsider)->get(srUrl($priced, 'csv', $outsider))->assertNotFound();
    // A link made for someone else does not work.
    $plain = srReport(['with_amounts' => false]);
    $this->actingAs($lead)->get(srUrl($plain, 'pdf', $lead))->assertOk();
    $this->actingAs($lead)->get(srUrl($plain, 'pdf'))->assertForbidden();
});

/*
 * S-0957: approval freezes the files, a change of the time marks the report
 * outdated, a new version keeps the old one.
 */

function srApprove(ServiceReport $report, ?User $as = null): ServiceReport
{
    test()->actingAs($as ?? test()->controller)->post("/service-reports/{$report->id}/approve")->assertSessionHasNoErrors()->assertRedirect();

    return $report->refresh();
}

/** @return array<string, ServiceReportFile> by format */
function srFiles(ServiceReport $report): array
{
    return ServiceReportFile::query()->where('service_report_id', $report->id)->get()->keyBy('format')->all();
}

it('freezes the four files of an approved report with their SHA-256 hash and serves the stored bytes', function () {
    Storage::fake('local');
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $report = srApprove(srReport());

    expect($report->approved_at?->toDateTimeString())->toBe('2026-11-05 09:00:00')->and($report->approved_by)->toBe($this->controller->id);
    $files = srFiles($report);
    expect(array_keys($files))->toEqualCanonicalizing(['pdf', 'docx', 'xlsx', 'csv']);
    foreach ($files as $as => $file) {
        $stored = (string) Storage::disk('local')->get($file->path);
        expect($file->sha256)->toBe(hash('sha256', $stored))->and($file->size_bytes)->toBe(strlen($stored))
            // The bytes of the approval, not a new rendering.
            ->and((string) $this->get(srUrl($report, $as))->assertOk()->getContent())->toBe($stored);
    }
    expect($files['pdf']->path)->not->toContain($report->number)
        ->and(AuditEntry::query()->where('action', 'service_reports.approved')->sole()->contextData())->toMatchArray(['number' => 'SR-2026-0001', 'version' => 1, 'pdf' => $files['pdf']->sha256]);

    // A stored file that was changed is never served.
    Storage::disk('local')->put($files['csv']->path, 'forged');
    $this->get(srUrl($report, 'csv'))->assertServerError();
});

it('never changes an approved report and approves it once', function () {
    Storage::fake('local');
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $report = srApprove(srReport());
    $file = srFiles($report)['pdf'];

    expect(fn () => $report->update(['snapshot' => '{}']))->toThrow(LogicException::class)
        ->and(fn () => $report->refresh()->update(['approved_at' => now()->addDay()]))->toThrow(LogicException::class)
        ->and(fn () => $file->update(['sha256' => str_repeat('0', 64)]))->toThrow(LogicException::class)
        ->and(fn () => $file->delete())->toThrow(LogicException::class);
    $this->actingAs($this->controller)->post("/service-reports/{$report->id}/approve")->assertSessionHasErrors('report');
    expect(ServiceReportFile::query()->count())->toBe(4);
});

it('marks an approved report outdated when its time is corrected and makes v2 with the same number, v1 unchanged', function () {
    Storage::fake('local');
    $entry = srBook($this->employee, '2026-10-05', 60, 'Setup');
    $v1 = srApprove(srReport());
    $hash = $v1->content_hash;
    $pdf = (string) $this->get(srUrl($v1, 'pdf'))->getContent();
    expect($v1->outdated_at)->toBeNull();

    // Time of another period leaves it as it is.
    srBook($this->employee, '2026-11-02', 30, 'November');
    expect($v1->refresh()->outdated_at)->toBeNull();

    app(Timesheets::class)->correct($this->controller, $entry, 90, 'forgot half an hour');
    expect($v1->refresh()->outdated_at)->not->toBeNull();
    $this->actingAs($this->controller)->get('/service-reports')->assertInertia(fn (AssertableInertia $p) => $p
        ->where('reports.0.version', 1)->where('reports.0.status', 'outdated')->where('reports.0.may_version', true));

    $this->post("/service-reports/{$v1->id}/versions")->assertSessionHasNoErrors()->assertRedirect();
    $v2 = ServiceReport::query()->where('version', 2)->sole();
    expect([$v2->number, $v2->version, $v2->approved_at, $v2->content()['minutes'], $v2->content()['number']])->toBe(['SR-2026-0001', 2, null, 90, 'SR-2026-0001 v2'])
        ->and(AuditEntry::query()->where('action', 'service_reports.version_created')->sole()->contextData())->toMatchArray(['number' => 'SR-2026-0001', 'version' => 2]);

    // v1 stays as it was approved, with its files.
    $v1->refresh();
    expect([$v1->content_hash, $v1->content()['minutes'], $v1->version])->toBe([$hash, 60, 1])
        ->and((string) $this->get(srUrl($v1, 'pdf'))->assertOk()->getContent())->toBe($pdf);
    $this->get('/service-reports')->assertInertia(fn (AssertableInertia $p) => $p->has('reports', 2)
        ->where('reports.0.version', 2)->where('reports.0.status', 'draft')->where('reports.1.version', 1)->where('reports.1.status', 'outdated')->where('reports.1.may_version', false));

    // Only the last version, and only once it is approved, gets a new version.
    $this->post("/service-reports/{$v1->id}/versions")->assertSessionHasErrors('report');
    $this->post("/service-reports/{$v2->id}/versions")->assertSessionHasErrors('report');
    srApprove($v2);
    $this->post("/service-reports/{$v2->id}/versions")->assertSessionHasNoErrors();
    expect(ServiceReport::query()->where('number', 'SR-2026-0001')->orderBy('version')->pluck('version')->all())->toBe([1, 2, 3]);
});

it('refuses to approve a report whose time changed after it was generated', function () {
    $entry = srBook($this->employee, '2026-10-05', 60, 'Setup');
    $report = srReport();
    app(Timesheets::class)->correct($this->controller, $entry, 90, 'later');

    $this->actingAs($this->controller)->post("/service-reports/{$report->id}/approve")->assertSessionHasErrors('report');
    expect($report->refresh()->approved_at)->toBeNull();
});

it('lets the project lead of the project or a role with the approve permission approve, nobody else', function () {
    Storage::fake('local');
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $lead = srMember('project_lead', 'project_lead');
    $plain = srReport(['with_amounts' => false], $lead);
    $outsider = srUser('employee');
    $otherLead = srUser('project_lead');

    // Who sees the report without the right to approve it is refused; others do not see it.
    $leads = ProjectRole::query()->where('key', 'project_lead')->firstOrFail();
    app(RoleManager::class)->revokeInProject($leads, ['service_reports.approve']);
    app()->forgetScopedInstances();
    $this->actingAs($lead)->post("/service-reports/{$plain->id}/approve")->assertForbidden();
    app(RoleManager::class)->grantInProject($leads, ['service_reports.approve']);
    app()->forgetScopedInstances();
    $this->actingAs($outsider)->post("/service-reports/{$plain->id}/approve")->assertNotFound();
    $this->actingAs($otherLead)->post("/service-reports/{$plain->id}/approve")->assertNotFound();
    expect($plain->refresh()->approved_at)->toBeNull();

    $this->actingAs($lead)->get('/service-reports')->assertInertia(fn (AssertableInertia $p) => $p->where('reports.0.may_approve', true)->where('reports.0.status', 'draft'));
    srApprove($plain, $lead);
    expect($plain->approved_by)->toBe($lead->id);

    // The controller approves by role.
    srBook($this->employee, '2026-10-06', 30, 'Review');
    srApprove(srReport());
});

it('keeps approval and versions in their tenant', function () {
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $report = srReport();
    $own = url("/service-reports/{$report->id}/approve");
    $other = Tenant::factory()->withDomain('other.test')->create();
    $foreign = app(TenantContext::class)->run($other, function (): User {
        app(TenantModules::class)->enable('service_reports');
        app()->forgetScopedInstances();

        return srUser('controller');
    });
    app()->forgetScopedInstances();

    $this->actingAs($foreign)->post("http://other.test/service-reports/{$report->id}/approve")->assertNotFound();
    $this->actingAs($foreign)->post("http://other.test/service-reports/{$report->id}/versions")->assertNotFound();
    app(TenantContext::class)->set($this->tenant);
    expect($report->refresh()->approved_at)->toBeNull()->and(ServiceReport::query()->count())->toBe(1);

    // On the host of its own tenant the same report is approved.
    Storage::fake('local');
    $this->actingAs($this->controller)->post($own)->assertSessionHasNoErrors()->assertRedirect();
    expect($report->refresh()->approved_at)->not->toBeNull();
});

it('approves and makes versions through the API with a token scope', function () {
    Storage::fake('local');
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $report = srReport();
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    $read = app(ApiTokens::class)->create($this->controller, 'r', ['core:read'], 30)['secret'];
    $this->withToken($read)->postJson("/api/v1/service-reports/{$report->id}/approve")->assertForbidden();
    app('auth')->forgetGuards();

    $secret = app(ApiTokens::class)->create($this->controller, 'w', ['service_reports:write'], 30)['secret'];
    $this->withToken($secret)->postJson("/api/v1/service-reports/{$report->id}/approve")->assertOk()
        ->assertJsonPath('number', 'SR-2026-0001')->assertJsonPath('version', 1)->assertJsonPath('status', 'approved')
        ->assertJsonPath('files.pdf', srFiles($report)['pdf']->sha256);
    $this->postJson("/api/v1/service-reports/{$report->id}/approve")->assertUnprocessable();
    $this->postJson("/api/v1/service-reports/{$report->id}/versions")->assertCreated()->assertJsonPath('version', 2)->assertJsonPath('status', 'draft');
});

/*
 * Review of S-0957 and S-0961: race of a correction with the generation,
 * upgrade of existing tenants, rights of a new version, stored files.
 */

/** Approved time that records its reads and can approve a correction right after the first one. */
final class ServiceReportTimeSpy implements ApprovedTime
{
    /** @var list<string> */
    public array $log = [];

    public ?Closure $after = null;

    public function __construct(private readonly ApprovedTime $inner) {}

    public function between(string $projectId, string $from, string $to): array
    {
        $this->log[] = 'time';
        $rows = $this->inner->between($projectId, $from, $to);
        if ($this->after !== null) {
            $after = $this->after;
            $this->after = null;
            $after();
        }

        return $rows;
    }

    public function ofProjects(array $projectIds, string $from, string $to): array
    {
        return $this->inner->ofProjects($projectIds, $from, $to);
    }

    public function ofPerson(string $userId, string $from, string $to): array
    {
        return $this->inner->ofPerson($userId, $from, $to);
    }

    public function sums(string $from, string $to): array
    {
        return $this->inner->sums($from, $to);
    }

    public function first(string $from, string $to, int $limit): array
    {
        return $this->inner->first($from, $to, $limit);
    }

    public function openCount(string $projectId, string $from, string $to): int
    {
        return $this->inner->openCount($projectId, $from, $to);
    }

    public function openOfPerson(string $userId, array $projectIds, string $from, string $to): int
    {
        return $this->inner->openOfPerson($userId, $projectIds, $from, $to);
    }

    public function billableOf(string $userId): array
    {
        return $this->inner->billableOf($userId);
    }

    public function worked(string $projectId, string $userId): bool
    {
        return $this->inner->worked($projectId, $userId);
    }

    public function approvedQuery(string|array $projectIds, ?string $from = null, ?string $to = null): Builder
    {
        return $this->inner->approvedQuery($projectIds, $from, $to);
    }
}

function srSpy(): ServiceReportTimeSpy
{
    $spy = new ServiceReportTimeSpy(app(ApprovedTime::class));
    app()->instance(ApprovedTime::class, $spy);
    DB::listen(function ($query) use ($spy): void {
        // MySQL and MariaDB quote names with backticks, the other databases with double quotes.
        $sql = str_replace('`', '"', $query->sql);
        if (preg_match('/from "projects" where .*"projects"\."id" = \?/', $sql) === 1) {
            $spy->log[] = 'lock';
        } elseif (preg_match('/from "service_reports" where .*"project_id" = \?/', $sql) === 1) {
            $spy->log[] = 'reports';
        }
    });

    return $spy;
}

it('takes the lock of the project before it reads the time, and the outdated mark waits for the same lock', function () {
    $entry = srBook($this->employee, '2026-10-05', 60, 'Setup');
    $spy = srSpy();
    srReport();
    expect(array_values(array_intersect($spy->log, ['lock', 'time'])))->toBe(['lock', 'time']);

    $spy->log = [];
    app(Timesheets::class)->correct($this->controller, $entry, 90, 'later');
    $first = array_search('reports', $spy->log, true);
    expect($first)->not->toBeFalse()->and(array_search('lock', $spy->log, true))->toBeLessThan($first);
});

it('refuses to approve a report whose time was corrected while it was generated', function () {
    Storage::fake('local');
    $entry = srBook($this->employee, '2026-10-05', 60, 'Setup');
    $spy = srSpy();
    // The correction comes in right after the report read the time.
    $spy->after = fn () => app(Timesheets::class)->correct($this->controller, $entry, 90, 'later');
    $report = srReport();
    expect($report->content()['minutes'])->toBe(60)->and($report->outdated_at)->toBeNull();

    $this->actingAs($this->controller)->post("/service-reports/{$report->id}/approve")->assertSessionHasErrors('report');
    expect($report->refresh()->approved_at)->toBeNull()->and(ServiceReportFile::query()->count())->toBe(0);
});

it('asks for the password again before an approval in the browser', function () {
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $report = srReport();
    $this->flushSession();
    $this->actingAs($this->controller)->post("/service-reports/{$report->id}/approve")->assertRedirect(route('password.confirm'));
    expect($report->refresh()->approved_at)->toBeNull();
});

it('grants the approval once to the system roles of tenants that had service reports before, and keeps a later revoke', function () {
    $upgrade = fn () => (require base_path('modules/ServiceReports/Database/Migrations/2026_12_08_090100_grant_service_reports_approve.php'))->up();
    $roles = fn (): array => [
        'admin' => app(Permissions::class)->allows(srUser('admin'), 'service_reports.approve'),
        'controller' => app(Permissions::class)->allows(srUser('controller'), 'service_reports.approve'),
        'lead' => DB::table('project_role_permissions')->where('project_role_id', ProjectRole::query()->where('key', 'project_lead')->value('id'))->where('permission_key', 'service_reports.approve')->exists(),
    ];
    // As before the update: service reports enabled, nobody holds the new right; a custom role generates.
    $manager = app(RoleManager::class);
    foreach (['admin', 'controller'] as $key) {
        $manager->revokePermissions(Role::query()->where('key', $key)->firstOrFail(), ['service_reports.approve']);
    }
    $manager->revokeInProject(ProjectRole::query()->where('key', 'project_lead')->firstOrFail(), ['service_reports.approve']);
    $custom = Role::query()->create(['key' => 'billing', 'name_string' => 'Billing', 'is_system' => false]);
    $manager->grant($custom, ['service_reports.generate']);
    DB::table('tenant_upgrades')->delete();
    app()->forgetScopedInstances();
    expect($roles())->toBe(['admin' => false, 'controller' => false, 'lead' => false]);

    $upgrade();
    app()->forgetScopedInstances();
    expect($roles())->toBe(['admin' => true, 'controller' => true, 'lead' => true])
        ->and(DB::table('role_permissions')->where('role_id', $custom->id)->where('permission_key', 'service_reports.approve')->exists())->toBeFalse()
        ->and(AuditEntry::query()->where('action', 'upgrade.applied')->sole()->contextData())->toMatchArray(['step' => 'service_reports.approve', 'by' => 'upgrade']);

    // A revoke after the update stays; the step never runs twice.
    $manager->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['service_reports.approve']);
    $upgrade();
    app()->forgetScopedInstances();
    expect($roles()['controller'])->toBeFalse()->and(AuditEntry::query()->where('action', 'upgrade.applied')->count())->toBe(1);
});

it('needs the right to generate in the project as well for a new version', function () {
    Storage::fake('local');
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $lead = srMember('project_lead', 'project_lead');
    $report = srApprove(srReport(['with_amounts' => false], $lead), $lead);
    app(RoleManager::class)->revokeInProject(ProjectRole::query()->where('key', 'project_lead')->firstOrFail(), ['service_reports.generate']);
    app()->forgetScopedInstances();

    $this->actingAs($lead)->get('/service-reports')->assertInertia(fn (AssertableInertia $p) => $p->where('reports.0.may_version', false));
    $this->post("/service-reports/{$report->id}/versions")->assertForbidden();

    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['service_reports.generate']);
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    $secret = app(ApiTokens::class)->create($this->controller, 'w', ['service_reports:write'], 30)['secret'];
    $this->withToken($secret)->postJson("/api/v1/service-reports/{$report->id}/versions")->assertForbidden();
    expect(ServiceReport::query()->count())->toBe(1);
});

it('deletes the files it wrote when the approval fails', function () {
    Storage::fake('local');
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $report = srReport();
    ServiceReportFile::created(function (ServiceReportFile $file): void {
        if ($file->format === 'csv') {
            throw new RuntimeException('disk full');
        }
    });

    expect(fn () => app(Reports::class)->approve($report, $this->controller))->toThrow(RuntimeException::class);
    expect(Storage::disk('local')->allFiles())->toBe([])->and($report->refresh()->approved_at)->toBeNull();
});

it('writes an audit entry when a stored file does not match its hash', function () {
    Storage::fake('local');
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $report = srApprove(srReport());
    $csv = srFiles($report)['csv'];
    Storage::disk('local')->put($csv->path, 'forged');

    $this->get(srUrl($report, 'csv'))->assertServerError();
    expect(AuditEntry::query()->where('action', 'service_reports.file_mismatch')->sole()->contextData())->toMatchArray(['number' => 'SR-2026-0001', 'format' => 'csv', 'expected' => $csv->sha256]);
});

it('puts a hash of the billable entries into the approval', function () {
    Storage::fake('local');
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $report = srApprove(srReport());
    expect(AuditEntry::query()->where('action', 'service_reports.approved')->sole()->contextData()['entries'] ?? null)->toBe(hash('sha256', (string) $report->entries));
});

it('shows the amount per work package and rate as the basis of the rounding in the PDF and the Word document', function () {
    $senior = srMember('employee');
    srRole($this->employee, 'Junior Consultant', '1');
    srRole($senior, 'Technical Architect', '0.3');
    foreach (['2026-10-05', '2026-10-06', '2026-10-07'] as $date) {
        srBook($this->employee, $date, 1, 'Check');
    }
    srBook($senior, '2026-10-08', 61, 'Review');
    $report = srReport();
    // 3 minutes at 1.00 are 0.05, 61 minutes at 0.30 are 0.31: 0.36 in all, the rows alone 0.37.
    expect($report->content()['amounts'])->toBe(['EUR' => 36]);

    [$html] = srHtml($report);
    // Amounts hold a no-break space.
    $text = preg_replace('/\s+/u', ' ', strip_tags($html));
    expect($text)->toContain('Per work package and rate')->toContain('Per work package and rateHoursRateAmount 1 Consulting0:031.00EUR 0.05 1 Consulting1:010.30EUR 0.31')
        ->toContain('The amounts of the entries are for information; the amount is rounded once per work package and rate.');
    $docx = preg_replace('/\s+/u', ' ', strip_tags(srDocx($report)));
    expect($docx)->toContain('Per work package and rateHoursRateAmount1 Consulting0:031.00EUR 0.051 Consulting1:010.30EUR 0.31')->toContain('rounded once per work package and rate');
});

/*
 * BL-045: Arabic texts of the report (S-0954), Western digits in documents
 * (QA-12, ADR-0005 section 3) and isolated Latin text in right to left
 * documents (QA-13, ADR-0005 section 8).
 */

/** Arabic as a language somebody has read, and the client's document language. */
function srArabic(): void
{
    config(['i18n.locales' => ['bs', 'en', 'de', 'ar'], 'i18n.preview' => []]);
    app()->forgetInstance(Locales::class);
    app()->forgetScopedInstances();
    test()->company->update(['document_locale' => 'ar']);
}

/** The text of the run of a Word document that ends with $text, with its run properties. */
function srRun(string $docx, string $text): string
{
    return preg_match('#<w:r>(?:(?!</w:r>).)*?'.preg_quote(e($text), '#').'</w:t></w:r>#s', $docx, $m) === 1 ? $m[0] : '';
}

it('writes an Arabic report with Arabic texts in the PDF, the Word document and the workbook (BL-045)', function () {
    srArabic();
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $report = srReport();

    expect($report->content()['labels']['service_reports:document.title'] ?? null)->toBe('تقرير الخدمة');
    [$html] = srHtml($report);
    expect($html)->toContain('تقرير الخدمة')->toContain('الساعات حسب الشخص')->not->toContain('Servisni izvještaj')
        ->and(srDocx($report))->toContain('تقرير الخدمة')->not->toContain('Servisni izvještaj')
        ->and((string) srSheet($report)->getCell('A1')->getValue())->toBe('التاريخ');
});

it('shows Western digits in the dates, hours, rates and amounts of an Arabic document, set in one place (QA-12)', function () {
    srArabic();
    app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', $this->controller);
    srBook($this->employee, '2026-10-05', 90, 'Setup');
    $report = srReport();
    $native = '/[\x{0660}-\x{0669}\x{06F0}-\x{06F9}\x{066B}\x{066C}]/u';
    // Without the marks of direction the formats put between the parts of a date.
    $plain = fn (string $text): string => str_replace(["\u{200F}", "\u{200E}", "\u{061C}"], '', $text);

    [$html] = srHtml($report);
    expect($plain(strip_tags($html)))->not->toMatch($native)->toContain('05/10/2026')->toContain('1:30')->toContain('100.00')->toContain('150.00')
        ->and($plain(strip_tags(srDocx($report))))->not->toMatch($native)->toContain('05/10/2026')->toContain('150.00');

    // One setting: emptied, the document shows the digits of the language again.
    config(['i18n.document_digits' => null]);
    [$html] = srHtml(srReport());
    expect(strip_tags($html))->toMatch($native);
});

it('isolates Latin names, descriptions and numbers in a right to left document only (QA-13)', function () {
    srArabic();
    $this->employee->update(['name' => 'Ana Kovac Jr.']);
    srBook($this->employee, '2026-10-05', 60, 'Setup of the analysis.');
    $report = srReport(['with_amounts' => false]);

    [$html] = srHtml($report);
    expect($html)->toContain('<bdi>Setup of the analysis.</bdi>')->toContain('<bdi>Ana Kovac Jr.</bdi>')->toContain('<bdi>Synthetic Client GmbH</bdi>')
        ->toContain('<bdi>P-00001 GG Operations</bdi>')->toContain('<bdi>SR-2026-0001</bdi>')->toContain('<bdi>1:00</bdi>');
    // In Word a run marked right to left lays out its punctuation right to left: Latin text has its own run without the mark.
    $docx = srDocx($report);
    expect(srRun($docx, 'Setup of the analysis.'))->not->toBe('')->not->toContain('<w:rtl/>')
        ->and(srRun($docx, 'Synthetic Client GmbH'))->not->toBe('')->not->toContain('<w:rtl/>')
        ->and(srRun($docx, 'الوصف'))->toContain('<w:rtl/>');

    $this->company->update(['document_locale' => 'en']);
    [$html] = srHtml(srReport(['with_amounts' => false]));
    expect($html)->not->toContain('<bdi>');
});

/*
 * S-0953 (BL-044): presets per work package, person and contract of a project,
 * the periods week, month and quarter, contract and hour budget in the header.
 */

it('makes a report for a work package with its sub-packages, for one person or for one contract of the project (S-0953)', function () {
    $sub = app(WorkBreakdown::class)->add($this->project, ['name' => 'Workshops', 'billable' => true, 'contract_id' => $this->contract->id], $this->package->id);
    $other = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'SOW-2026-04', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    $support = app(WorkBreakdown::class)->add($this->project, ['name' => 'Support', 'billable' => true, 'contract_id' => $other->id], null);
    $second = srMember('employee');
    // A fixed name with an apostrophe: random names with one made this test fail now and then (QA-27).
    $second->forceFill(['name' => "Ana O'Neil"])->save();
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    srBook($this->employee, '2026-10-06', 30, 'Workshop', $sub);
    srBook($second, '2026-10-07', 45, 'Ticket', $support);
    $minutes = fn (array $preset): int => srReport([...$preset, 'with_amounts' => false])->content()['minutes'];

    expect($minutes(['scope' => 'work_package', 'scope_id' => $this->package->id]))->toBe(90)
        ->and($minutes(['scope' => 'work_package', 'scope_id' => $sub->id]))->toBe(30)
        ->and($minutes(['scope' => 'contract', 'scope_id' => $this->contract->id]))->toBe(90)
        ->and($minutes(['scope' => 'contract', 'scope_id' => $other->id]))->toBe(45)
        ->and($minutes(['scope' => 'project']))->toBe(135)
        ->and($minutes(['scope' => 'user', 'scope_id' => $second->id]))->toBe(45);

    $report = ServiceReport::query()->where('scope', 'user')->sole();
    expect([$report->scope, $report->scope_id, $report->content()['scope']])->toBe(['user', $second->id, ['kind' => 'user', 'name' => $second->name]]);
    [$html] = srHtml($report);
    expect($html)->toContain('<td>Person</td><td>'.e($second->name).'</td>')
        // Word XML escapes <, > and &, but keeps an apostrophe as it is.
        ->and(srDocx($report))->toContain('Person: '.htmlspecialchars($second->name, ENT_XML1 | ENT_NOQUOTES));
    $this->actingAs($this->controller)->get('/service-reports')->assertInertia(fn (AssertableInertia $p) => $p
        ->where('reports.0.scope', $second->name)->where('reports.1.scope', null)->where('reports.2.scope', 'SOW-2026-04')->where('reports.5.scope', '1 Consulting'));
});

it('keeps the project and the contract of a report under their own identifiers when they are sent in capitals (reviews of 0.31)', function () {
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $report = srReport(['project_id' => strtoupper($this->project->id), 'scope' => 'contract', 'scope_id' => strtoupper($this->contract->id), 'with_amounts' => false]);
    expect([$report->project_id, $report->scope_id])->toBe([$this->project->id, $this->contract->id]);
});

it('refuses a work package, contract or person that is not of the project, also of another tenant (S-0953)', function () {
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $elsewhere = Project::query()->create(['number' => 'P-00002', 'name' => 'Elsewhere', 'company_id' => $this->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $package = app(WorkBreakdown::class)->add($elsewhere, ['name' => 'Other', 'billable' => true], null);
    $contract = Contract::query()->create(['project_id' => $elsewhere->id, 'number' => 'SOW-X', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    $outsider = srUser('employee');
    $other = Tenant::factory()->withDomain('other.test')->create();
    [$foreignUser, $foreignPackage] = app(TenantContext::class)->run($other, function (): array {
        $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Other Client', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
        $project = Project::query()->create(['number' => 'P-00001', 'name' => 'Theirs', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);

        return [User::factory()->create(), app(WorkBreakdown::class)->add($project, ['name' => 'Theirs', 'billable' => true], null)];
    });
    app()->forgetScopedInstances();

    foreach ([['work_package', $package->id], ['contract', $contract->id], ['user', $outsider->id], ['user', $foreignUser->id], ['work_package', $foreignPackage->id], ['work_package', null], ['contract', 'not-an-id']] as [$scope, $id]) {
        $this->actingAs($this->controller)->post('/service-reports', ['project_id' => $this->project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31', 'scope' => $scope, 'scope_id' => $id])
            ->assertSessionHasErrors('scope_id');
    }
    $this->post('/service-reports', ['project_id' => $this->project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31', 'scope' => 'customer'])->assertSessionHasErrors('scope');
    expect(ServiceReport::query()->count())->toBe(0);
});

it('marks only the reports outdated that hold the corrected time, and approves the others (S-0953)', function () {
    Storage::fake('local');
    $other = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'SOW-2026-04', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    $support = app(WorkBreakdown::class)->add($this->project, ['name' => 'Support', 'billable' => true, 'contract_id' => $other->id], null);
    $second = srMember('employee');
    $entry = srBook($this->employee, '2026-10-05', 60, 'Setup');
    srBook($second, '2026-10-07', 45, 'Ticket', $support);
    $reports = [];
    foreach (['mine' => ['user', $this->employee->id], 'theirs' => ['user', $second->id], 'support' => ['work_package', $support->id], 'contract' => ['contract', $this->contract->id], 'other_contract' => ['contract', $other->id], 'all' => ['project', null]] as $name => [$scope, $id]) {
        $reports[$name] = srReport(['scope' => $scope, 'scope_id' => $id, 'with_amounts' => false]);
    }

    app(Timesheets::class)->correct($this->controller, $entry, 90, 'forgot half an hour');
    expect(array_map(fn (ServiceReport $r): bool => $r->refresh()->outdated_at !== null, $reports))
        ->toBe(['mine' => true, 'theirs' => false, 'support' => false, 'contract' => true, 'other_contract' => false, 'all' => true]);
    expect(srApprove($reports['theirs'])->approved_at)->not->toBeNull()
        ->and(srApprove($reports['other_contract'])->approved_at)->not->toBeNull();
    $this->actingAs($this->controller)->post("/service-reports/{$reports['mine']->id}/approve")->assertSessionHasErrors('report');

    // A new version keeps the preset.
    $this->post("/service-reports/{$reports['theirs']->id}/versions")->assertSessionHasNoErrors();
    $v2 = ServiceReport::query()->where('number', $reports['theirs']->number)->where('version', 2)->sole();
    expect([$v2->scope, $v2->scope_id, $v2->content()['minutes']])->toBe(['user', $second->id, 45]);
});

it('offers the previous week, month and quarter in the time zone of the tenant, the previous month first (S-0953)', function (string $now, array $week, array $month, array $quarter) {
    $this->travelTo(CarbonImmutable::parse($now, 'UTC'));
    $this->actingAs($this->controller)->get('/service-reports')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
        ->where('from', $month[0])->where('to', $month[1])
        ->where('periods.week', ['from' => $week[0], 'to' => $week[1]])
        ->where('periods.month', ['from' => $month[0], 'to' => $month[1]])
        ->where('periods.quarter', ['from' => $quarter[0], 'to' => $quarter[1]]));
})->with([
    // Monday 0:30 in Berlin, still Sunday of the week before in UTC.
    'start of a week and quarter' => ['2026-11-01 23:30:00', ['2026-10-26', '2026-11-01'], ['2026-10-01', '2026-10-31'], ['2026-07-01', '2026-09-30']],
    'into a new year' => ['2027-01-06 12:00:00', ['2026-12-28', '2027-01-03'], ['2026-12-01', '2026-12-31'], ['2026-10-01', '2026-12-31']],
    'leap year' => ['2028-03-02 12:00:00', ['2028-02-21', '2028-02-27'], ['2028-02-01', '2028-02-29'], ['2027-10-01', '2027-12-31']],
]);

it('names the contracts of a report without their hour budget, also on a draft made with one before (BL-124)', function () {
    $this->contract->update(['budget_minutes' => 600]);
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $report = srReport(['scope' => 'contract', 'scope_id' => $this->contract->id, 'with_amounts' => false]);
    expect($report->content()['contracts'])->toEqual([['number' => 'SOW-2026-03']]);

    // A draft made before the change still holds the figures; none of them is printed.
    $old = CanonicalJson::encode([...$report->content(), 'contracts' => [['number' => 'SOW-2026-03', 'budget_minutes' => 600, 'used_minutes' => 60]]]);
    DB::table($report->getTable())->where('id', $report->id)->update(['snapshot' => $old, 'content_hash' => hash('sha256', $old)]);
    $report->refresh();

    $text = preg_replace('/\s+/u', ' ', strip_tags(srHtml($report)[0]));
    expect($text)->toContain('ContractSOW-2026-03')->not->toContain('Hour budget')->not->toContain('Remaining (by working time)')->not->toContain('9:00');
    expect(srDocx($report))->toContain('Contract: SOW-2026-03')->not->toContain('Hour budget')->not->toContain('Remaining (by working time)')->not->toContain('9:00');
});

it('offers the work packages, contracts and people of each project the user may generate for (S-0953)', function () {
    $lead = srMember('project_lead', 'project_lead');
    $lead->update(['name' => 'Zora Lead']);
    $this->employee->update(['name' => 'Ana Member']);

    $this->actingAs($lead)->get('/service-reports')->assertInertia(fn (AssertableInertia $p) => $p
        ->has('projects', 1)
        ->where('projects.0.packages', [['value' => $this->package->id, 'text' => '1 Consulting']])
        ->where('projects.0.contracts', [['value' => $this->contract->id, 'text' => 'SOW-2026-03']])
        ->where('projects.0.people', [['value' => $this->employee->id, 'text' => 'Ana Member'], ['value' => $lead->id, 'text' => 'Zora Lead']]));
});

it('reads the work packages, contracts and people of the projects as plain rows, each project with its own people (performance budget)', function () {
    $this->employee->update(['name' => 'Ana Member']);
    $other = Project::query()->create(['number' => 'P-00002', 'name' => 'Other', 'company_id' => $this->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $only = srUser('employee');
    $only->update(['name' => 'Bo Other']);
    $role = ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id;
    ProjectMember::query()->create(['project_id' => $other->id, 'user_id' => $only->id, 'project_role_id' => $role]);
    ProjectMember::query()->create(['project_id' => $other->id, 'user_id' => $this->employee->id, 'project_role_id' => $role]);
    $models = 0;
    foreach ([WorkPackage::class, Contract::class, ProjectMember::class] as $class) {
        Event::listen("eloquent.retrieved: {$class}", function () use (&$models): void {
            $models++;
        });
    }

    $this->actingAs($this->controller)->get('/service-reports')->assertInertia(fn (AssertableInertia $p) => $p
        ->has('projects', 2)
        ->where('projects.0.people', [['value' => $this->employee->id, 'text' => 'Ana Member']])
        ->where('projects.1.value', $other->id)->where('projects.1.packages', [])->where('projects.1.contracts', [])
        ->where('projects.1.people', [['value' => $this->employee->id, 'text' => 'Ana Member'], ['value' => $only->id, 'text' => 'Bo Other']]));

    expect($models)->toBe(0);
});

it('generates a report of a preset through the API with a token scope, in its tenant only (S-0953)', function () {
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    $body = ['project_id' => $this->project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31', 'with_amounts' => false, 'scope' => 'user', 'scope_id' => $this->employee->id];
    $read = app(ApiTokens::class)->create($this->controller, 'r', ['core:read'], 30)['secret'];
    $this->withToken($read)->postJson('/api/v1/service-reports', $body)->assertForbidden();
    app('auth')->forgetGuards();

    $secret = app(ApiTokens::class)->create($this->controller, 'w', ['service_reports:write'], 30)['secret'];
    $this->withToken($secret)->postJson('/api/v1/service-reports', $body)->assertCreated()
        ->assertJsonPath('number', 'SR-2026-0001')->assertJsonPath('version', 1)->assertJsonPath('status', 'draft');
    $this->postJson('/api/v1/service-reports', [...$body, 'scope_id' => null])->assertUnprocessable()->assertJsonValidationErrors('scope_id');
    expect(ServiceReport::query()->sole()->scope)->toBe('user');

    Tenant::factory()->withDomain('other.test')->create();
    app('auth')->forgetGuards();
    expect($this->withToken($secret)->postJson('http://other.test/api/v1/service-reports', $body)->status())->toBeIn([401, 403, 404]);
    app(TenantContext::class)->set($this->tenant);
    expect(ServiceReport::query()->count())->toBe(1);
});

/*
 * Review of S-0953: SEC-22 to SEC-24 of the QA report of 0.10.
 */

it('marks an approved work package report outdated when time of a package moved out of it is corrected, and refuses to invoice it (SEC-22)', function () {
    Storage::fake('local');
    app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', $this->controller);
    $sub = app(WorkBreakdown::class)->add($this->project, ['name' => 'Workshops', 'billable' => true, 'contract_id' => $this->contract->id], $this->package->id);
    $entry = srBook($this->employee, '2026-10-06', 60, 'Workshop', $sub);
    $report = srApprove(srReport(['scope' => 'work_package', 'scope_id' => $this->package->id]));

    // After the approval the sub-package moves to the top of the project, then its time is corrected.
    app(WorkBreakdown::class)->move($this->project, $sub->refresh(), null, 2);
    app(Timesheets::class)->correct($this->controller, $entry, 30, 'only half an hour');

    expect($report->refresh()->outdated_at)->not->toBeNull()
        ->and(fn () => app(ApprovedReports::class)->forInvoice($report->id, $this->controller))->toThrow(ValidationException::class, __('service_reports:errors.invoice_outdated'));
});

it('marks an approved contract report outdated when time of a package put on another contract is corrected, and refuses to invoice it (SEC-22)', function () {
    Storage::fake('local');
    app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', $this->controller);
    $other = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'SOW-2026-04', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    $entry = srBook($this->employee, '2026-10-05', 60, 'Setup');
    $report = srApprove(srReport(['scope' => 'contract', 'scope_id' => $this->contract->id]));

    $this->package->update(['contract_id' => $other->id]);
    app(Timesheets::class)->correct($this->controller, $entry, 30, 'only half an hour');

    expect($report->refresh()->outdated_at)->not->toBeNull()
        ->and(fn () => app(ApprovedReports::class)->forInvoice($report->id, $this->controller))->toThrow(ValidationException::class, __('service_reports:errors.invoice_outdated'));
});

/*
 * Finance review of round 2: billable minutes are rounded per cell, so a correction of
 * an entry without billable minutes changes what the cell bills (SEC-25).
 */

it('marks an approved work package report outdated when an entry without billable minutes in a cell it holds is corrected after its package moved out (SEC-25)', function () {
    Storage::fake('local');
    app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', $this->controller);
    $this->contract->update(['rounding_minutes' => 60]);
    $sub = app(WorkBreakdown::class)->add($this->project, ['name' => 'Workshops', 'billable' => true, 'contract_id' => $this->contract->id], $this->package->id);
    $first = srBook($this->employee, '2026-10-06', 50, 'Workshop', $sub);
    $second = srBook($this->employee, '2026-10-06', 5, 'Notes', $sub);
    expect([$first->billable_minutes, $second->billable_minutes])->toBe([60, 0]);
    $report = srApprove(srReport(['scope' => 'work_package', 'scope_id' => $this->package->id]));
    expect($report->entryIds())->toBe([$first->id]);

    app(WorkBreakdown::class)->move($this->project, $sub->refresh(), null, 2);
    // The cell now holds 65 minutes: one more hour is billed.
    expect(app(Timesheets::class)->correct($this->controller, $second, 15, 'a quarter hour')->billable_minutes)->toBe(60);

    expect($report->refresh()->outdated_at)->not->toBeNull()
        ->and(fn () => app(ApprovedReports::class)->forInvoice($report->id, $this->controller))->toThrow(ValidationException::class, __('service_reports:errors.invoice_outdated'));
});

it('marks an approved contract report outdated when an entry without billable minutes in a cell it holds is corrected after its package was put on another contract (SEC-25)', function () {
    Storage::fake('local');
    app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', $this->controller);
    $this->contract->update(['rounding_minutes' => 60]);
    $other = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'SOW-2026-04', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    $first = srBook($this->employee, '2026-10-05', 50, 'Setup');
    $second = srBook($this->employee, '2026-10-05', 5, 'Notes');
    $report = srApprove(srReport(['scope' => 'contract', 'scope_id' => $this->contract->id]));
    expect($report->entryIds())->toBe([$first->id]);

    $this->package->update(['contract_id' => $other->id]);
    expect(app(Timesheets::class)->correct($this->controller, $second, 15, 'a quarter hour')->billable_minutes)->toBe(60);

    expect($report->refresh()->outdated_at)->not->toBeNull()
        ->and(fn () => app(ApprovedReports::class)->forInvoice($report->id, $this->controller))->toThrow(ValidationException::class, __('service_reports:errors.invoice_outdated'));
});

it('marks an approved report outdated when a correction in a cell it holds takes back an hour it bills (SEC-25)', function () {
    Storage::fake('local');
    app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', $this->controller);
    $this->contract->update(['rounding_minutes' => 60]);
    $sub = app(WorkBreakdown::class)->add($this->project, ['name' => 'Workshops', 'billable' => true, 'contract_id' => $this->contract->id], $this->package->id);
    $first = srBook($this->employee, '2026-10-06', 50, 'Workshop', $sub);
    $second = srBook($this->employee, '2026-10-06', 5, 'Notes', $sub);
    // 63 minutes in the cell before the report: two hours billed, and the report holds both.
    $more = app(Timesheets::class)->correct($this->controller, $first, 58, 'eight minutes more');
    expect($more->billable_minutes)->toBe(60);
    $report = srApprove(srReport(['scope' => 'work_package', 'scope_id' => $this->package->id]));
    expect($report->entryIds())->toBe([$first->id, $more->id])->and($report->content()['minutes'])->toBe(120);

    app(WorkBreakdown::class)->move($this->project, $sub->refresh(), null, 2);
    // 58 minutes are left in the cell: one hour less is billed.
    expect(app(Timesheets::class)->correct($this->controller, $second, 0, 'not worked')->billable_minutes)->toBe(-60);

    expect($report->refresh()->outdated_at)->not->toBeNull()
        ->and(fn () => app(ApprovedReports::class)->forInvoice($report->id, $this->controller))->toThrow(ValidationException::class, __('service_reports:errors.invoice_outdated'));
});

/*
 * P-4 (QA report 0.10, section 6): time belongs to the contract its work
 * package had when the time was booked, in reports as in the contract totals.
 */

it('makes the report of a contract from the time booked on it, also after its work package moved to another contract (P-4)', function () {
    $this->contract->update(['budget_minutes' => 600]);
    $other = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'SOW-2026-04', 'contract_type' => 'time_and_material', 'status' => 'active', 'budget_minutes' => 300, 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $this->package->update(['contract_id' => $other->id]);
    srBook($this->employee, '2026-10-06', 30, 'Workshop');

    $first = srReport(['scope' => 'contract', 'scope_id' => $this->contract->id, 'with_amounts' => false]);
    $second = srReport(['scope' => 'contract', 'scope_id' => $other->id, 'with_amounts' => false]);
    expect($first->content()['minutes'])->toBe(60)
        ->and($first->content()['contracts'])->toEqual([['number' => 'SOW-2026-03']])
        ->and($second->content()['minutes'])->toBe(30)
        ->and($second->content()['contracts'])->toEqual([['number' => 'SOW-2026-04']])
        // The report of the whole project names both contracts.
        ->and(srReport(['with_amounts' => false])->content()['contracts'])->toEqual([
            ['number' => 'SOW-2026-03'],
            ['number' => 'SOW-2026-04'],
        ]);
});

it('marks only the report of the contract the corrected time was booked on outdated, after its work package moved (P-4)', function () {
    Storage::fake('local');
    $other = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'SOW-2026-04', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    $entry = srBook($this->employee, '2026-10-05', 60, 'Setup');
    $first = srApprove(srReport(['scope' => 'contract', 'scope_id' => $this->contract->id, 'with_amounts' => false]));
    $this->package->update(['contract_id' => $other->id]);
    srBook($this->employee, '2026-10-06', 30, 'Workshop');
    $second = srApprove(srReport(['scope' => 'contract', 'scope_id' => $other->id, 'with_amounts' => false]));
    expect($second->content()['minutes'])->toBe(30);

    app(Timesheets::class)->correct($this->controller, $entry, 45, 'shorter than booked');

    expect($first->refresh()->outdated_at)->not->toBeNull()
        ->and($second->refresh()->outdated_at)->toBeNull();
});

it('approves, versions and generates the report of a person removed from the project, and refuses someone without membership and time (SEC-23)', function () {
    Storage::fake('local');
    $entry = srBook($this->employee, '2026-10-05', 60, 'Setup');
    $preset = ['scope' => 'user', 'scope_id' => $this->employee->id, 'with_amounts' => false];
    $draft = srReport($preset);
    // As the removal of a member does.
    ProjectMember::query()->where('project_id', $this->project->id)->where('user_id', $this->employee->id)->delete();
    app()->forgetScopedInstances();

    // The draft is approved and, after a correction, gets its next version.
    expect(srApprove($draft)->approved_at)->not->toBeNull();
    app(Timesheets::class)->correct($this->controller, $entry, 90, 'forgot half an hour');
    $this->actingAs($this->controller)->post("/service-reports/{$draft->id}/versions")->assertSessionHasNoErrors();
    expect(ServiceReport::query()->where('number', $draft->number)->where('version', 2)->sole()->content()['minutes'])->toBe(90);

    // A new report of the approved past time of the former member.
    expect(srReport($preset)->content()['minutes'])->toBe(90);

    // Someone of the tenant with neither membership nor time in the project stays refused.
    $outsider = srUser('employee');
    $this->post('/service-reports', ['project_id' => $this->project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31', 'scope' => 'user', 'scope_id' => $outsider->id])->assertSessionHasErrors('scope_id');
    expect(ServiceReport::query()->count())->toBe(3);
});

it('writes the numbers of translated texts in the PDF with the digits of the document format, not of the report language (SEC-24)', function () {
    srArabic();
    foreach (['2026-10-05', '2026-10-06', '2026-10-07'] as $day) {
        srBook($this->employee, $day, 60, 'Setup');
    }
    // The sentence about the three entries without a rate.
    $sentence = function (): string {
        [$html] = srHtml(ServiceReport::query()->orderByDesc('number')->firstOrFail());

        return preg_match('#<p>([^<]*بنود بدون سعر ومبلغ[^<]*)</p>#u', $html, $m) === 1 ? $m[1] : '';
    };

    srReport();
    expect($sentence())->toContain('3 بنود');

    // One setting: emptied, the sentence shows the digits of the language as the rest of the document does.
    config(['i18n.document_digits' => null]);
    srReport();
    expect($sentence())->toContain('٣ بنود');
});

it('reads only the entries of the period for the report of a contract (SEC-24)', function () {
    foreach (['2026-09-01', '2026-09-08', '2026-09-15', '2026-09-22'] as $day) {
        srBook($this->employee, $day, 30, 'Earlier');
    }
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    srBook($this->employee, '2026-11-02', 30, 'November');
    $read = 0;
    Event::listen('eloquent.retrieved: '.TimeEntry::class, function () use (&$read): void {
        $read++;
    });

    $report = srReport(['scope' => 'contract', 'scope_id' => $this->contract->id, 'with_amounts' => false]);
    expect($report->content()['contracts'])->toEqual([['number' => 'SOW-2026-03']])
        // Only the entry of the period is read as a model.
        ->and($read)->toBe(1);
});

it('documents and answers 404 for a project that is not found when a report is generated through the API (SEC-24)', function () {
    expect(app(OpenApiDocument::class)->build()['paths']['/api/v1/service-reports']['post']['responses'])->toHaveKey('404');

    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    $secret = app(ApiTokens::class)->create($this->controller, 'w', ['service_reports:write'], 30)['secret'];
    $this->withToken($secret)->postJson('/api/v1/service-reports', ['project_id' => (string) Str::ulid(), 'period_from' => '2026-10-01', 'period_to' => '2026-10-31'])->assertNotFound();
});

it('gives the minutes of a report per person and per work package, as allowed as its files', function () {
    $second = srMember('employee');
    $design = app(WorkBreakdown::class)->add($this->project, ['name' => 'Design', 'billable' => true, 'contract_id' => $this->contract->id], null);
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    srBook($this->employee, '2026-10-06', 30, 'Review', $design);
    srBook($second, '2026-10-07', 120, 'Build', $design);
    $priced = srReport();

    $figures = $this->actingAs($this->controller)->getJson("/service-reports/{$priced->id}/figures")->assertOk()->json();
    expect($figures['minutes'])->toBe(210)
        ->and($figures['people'])->toBe([['label' => $second->name, 'minutes' => 120], ['label' => $this->employee->name, 'minutes' => 90]])
        ->and(array_column($figures['packages'], 'minutes'))->toBe([150, 60]);

    // Hidden reports look like missing ones, as for the files.
    $this->actingAs(srMember('project_lead', 'project_lead'))->getJson("/service-reports/{$priced->id}/figures")->assertNotFound();
    $this->actingAs(srUser('employee'))->getJson("/service-reports/{$priced->id}/figures")->assertNotFound();
});
it('gives the figures of a report through the API with a read token', function () {
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $priced = srReport();
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    $write = app(ApiTokens::class)->create($this->controller, 'w', ['service_reports:write'], 30)['secret'];
    $this->withToken($write)->getJson("/api/v1/service-reports/{$priced->id}/figures")->assertForbidden();
    app('auth')->forgetGuards();

    $read = app(ApiTokens::class)->create($this->controller, 'r', ['service_reports:read'], 30)['secret'];
    $this->withToken($read)->getJson("/api/v1/service-reports/{$priced->id}/figures")->assertOk()->assertJsonPath('minutes', 60)->assertJsonPath('people.0.minutes', 60);
});

it('makes one report per project of a period and gives them out as one ZIP (PRD-REP-07)', function () {
    $second = Project::query()->create(['number' => 'P-00002', 'name' => 'Second', 'company_id' => $this->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $package = app(WorkBreakdown::class)->add($second, ['name' => 'Support', 'billable' => true], null);
    ProjectMember::query()->create(['project_id' => $second->id, 'user_id' => $this->employee->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    Project::query()->create(['number' => 'P-00003', 'name' => 'No time', 'company_id' => $this->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    app()->forgetScopedInstances();
    srBook($this->employee, '2026-10-05', 60, 'First');
    srBook($this->employee, '2026-10-12', 90, 'Second', $package);
    $period = ['period_from' => '2026-10-01', 'period_to' => '2026-10-31'];

    $this->actingAs($this->controller)->post('/service-reports/batch', [...$period, 'with_amounts' => true])->assertSessionHasNoErrors();
    expect(ServiceReport::query()->orderBy('number')->pluck('project_id')->all())->toBe([$this->project->id, $second->id]);
    // A second click makes nothing twice.
    $this->post('/service-reports/batch', $period)->assertSessionHasErrors('period_from');
    expect(ServiceReport::query()->count())->toBe(2);

    $file = (string) tempnam(sys_get_temp_dir(), 'zip');
    file_put_contents($file, (string) $this->get('/service-reports/batch.zip?'.http_build_query([...$period, 'format' => 'csv']))->assertOk()->assertHeader('Content-Type', 'application/zip')->getContent());
    $zip = new ZipArchive;
    $zip->open($file);
    expect($zip->numFiles)->toBe(2);
    $zip->close();
    unlink($file);

    // One that cannot be read: what is already packed does not stay in the folder of the server (0.21, review).
    $kept = ServiceReport::query()->where('project_id', $second->id)->toBase();
    $snapshot = (clone $kept)->value('snapshot');
    (clone $kept)->update(['snapshot' => '[]']);
    $files = fn (): array => glob(sys_get_temp_dir().'/rep*') ?: [];
    $before = $files();
    expect(fn () => app(ReportBatch::class)->zip('2026-10-01', '2026-10-31', 'csv', $this->controller))->toThrow(Throwable::class);
    gc_collect_cycles();
    expect(array_diff($files(), $before))->toBe([]);
    (clone $kept)->update(['snapshot' => $snapshot]);

    // A lead gets and makes only those of the own project.
    $lead = srMember('project_lead', 'project_lead');
    expect(array_map(fn (ServiceReport $r): string => $r->project_id, app(ReportBatch::class)->of('2026-10-01', '2026-10-31', $lead)))->not->toContain($second->id);
    $this->actingAs($this->employee)->post('/service-reports/batch', ['period_from' => '2026-10-05', 'period_to' => '2026-10-31'])->assertForbidden();
    expect(ServiceReport::query()->count())->toBe(2);
    $this->get('/service-reports/batch.zip?'.http_build_query([...$period, 'format' => 'csv']))->assertForbidden();
});

it('makes the next version of an approved report in a batch, not a second report', function () {
    $period = ['period_from' => '2026-10-01', 'period_to' => '2026-10-31'];
    srBook($this->employee, '2026-10-05', 60, 'First');
    $report = app(Reports::class)->generate($this->project->id, '2026-10-01', '2026-10-31', false, $this->controller);
    app(Reports::class)->approve($report, $this->controller);
    $report->refresh()->update(['outdated_at' => now()]);
    $this->actingAs($this->controller)->post('/service-reports/batch', $period)->assertSessionHasNoErrors();
    expect(ServiceReport::query()->orderBy('version')->get()->map(fn (ServiceReport $r): array => [$r->number, $r->version])->all())->toBe([[$report->number, 1], [$report->number, 2]]);
    $this->get('/service-reports/batch.zip?'.http_build_query([...$period, 'format' => 'csv', 'part' => 2]))->assertSessionHasErrors('part');
    $this->get('/service-reports/batch.zip?'.http_build_query([...$period, 'format' => 'csv', 'part' => 1]))->assertOk();
});

it('makes the reports of last month for a rule and asks the project leads to approve them', function () {
    Notification::fake();
    $lead = srMember('project_lead', 'project_lead');
    $second = Project::query()->create(['number' => 'P-00002', 'name' => 'No lead', 'company_id' => $this->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $package = app(WorkBreakdown::class)->add($second, ['name' => 'Work', 'billable' => true], null);
    ProjectMember::query()->create(['project_id' => $second->id, 'user_id' => $this->employee->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    srBook($this->employee, '2026-10-05', 60, 'First');
    srBook($this->employee, '2026-10-31', 60, 'Second', $package);
    $source = app(Automations::class)->source('service_reports');
    $settings = ['period' => 'month', 'amounts' => 'without', 'tell' => 'leads'];
    $tick = new Happened('automation_pro.schedule', null);
    expect($source->actions($this->employee, null))->toBe([])->and(array_column($source->actions($this->controller, null), 'key'))->toBe(['service_reports.make']);

    // A trial makes nothing.
    $source->act('service_reports.make', $settings, $tick, $this->controller, true);
    expect(ServiceReport::query()->count())->toBe(0);

    // A rule of one project stays in it.
    $source->act('service_reports.make', [...$settings, 'tell' => 'nobody'], new Happened('work.created', null, $second->id), $this->controller, false);
    expect(ServiceReport::query()->sole()->project_id)->toBe($second->id);
    ServiceReport::query()->toBase()->delete();

    $done = $source->act('service_reports.make', $settings, $tick, $this->controller, false);
    expect($done->values['reports.count'])->toBe('2')->and($done->resumeAt)->toBeNull()
        ->and(ServiceReport::query()->get()->map(fn (ServiceReport $r): string => $r->period_from->toDateString().' '.$r->period_to->toDateString().' '.$r->status())->unique()->all())->toBe(['2026-10-01 2026-10-31 draft']);
    Notification::assertSentToTimes($lead, ReportsReady::class, 1);
    // Nobody in the second project may approve, so the owner of the rule hears of it.
    Notification::assertSentTo($this->controller, ReportsReady::class, fn (ReportsReady $n): bool => $n->arguments()['count'] === 1);
    Notification::assertNotSentTo($this->employee, ReportsReady::class);

    // A second run on the same day makes nothing twice and tells nobody.
    expect($source->act('service_reports.make', $settings, $tick, $this->controller, false)->values['reports.count'])->toBe('0');
    Notification::assertSentToTimes($lead, ReportsReady::class, 1);
});

// S-1703: what the "new report" dialog holds, shown as the report it would give.
function srPreviewBody(array $changes = []): array
{
    return array_replace(['project_id' => test()->project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31', 'with_amounts' => true], $changes);
}

it('previews the report the dialog would generate and keeps nothing of it (S-1703)', function () {
    Storage::fake('local');
    srRole($this->employee, 'Junior Consultant', '80');
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $data = null;
    View::composer('service_reports::report', function ($view) use (&$data): void {
        $data = $view->getData();
    });
    $audit = AuditEntry::query()->count();
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $response = $this->actingAs($this->controller)->postJson('/service-reports/draft-preview', srPreviewBody())->assertOk()->assertHeader('content-type', 'application/pdf');
    expect((string) $response->headers->get('cache-control'))->toContain('no-store')
        ->and(substr((string) $response->getContent(), 0, 5))->toBe('%PDF-')
        // The word of a draft stands where the number will be.
        ->and($data['r']['number'])->toBe('Draft')
        ->and(array_column($data['r']['lines'], 'description'))->toBe(['Setup'])
        ->and($data['r']['amounts'])->toBe(['EUR' => 8000])
        // No number is taken, no audit entry written and no project held.
        ->and(implode(' ', $queries))->not->toContain('number_sequences')->not->toContain('audit_')->not->toContain('for update')
        ->and(ServiceReport::query()->count())->toBe(0)
        ->and(AuditEntry::query()->count())->toBe($audit)
        ->and(Storage::disk('local')->allFiles())->toBe([]);

    expect(srReport()->number)->toBe('SR-2026-0001');
});

it('previews a report only for who may generate it, and refuses what generating would refuse (S-1703)', function () {
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $this->actingAs($this->employee)->postJson('/service-reports/draft-preview', srPreviewBody(['with_amounts' => false]))->assertForbidden();

    $lead = srMember('project_lead', 'project_lead');
    $this->actingAs($lead)->postJson('/service-reports/draft-preview', srPreviewBody(['with_amounts' => false]))->assertOk();
    $this->postJson('/service-reports/draft-preview', srPreviewBody())->assertForbidden();
    $other = Project::query()->create(['number' => 'P-00002', 'name' => 'Other', 'company_id' => $this->company->id, 'status' => 'active', 'billing_model' => 'internal', 'currency' => 'EUR']);
    $this->postJson('/service-reports/draft-preview', srPreviewBody(['project_id' => $other->id, 'with_amounts' => false]))->assertForbidden();

    $this->actingAs($this->controller)->postJson('/service-reports/draft-preview', srPreviewBody(['period_from' => '2026-09-01', 'period_to' => '2026-09-30']))
        ->assertUnprocessable()->assertJsonValidationErrors('period_from');
    $this->postJson('/service-reports/draft-preview', srPreviewBody(['scope' => 'contract', 'scope_id' => null]))
        ->assertUnprocessable()->assertJsonValidationErrors('scope_id');
    expect(ServiceReport::query()->count())->toBe(0);
});

it('makes one report preview of a person at a time (S-1703)', function () {
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $busy = Cache::lock("report-preview:{$this->controller->id}", 30);
    expect($busy->get())->toBeTrue();
    $this->actingAs($this->controller)->postJson('/service-reports/draft-preview', srPreviewBody())->assertTooManyRequests()->assertHeader('Retry-After');
    $busy->release();
    $this->postJson('/service-reports/draft-preview', srPreviewBody())->assertOk();
    // A refused preview frees the person as well.
    $this->postJson('/service-reports/draft-preview', srPreviewBody(['period_from' => '2026-09-01', 'period_to' => '2026-09-30']))->assertUnprocessable();
    $this->postJson('/service-reports/draft-preview', srPreviewBody())->assertOk();
});

it('previews a report through the API with a write token (S-1703)', function () {
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    $read = app(ApiTokens::class)->create($this->controller, 'r', ['service_reports:read'], 30)['secret'];
    $this->withToken($read)->postJson('/api/v1/service-reports/draft-preview', srPreviewBody())->assertForbidden();
    app('auth')->forgetGuards();

    $secret = app(ApiTokens::class)->create($this->controller, 'w', ['service_reports:write'], 30)['secret'];
    // The preview shows what is in the report: a token that may only write does not get it.
    $this->withToken($secret)->postJson('/api/v1/service-reports/draft-preview', srPreviewBody())->assertForbidden();
    app('auth')->forgetGuards();
    $both = app(ApiTokens::class)->create($this->controller, 'rw', ['service_reports:read', 'service_reports:write'], 30)['secret'];
    $this->withToken($both)->postJson('/api/v1/service-reports/draft-preview', srPreviewBody())->assertOk()->assertHeader('content-type', 'application/pdf');
    expect(ServiceReport::query()->count())->toBe(0);
});

// S-1704 The report PDF follows the design of the company, while invoicing is on.

/** @param  array<string, string>  $options */
function srDesign(array $options): void
{
    app(TenantModules::class)->enable('invoices');
    app()->forgetScopedInstances();
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'vat_status' => 'registered', 'legal_texts_confirmed' => true, 'design' => 'custom'], srUser('admin'));
    InvoiceDesign::query()->updateOrCreate([], ['options' => $options, 'fields' => []]);
    app()->forgetScopedInstances();
}

it('prints a report in the design of the company with its footer on every page (S-1704)', function () {
    Storage::fake('local');
    $logo = app(FileStore::class)->store(UploadedFile::fake()->image('logo.png', 120, 40), 'logos', $this->controller, 'logo');
    app(Brand::class)->save(['logo_file_id' => $logo->id], $this->controller);
    srDesign(['font' => 'serif', 'size' => 'large', 'logo_position' => 'center', 'logo_size' => 'large', 'color' => '#aa3300', 'header_line' => 'Family firm', 'footer_line' => 'Member of the chamber']);
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    [$html, , $pdf] = srHtml(srReport());

    preg_match('/<htmlpagefooter name="company">(.*?)<\/htmlpagefooter>/s', $html, $footer);
    expect($html)->toContain('font-size: 10pt')->toContain('height: 24mm')->toContain('text-align: center')->toContain('#aa3300')->toContain('Setup')
        ->and(strpos($html, 'Family firm'))->toBeLessThan(strpos($html, '<h1'))
        ->and($footer[1] ?? '')->toContain('Synthetic Seller GmbH')->toContain('IBAN: DE89 3704 0044 0532 0130 00')->toContain('Member of the chamber')
        ->and($pdf)->toContain('DejaVuSerif');
});

it('keeps the look a report was approved with, and reports approved before the design as they were (S-1704)', function () {
    Storage::fake('local');
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    // Approved while invoicing is off: the look there always was.
    $old = srApprove(srReport());
    $before = (string) $this->get(srUrl($old, 'pdf'))->assertOk()->getContent();

    srDesign(['font' => 'serif']);
    $new = srApprove(srReport());
    $sealed = (string) $this->get(srUrl($new, 'pdf'))->assertOk()->getContent();
    srDesign(['font' => 'condensed']);

    expect((string) $this->get(srUrl($old, 'pdf'))->getContent())->toBe($before)
        ->and($before)->not->toContain('DejaVuSerif')
        ->and((string) $this->get(srUrl($new, 'pdf'))->getContent())->toBe($sealed)
        ->and($sealed)->toContain('DejaVuSerif');
});

it('prints a report as before while invoicing is off (S-1704)', function () {
    srDesign(['font' => 'serif', 'size' => 'large', 'header_line' => 'Family firm']);
    app(TenantModules::class)->disable('invoices');
    app()->forgetScopedInstances();
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    [$html, , $pdf] = srHtml(srReport());

    expect($html)->toContain('color: #0e285c')->not->toContain('htmlpagefooter')->not->toContain('Family firm')->not->toContain('font-size: 10pt')
        ->and($pdf)->not->toContain('DejaVuSerif');
});

it('prints a report in the own look of service reports when one is chosen (S-1704)', function () {
    Storage::fake('local');
    srDesign(['font' => 'serif', 'color' => '#aa3300', 'header_line' => 'Family firm']);
    InvoiceDesign::query()->sole()->forceFill(['documents' => ['reports' => ['size' => 'large', 'color' => '#112233']]])->save();
    app()->forgetScopedInstances();
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    [$html, , $pdf] = srHtml(srReport());

    expect($html)->toContain('#112233')->toContain('font-size: 10pt')->toContain('Family firm')->not->toContain('#aa3300')
        ->and($pdf)->not->toContain('DejaVuSerif');
});

// S-1752 The legal name of the seller profile on the report, as on the invoice.

function srLegalName(?string $name): void
{
    app(Settings::class)->save('invoices', ['legal_name' => $name, 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'vat_status' => 'registered', 'legal_texts_confirmed' => true], srUser('admin'));
}

it('heads and signs a report with the legal name of the company, as its foot does (S-1752)', function () {
    app(TenantModules::class)->enable('invoices');
    srLegalName('Synthetic Seller GmbH');
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $report = srReport();

    expect($report->content()['seller'])->toBe('Synthetic Seller GmbH');
    [$html] = srHtml($report);
    preg_match('/<htmlpagefooter name="company">(.*?)<\/htmlpagefooter>/s', $html, $footer);
    preg_match('/<table class="sign".*?<\/table>/s', $html, $sign);
    expect($footer[1] ?? '')->toContain('Synthetic Seller GmbH')->and($sign[0] ?? '')->toContain('Synthetic Seller GmbH')
        ->and($html)->not->toContain(e($this->tenant->name))
        ->and(srDocx($report))->toContain('Synthetic Seller GmbH')->not->toContain(e($this->tenant->name));
});

it('keeps the name of the workspace on a report without a legal name or without invoicing (S-1752)', function () {
    app(TenantModules::class)->enable('invoices');
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    expect(srReport()->content()['seller'])->toBe($this->tenant->name);

    srLegalName('Synthetic Seller GmbH');
    app(TenantModules::class)->disable('invoices');
    expect(srReport()->content()['seller'])->toBe($this->tenant->name);
});

it('leaves an approved report as it was sealed when the legal name is entered later (S-1752)', function () {
    Storage::fake('local');
    app(TenantModules::class)->enable('invoices');
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    $report = app(Reports::class)->approve(srReport(), $this->controller);
    [$snapshot, $hash, $pdf] = [$report->snapshot, $report->content_hash, app(ReportFiles::class)->bytes($report, 'pdf')];

    srLegalName('Synthetic Seller GmbH');
    $report->refresh();
    expect($report->snapshot)->toBe($snapshot)->and($report->content_hash)->toBe($hash)
        ->and(app(ReportFiles::class)->bytes($report, 'pdf'))->toBe($pdf)
        ->and($report->content()['seller'])->toBe($this->tenant->name)
        // Only the next version takes the name.
        ->and(app(Reports::class)->newVersion($report, $this->controller)->content()['seller'])->toBe('Synthetic Seller GmbH');
});

it('takes the legal name when a report that is not approved yet is generated again, as after the update (S-1752)', function () {
    app(TenantModules::class)->enable('invoices');
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    // Before the update every report was kept like this one: with the name of the workspace.
    $before = srReport();
    expect($before->content()['seller'])->toBe($this->tenant->name);

    srLegalName('Synthetic Seller GmbH');
    $again = srReport();
    [$html] = srHtml($again);
    expect($again->content()['seller'])->toBe('Synthetic Seller GmbH')->and($html)->not->toContain(e($this->tenant->name))
        ->and(app(Reports::class)->approve($again, $this->controller)->approved_at)->not->toBeNull();
});

it('writes to a client in no language that nobody has read, also where the operator offers it to people (S-1773, review)', function () {
    config(['i18n.locales' => ['bs', 'en', 'de', 'ar']]);
    app()->forgetInstance(Locales::class);
    app()->forgetScopedInstances();
    $this->company->update(['document_locale' => 'ar']);
    srBook($this->employee, '2026-10-05', 60, 'Setup');
    expect(srHtml(srReport())[1]['dir'])->toBe('ltr');
});
