<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Authorization\RoleManager;
use App\Figures\FigureList;
use App\Models\AuditEntry;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Support\NumberTable;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Modules\Controlling\Domain\Cards;
use Modules\Controlling\Domain\MovingPeriod;
use Modules\Controlling\Domain\ReportFile;
use Modules\Controlling\Domain\Reports;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\Support\BusinessLicense;
use Tests\Support\WebsiteExample;

/*
 * S-2049: the fixed reports as spreadsheet with real numbers and as PDF, for whoever takes them, with their rights.
 */

beforeEach(function () {
    $this->site = (new WebsiteExample($this->tenant))->worked();
    $this->file = BusinessLicense::install();
    app(TenantModules::class)->enable('controlling');
});

afterEach(fn () => @unlink($this->file));

function rpFile(string $report, string $format, ?User $user = null, string $query = 'from=2027-01-01&to=2027-03-31'): TestResponse
{
    WebsiteExample::fresh();

    return test()->actingAs($user ?? test()->site->lejla)->get("/controlling/reports/{$report}/file?format={$format}&{$query}");
}

function rpSheet(string $bytes): Worksheet
{
    $file = (string) tempnam(sys_get_temp_dir(), 'rp');
    file_put_contents($file, $bytes);
    try {
        return IOFactory::load($file)->getActiveSheet();
    } finally {
        unlink($file);
    }
}

/** @return array<string, list<mixed>> the rows by what stands in their first cell */
function rpRows(Worksheet $sheet): array
{
    return collect($sheet->toArray(null, true, false))->keyBy(fn (array $row): string => (string) $row[0])->map(fn (array $row): array => array_values($row))->all();
}

it('holds the margin as a number beside its currency, and the sum of the column is that of the page', function () {
    $rows = rpRows(rpSheet((string) rpFile('margin_by_customer', 'xlsx')->assertOk()->getContent()));
    expect($rows['Demo d.o.o.'])->toEqual(['Demo d.o.o.', 10_000.0, 'BAM', 4_460.0, 'BAM', 5_540.0, 'BAM'])
        ->and($rows['Total'][5])->toEqual(5_540.0)
        ->and($rows['Made for'][1])->toBe('Lejla');
    WebsiteExample::fresh();
    $page = $this->get('/controlling/reports?report=margin_by_customer&from=2027-01-01&to=2027-03-31')->assertOk()->inertiaProps('report');
    expect($page['totals'][0])->toEqual(['cells' => ['Total', 1_000_000, 446_000, 554_000], 'currency' => 'BAM'])
        ->and(AuditEntry::query()->where('action', 'controlling.report_exported')->sole()->contextData())->toMatchArray(['report' => 'margin_by_customer', 'format' => 'xlsx', 'count' => 1]);
});

it('writes a name that looks like a formula as text, and hours as a number beside h:mm', function () {
    $this->site->project->update(['name' => '=1+1']);
    $sheet = rpSheet((string) rpFile('hours_by_project', 'xlsx')->assertOk()->getContent());
    $row = rpRows($sheet)['=1+1'];
    expect([$row[1], $row[2]])->toEqual([104.0, '104:00']);
    foreach ($sheet->getCoordinates() as $at) {
        expect($sheet->getCell($at)->isFormula())->toBeFalse();
    }
});

it('keeps the digits of each currency, negative amounts and hours, and leaves what is not known empty', function () {
    $columns = [['name' => 'Name', 'kind' => 'text', 'beside' => ''], ['name' => 'Margin', 'kind' => 'amount', 'beside' => 'Currency'], ['name' => 'Hours', 'kind' => 'minutes', 'beside' => 'h:mm']];
    $rows = [
        ['cells' => ['Kuwait', 1_234_567, 20], 'currency' => 'KWD'], ['cells' => ['Japan', -1_500, -90], 'currency' => 'JPY'], ['cells' => ['Open', null, null], 'currency' => 'BAM'],
    ];
    $sheet = rpSheet(NumberTable::xlsx('Test', [], $columns, $rows, [], []));
    $found = rpRows($sheet);
    expect($found['Kuwait'])->toEqual(['Kuwait', 1_234.567, 'KWD', 0.3333333333, '0:20'])
        ->and($found['Japan'])->toEqual(['Japan', -1_500.0, 'JPY', -1.5, '-1:30'])
        ->and($found['Open'])->toBe(['Open', null, null, null, null])
        ->and($sheet->getStyle('B4')->getNumberFormat()->getFormatCode())->toBe('#,##0.000');
});

it('has no column of what the person may not see, and is not there for who may see none of it or for another company', function () {
    $role = $this->site->lejla->roles()->firstOrFail();
    app(RoleManager::class)->revokePermissions($role, ['rates.view_cost']);
    rpFile('margin_by_customer', 'xlsx')->assertNotFound();
    $head = collect(rpSheet((string) rpFile('income_by_month', 'xlsx')->assertOk()->getContent())->toArray())->flatten()->filter()->implode('|');
    expect($head)->toContain('Value of the time')->not->toContain('Income of the work')->not->toContain('Cost');
    // Without the module's right there is no page at all.
    rpFile('hours_by_project', 'xlsx', $this->site->emir)->assertForbidden();

    $theirs = app(TenantContext::class)->run($other = Tenant::factory()->create(), function () use ($other): string {
        $site = new WebsiteExample($other);
        $site->project->update(['name' => 'Theirs']);

        return $site->company->id;
    });
    rpFile('hours_by_project', 'xlsx', query: "of=customer:{$theirs}")->assertNotFound();
    expect(rpRows(rpSheet((string) rpFile('hours_by_project', 'xlsx')->assertOk()->getContent())))->toHaveKey('Website')->not->toHaveKey('Theirs');
});

it('says that nothing is in the period, and gives a PDF in the language of the reader, also from right to left', function () {
    expect(rpRows(rpSheet((string) rpFile('income_by_month', 'xlsx', query: "of=customer:{$this->site->company->id}&from=2020-01-01&to=2020-01-31")->getContent())))->toHaveKey('No entries in this period');
    $this->site->lejla->update(['locale' => 'ar']);
    $pdf = rpFile('margin_by_customer', 'pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect((string) $pdf->getContent())->toStartWith('%PDF')->and($pdf->headers->get('Content-Disposition'))->toContain('margin-by-customer-2027-01-01-2027-03-31.pdf');
    // The head stands in the part of the table that is repeated on every page, and all sizes fit across.
    app()->setLocale('ar');
    $table = app(Reports::class)->table('margin_by_customer', $this->site->lejla->refresh(), '2027-01-01', '2027-03-31');
    $long = [...$table, 'rows' => array_fill(0, 120, $table['rows'][0])];
    $bytes = app(ReportFile::class)->make($long, 'pdf', $this->site->lejla, '2027-03-31')['bytes'];
    expect(preg_match_all('#/MediaBox \[0 0 841\.\d+ 595\.\d+\]#', $bytes))->toBeGreaterThan(0)->and(preg_match_all('#/Type /Page\b#', $bytes))->toBeGreaterThan(2);
});

it('gives the same over the API, with the scopes of the token', function () {
    WebsiteExample::api($this->site->lejla, ['controlling:read', 'projects:read']);
    $this->getJson('/api/v1/controlling/reports/margin_by_customer')->assertNotFound();
    WebsiteExample::api($this->site->lejla, ['controlling:read', 'projects:read', 'rates:read']);
    $this->getJson('/api/v1/controlling/reports')->assertOk()->assertJsonPath('data.1.key', 'margin_by_customer');
    $this->getJson('/api/v1/controlling/reports/margin_by_customer?period=this_quarter')->assertOk()->assertJsonPath('rows.0.cells.3', 554_000)->assertJsonPath('from', '2027-01-01');
    $this->get('/api/v1/controlling/reports/margin_by_customer/file?format=xlsx')->assertOk()->assertHeader('Content-Type', ReportFile::FORMATS['xlsx']);
});

it('has a limit for files, reports and dashboards of one person', function (string $path, int $limit) {
    WebsiteExample::fresh();
    $this->actingAs($this->site->lejla);
    for ($i = 0; $i < $limit; $i++) {
        // Refused before anything is counted, so this is quick.
        expect($this->getJson($path)->status())->toBeIn([404, 422]);
    }
    $this->getJson($path)->assertTooManyRequests();
})->with([
    'file' => ['/controlling/reports/hours_by_project/file?format=doc', 20], 'report' => ['/controlling/reports?period=never', 60], 'dashboard' => ['/controlling/dashboards/01j00000000000000000000000', 60],
]);

it('counts no month that has not begun in the own utilization, so the report says what the card says', function () {
    $emir = $this->site->emir;
    app(RoleManager::class)->grant($emir->roles()->firstOrFail(), ['controlling.view', 'timesheets.view']);
    foreach (['2027-04-01' => 480, '2027-04-02' => 480, '2027-04-05' => 240] as $day => $minutes) {
        $this->site->time($this->site->build, $day, $minutes);
    }
    // Monday: three working days of the quarter have come, 24:00, and 20:00 of them were for customers.
    $this->travelTo('2027-04-05 09:00:00');
    WebsiteExample::fresh();
    $days = MovingPeriod::days('this_quarter', '2027-04-05');
    $card = collect(app(FigureList::class)->values($emir->refresh(), ['available_minutes', 'customer_minutes', 'utilization'], [], ...$days))->pluck('value', 'figure')->all();
    expect($card)->toEqual(['available_minutes' => 1_440, 'customer_minutes' => 1_200, 'utilization' => 83]);

    $table = app(Reports::class)->table('utilization_by_month', $emir, ...$days);
    expect($table['rows'])->toEqual([['cells' => ['2027-04', 1_440, 1_200, 83], 'currency' => null]])
        ->and(array_slice($table['totals'][0]['cells'], 1, 2))->toBe([1_440, 1_200]);
});

it('says in the file what the report is not', function () {
    app()->setLocale('en');
    $about = app(Reports::class)->for($this->site->lejla)[1]['about'];
    expect($about)->toContain('this is not the profit')->and(json_encode(rpSheet((string) rpFile('margin_by_customer', 'xlsx')->getContent())->toArray()))->toContain($about);
    $data = null;
    View::composer('controlling::report', function ($view) use (&$data): void {
        $data ??= $view->getData();
    });
    rpFile('margin_by_customer', 'pdf')->assertOk();
    expect(view('controlling::report', $data ?? [])->render())->toContain($about);
});

it('gives the income of the work a name of its own, and says how months and agreed prices stand in it', function () {
    app()->setLocale('en');
    $choices = app(Cards::class)->choices($this->site->lejla);
    expect($choices['income']['name'])->toBe('Income of the work, for the margin')
        ->and($choices['income']['formula'])->toContain('contracts with an agreed price, in the month it was invoiced')->toContain('not the income of the start page')
        ->and($choices['margin']['formula'])->toContain('cost stands in the month of the work and an agreed price in the month it was invoiced')
        ->and(array_column(app(Reports::class)->for($this->site->lejla), 'about', 'key')['income_by_month'])->toContain('the two columns are never added');
});

it('says that each month is rounded by itself, so the total can differ by a cent', function () {
    app()->setLocale('en');
    $project = $this->site->project('P-00002', 'Thirds');
    $package = $this->site->package('Work', project: $project);
    $this->site->time($package, '2027-02-10', 20);
    $this->site->time($package, '2027-03-10', 20);
    WebsiteExample::fresh();
    $whole = collect(app(FigureList::class)->values($this->site->lejla, ['value_of_time'], ['project'], '2027-01-01', '2027-03-31'))->first(fn (array $v): bool => ($v['project']['id'] ?? null) === $project->id);
    $table = app(Reports::class)->table('income_by_month', $this->site->lejla, '2027-01-01', '2027-03-31', "project:{$project->id}");
    expect([$whole['value'] ?? null, $table['totals'][0]['cells'][1]])->toBe([6_667, 6_666])
        ->and($table['notes'])->toContain(__('controlling:reports.months_rounded', [], 'en'));
});

it('says that a report of teams holds whole months', function () {
    app()->setLocale('en');
    app(RoleManager::class)->grant($this->site->lejla->roles()->firstOrFail(), ['timesheets.view_utilization']);
    app(Settings::class)->save('timesheets', ['people_figures' => 'teams'], $this->site->lejla, only: true);
    WebsiteExample::fresh();
    expect(app(Reports::class)->table('utilization_by_month', $this->site->lejla->refresh(), '2027-02-22', '2027-02-28')['notes'][0])->toStartWith('Whole months');
});

it('moves periods over the end of a year', function (string $name, array $days) {
    // Friday, the first of January.
    expect(MovingPeriod::days($name, '2027-01-01'))->toBe($days);
})->with([
    ['this_week', ['2026-12-28', '2027-01-03']], ['last_week', ['2026-12-21', '2026-12-27']], ['last_month', ['2026-12-01', '2026-12-31']],
    ['last_quarter', ['2026-10-01', '2026-12-31']], ['last_year', ['2026-01-01', '2026-12-31']], ['last_12_months', ['2026-02-01', '2027-01-31']],
]);
