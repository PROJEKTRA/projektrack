<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\StoredFile;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Rates\Domain\Rates;
use Modules\ServiceReports\Domain\ReportDoc;
use Modules\ServiceReports\Domain\ReportFiles;
use Modules\ServiceReports\Domain\ReportTemplate;
use Modules\ServiceReports\Domain\ServiceReport;
use Modules\Timesheets\Domain\Timesheets;

/*
 * S-1850: service reports as DOCX from a template of the company.
 */
beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-06-05 09:00:00');
    $this->tenant->update(['base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    foreach (['rates', 'service_reports'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    $this->admin = tplUser('admin', 'Ada Admin');
    [$this->first, $this->second] = [tplCompany('Muster GmbH'), tplCompany('Beispiel AG')];
    $this->project = tplProject('P-00001', 'Migration', $this->first);
    $this->emir = tplUser('employee', 'Emir Worker');
    ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $this->emir->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    app(Permissions::class)->flush();
    app(RoleManager::class)->refreshUserType($this->emir);
    app()->forgetScopedInstances();
    app(Rates::class)->add('tenant', null, '91.00', 'EUR', '2026-01-01', $this->admin);
    $package = app(WorkBreakdown::class)->add($this->project, ['name' => 'Alpha', 'billable' => true], null);
    foreach (['2026-05-04' => 'Setup', '2026-05-05' => 'Look at ${number} & <b>more</b>'] as $date => $text) {
        $entry = app(Timesheets::class)->book($this->emir, $package->id, $date, 80, $text);
        app(Timesheets::class)->submitBetween($this->emir, $date, $date);
        app(Timesheets::class)->approve($this->admin, [(string) $entry?->id]);
    }
    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
});

function tplUser(string $role, string $name): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => $name]);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

function tplCompany(string $name, string $locale = 'en'): Company
{
    return Company::query()->create(['number' => 'C-'.strtoupper(bin2hex(random_bytes(3))), 'name' => $name, 'kind' => 'customer', 'status' => 'active', 'document_locale' => $locale, 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
}

function tplProject(string $number, string $name, Company $company): Project
{
    return Project::query()->create(['number' => $number, 'name' => $name, 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
}

/** A paragraph; each text is a run of its own, as an editor cuts them. */
function tplP(string ...$texts): string
{
    return '<w:p>'.implode('', array_map(fn (string $t): string => '<w:r><w:t xml:space="preserve">'.htmlspecialchars($t, ENT_XML1).'</w:t></w:r>', $texts)).'</w:p>';
}

/** All that a template has to have. */
function tplBody(string $more = ''): string
{
    return tplP('Ours: ', '${number}').tplP('${customer}').tplP('${project}').tplP('${period}').$more.tplP('${rows}').tplP('${sums}');
}

/** @param array<string, string|null> $parts name of a part => its content, or null for none */
function tplFile(string $body, array $parts = [], string $attributes = ''): string
{
    $w = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
    $types = '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>';
    $all = array_filter([
        '[Content_Types].xml' => $types,
        '_rels/.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>',
        'docProps/core.xml' => '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:creator>Inside Person</dc:creator></cp:coreProperties>',
        'word/document.xml' => "<w:document {$w}><w:body>{$body}<w:sectPr/></w:body></w:document>",
        ...$parts,
    ], is_string(...));
    $path = (string) tempnam(sys_get_temp_dir(), 'tpl');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ($all as $name => $xml) {
        $zip->addFromString($name, str_starts_with($xml, '<') ? '<?xml version="1.0" encoding="UTF-8"?>'.$xml : $xml);
    }
    $zip->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}

/** @param array<string, mixed> $more */
function tplSave(string $bytes, array $more = [], string $name = 'ours.docx'): TestResponse
{
    app()->forgetScopedInstances();

    return test()->post('/service-reports/templates', ['file' => UploadedFile::fake()->createWithContent($name, $bytes), ...$more]);
}

/** @param array<string, mixed> $more */
function tplReport(array $more = []): ServiceReport
{
    app()->forgetScopedInstances();
    test()->post('/service-reports', ['project_id' => test()->project->id, 'period_from' => '2026-05-01', 'period_to' => '2026-05-31', 'with_amounts' => true, ...$more])->assertSessionHasNoErrors();
    app(TenantContext::class)->set(Tenant::query()->firstOrFail());

    return ServiceReport::query()->orderByDesc('number')->orderByDesc('version')->firstOrFail();
}

/** @return array<string, string> the parts of a DOCX file */
function tplParts(string $bytes): array
{
    $path = (string) tempnam(sys_get_temp_dir(), 'tpl');
    file_put_contents($path, $bytes);
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    $parts = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $parts[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
    }
    $zip->close();
    unlink($path);

    return $parts;
}

/** The words of a DOCX file, a line for each paragraph and cell. */
function tplText(string $bytes, string $part = 'word/document.xml'): string
{
    $xml = tplParts($bytes)[$part];
    expect(simplexml_load_string($xml))->not->toBeFalse();

    return html_entity_decode(strip_tags(str_replace('</w:p>', "\n", $xml)), ENT_XML1 | ENT_QUOTES);
}

function tplDocx(ServiceReport $report): string
{
    return app(ReportFiles::class)->render($report, 'docx');
}

it('gives a template that works in the language of the reader, with the list of the placeholders', function () {
    $page = $this->get('/service-reports/templates')->assertOk();
    expect($page->inertiaProps('templates'))->toBe([])->and($page->inertiaProps('placeholders.0'))->toMatchArray(['name' => '${number}', 'required' => true])
        ->and(array_column($page->inertiaProps('companies'), 'text'))->toBe(['Muster GmbH']);
    foreach (array_column($page->inertiaProps('languages'), 'value') as $locale) {
        $starter = (string) $this->get("/service-reports/templates/starter/{$locale}")->assertOk()->assertHeader('Content-Disposition', "attachment; filename=\"template-{$locale}.docx\"")->getContent();
        tplSave($starter, ['locale' => $locale])->assertSessionHasNoErrors()->assertRedirect('/service-reports/templates');
    }
    $this->get('/service-reports/templates/starter/xy')->assertNotFound();
    // Filled, it says what the document of the program says.
    $report = tplReport();
    $lines = fn (string $bytes): array => array_values(array_filter(array_map(trim(...), explode("\n", tplText($bytes)))));
    expect($lines(tplDocx($report)))->toBe($lines(app(ReportDoc::class)->own($report)));
});

it('fills a template with the rows, groups and sums of the program, wherever an editor cut a placeholder (S-1850)', function () {
    $header = '<w:hdr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'.tplP('Report $', '{num', 'ber} of ${seller}').'</w:hdr>';
    tplSave(tplFile(tplP('For ${cus', 'tomer}, ', '${hours} h, ${amount}').tplBody(tplP('Own words')).tplP('${signature}'), ['word/header1.xml' => $header]))->assertSessionHasNoErrors();
    $report = tplReport(['look' => ['columns' => ['user', 'package'], 'group' => 'package', 'order' => 'date']]);
    $docx = tplDocx($report);
    $text = tplText($docx);
    $money = number_format($report->content()['amounts']['EUR'] / 100, 2);
    expect($text)->toContain('For Muster GmbH, 2:40 h, ')->toContain('Own words')->toContain('Migration')->toContain($money)->toContain('Setup')
        // A text of the report that looks like a placeholder or like markup stays a text.
        ->toContain('Look at ${number} & <b>more</b>')
        ->and(tplText($docx, 'word/header1.xml'))->toContain($report->number.' of ')
        ->and(substr_count($text, '${'))->toBe(1);
    // The tables are the very ones of the own document.
    $tables = function (string $bytes): array {
        preg_match_all('~<w:tbl>.*?</w:tbl>~s', tplParts($bytes)['word/document.xml'], $all);

        return preg_replace('~>\s+<~', '><', $all[0]);
    };
    expect($tables($docx))->toBe($tables(app(ReportDoc::class)->own($report)))->not->toBe([]);
    // Who made the template is not for the customer.
    expect(tplParts($docx)['docProps/core.xml'])->not->toContain('Inside Person');
});

it('takes the nearest template: customer and language, customer, language, company', function () {
    $second = tplProject('P-00002', 'Support', $this->second);
    foreach (['Everybody' => [], 'English' => ['locale' => 'en'], 'Muster' => ['company_id' => strtoupper($this->first->id)], 'Muster English' => ['company_id' => $this->first->id, 'locale' => 'en']] as $says => $for) {
        tplSave(tplFile(tplBody(tplP("Form: {$says}"))), $for)->assertSessionHasNoErrors();
    }
    app(TenantContext::class)->set($this->tenant);
    $report = tplReport();
    $form = function (ServiceReport $of, ?string $locale = null): string {
        app()->forgetScopedInstances();
        $of->locale = $locale ?? $of->locale;
        preg_match('/Form: (.*)/', tplText(tplDocx($of)), $found);

        return $found[1] ?? 'program';
    };
    expect($form($report))->toBe('Muster English')->and($form($report, 'bs'))->toBe('Muster');
    // The customer of the project of now counts as in the head of the report.
    $drop = fn (string $place) => $this->delete('/service-reports/templates/'.ReportTemplate::query()->where('place', $place)->sole()->id)->assertSessionHasNoErrors()->assertRedirect('/service-reports/templates');
    $drop("{$this->first->id}:en");
    expect($form($report, 'en'))->toBe('Muster');
    $drop("{$this->first->id}:-");
    expect($form($report, 'en'))->toBe('English')->and($form($report, 'bs'))->toBe('Everybody');
    $drop('-:en');
    $drop('-:-');
    expect($form($report, 'en'))->toBe('program')->and(StoredFile::query()->where('context', 'report_templates')->count())->toBe(0);
    expect($second->company_id)->toBe($this->second->id);
});

it('replaces the template for the same customer and language, and writes both down', function () {
    tplSave(tplFile(tplBody(tplP('Old'))))->assertSessionHasNoErrors();
    $old = StoredFile::query()->where('context', 'report_templates')->sole();
    tplSave(tplFile(tplBody(tplP('New'))))->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $template = ReportTemplate::query()->with('file')->sole();
    $entries = AuditEntry::query()->where('action', 'service_reports.template_saved')->orderBy('seq')->get();
    expect($entries)->toHaveCount(2)->and($entries[1]->contextData())->toEqual(['company_id' => null, 'locale' => null, 'sha256' => $template->file->sha256, 'replaces' => $old->sha256])
        ->and(Storage::disk($old->disk)->exists($old->storage_key))->toBeFalse()->and(tplText(tplDocx(tplReport())))->toContain('New')->not->toContain('Old');
});

it('keeps the files of an approved report when the template changes or goes', function () {
    tplSave(tplFile(tplBody(tplP('First form'))))->assertSessionHasNoErrors();
    $report = tplReport();
    $this->post("/service-reports/{$report->id}/approve")->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $bytes = fn (): string => app(ReportFiles::class)->bytes($report->refresh(), 'docx', $this->admin);
    $approved = $bytes();
    expect(tplText($approved))->toContain('First form');
    tplSave(tplFile(tplBody(tplP('Second form'))))->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    expect($bytes())->toBe($approved);
    $this->delete('/service-reports/templates/'.ReportTemplate::query()->sole()->id)->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    expect($bytes())->toBe($approved);
});

it('changes nothing about the PDF, and never the report on a person', function () {
    tplSave(tplFile(tplBody(tplP('Our form'))))->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $report = tplReport(['project_id' => null, 'scope' => 'person', 'scope_id' => $this->emir->id, 'with_amounts' => false]);
    expect(tplText(tplDocx($report)))->not->toContain('Our form');
});

it('shows a sample with invented data and keeps nothing of it', function () {
    tplSave(tplFile(tplBody(tplP('Our form'))), ['company_id' => $this->first->id])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $id = ReportTemplate::query()->sole()->id;
    $row = $this->get('/service-reports/templates')->assertOk()->inertiaProps('templates.0');
    expect($row)->toMatchArray(['id' => $id, 'company' => 'Muster GmbH', 'locale' => null, 'name' => 'ours.docx', 'usable' => true]);
    $text = tplText((string) $this->get("/service-reports/templates/{$id}/sample")->assertOk()->getContent());
    expect($text)->toContain('Our form')->toContain('SR-0000-0000')->not->toContain('Muster GmbH')->not->toContain('service_reports:')
        ->and(ServiceReport::query()->count())->toBe(0);
});

it('names what a template lacks, what the program does not know and what needs a line of its own', function (string $body, string $why, string $names) {
    tplSave(tplFile($body))->assertSessionHasErrors(['file' => __("service_reports:template.{$why}", ['names' => $names], 'en')]);
    app(TenantContext::class)->set($this->tenant);
    expect(ReportTemplate::query()->count())->toBe(0)->and(StoredFile::query()->where('context', 'report_templates')->count())->toBe(0);
})->with([
    'unknown' => [fn () => tplBody(tplP('${nummer} and ${Customer}')), 'unknown', '${nummer}, ${Customer}'],
    'missing' => [fn () => tplP('${number}').tplP('${customer}').tplP('${project}').tplP('${period}').tplP('${rows}'), 'missing', '${sums}'],
    'inside a line' => [fn () => tplBody(tplP('Sign here: ${signature}')), 'not_alone', '${signature}'],
    'twice, once inside a line' => [fn () => tplBody(tplP('see ${rows}')), 'not_alone', '${rows}'],
]);

it('refuses a file that could run, load or tell something', function (Closure $file, string $why, string $what = '') {
    tplSave($file())->assertSessionHasErrors(['file' => __("service_reports:template.refused_{$why}", ['what' => $what], 'en')]);
    app(TenantContext::class)->set($this->tenant);
    expect(StoredFile::query()->where('context', 'report_templates')->count())->toBe(0);
})->with(function () {
    $rels = fn (string $relation): string => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$relation.'</Relationships>';
    $type = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $field = fn (string ...$pieces): string => '<w:p><w:r><w:fldChar w:fldCharType="begin"/></w:r>'.implode('', array_map(fn (string $p): string => "<w:r><w:instrText>{$p}</w:instrText></w:r>", $pieces)).'<w:r><w:fldChar w:fldCharType="end"/></w:r></w:p>';

    return [
        'macros' => [fn (): string => tplFile(tplBody(), ['word/vbaProject.bin' => 'x']), 'macros'],
        'a type with macros' => [fn (): string => tplFile(tplBody(), ['[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/word/document.xml" ContentType="application/vnd.ms-word.document.macroEnabled.main+xml"/></Types>']), 'macros'],
        'an embedded file' => [fn (): string => tplFile(tplBody(), ['word/embeddings/oleObject1.bin' => 'x']), 'macros'],
        'a page to load' => [fn (): string => tplFile(tplBody(), ['word/part.html' => 'x']), 'macros'],
        'a picture from elsewhere' => [fn (): string => tplFile(tplBody(), ['word/_rels/document.xml.rels' => $rels("<Relationship Id=\"r1\" Type=\"{$type}/image\" Target=\"https://else.example/a.png\" TargetMode=\"External\"/>")]), 'links', 'https://else.example/a.png'],
        'a document template from elsewhere' => [fn (): string => tplFile(tplBody(), ['word/_rels/settings.xml.rels' => $rels("<Relationship Id=\"r1\" Type=\"{$type}/attachedTemplate\" Target=\"file:///c:/x.dotm\" TargetMode=\"External\"/>")]), 'links', 'file:///c:/x.dotm'],
        'a link to a file' => [fn (): string => tplFile(tplBody(), ['word/_rels/document.xml.rels' => $rels("<Relationship Id=\"r1\" Type=\"{$type}/hyperlink\" Target=\"file://else/share\" TargetMode=\"External\"/>")]), 'links', 'file://else/share'],
        'a field that loads' => [fn (): string => tplFile(tplBody($field(' INCLUDE', 'TEXT "c:\\x.txt" '))), 'links', 'INCLUDETEXT'],
        'a field that starts a program' => [fn (): string => tplFile(tplBody('<w:p><w:fldSimple w:instr=" DDEAUTO cmd "/></w:p>')), 'links', 'DDEAUTO'],
        'a comment' => [fn (): string => tplFile(tplBody(), ['word/comments.xml' => '<w:comments xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:comment w:id="0" w:author="A"/></w:comments>']), 'comments'],
        'a tracked change' => [fn (): string => tplFile(tplBody('<w:p><w:del w:id="1" w:author="A"><w:r><w:delText>30 percent off</w:delText></w:r></w:del></w:p>')), 'comments'],
        'an entity' => [fn (): string => tplFile(tplBody(), ['word/document.xml' => '<!DOCTYPE a [<!ENTITY b "c">]><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"/>']), 'file'],
        'too much unpacked' => [fn (): string => tplFile(tplBody(), ['word/media/image1.png' => str_repeat("\0", 21_000_000)]), 'file'],
        'too much text' => [fn (): string => tplFile(tplBody(), ['word/styles.xml' => '<a>'.str_repeat(' ', 4_100_000).'</a>']), 'file'],
        'a broken part' => [fn (): string => tplFile(tplBody(), ['word/styles.xml' => '<a>']), 'file'],
    ];
});

it('takes links to pages, contents and page numbers as they are', function () {
    $rels = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="r1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="https://seller.example" TargetMode="External"/></Relationships>';
    $body = '<w:p><w:fldSimple w:instr=" PAGE "/></w:p><w:p><w:r><w:instrText> HYPERLINK "https://seller.example/link" </w:instrText></w:r></w:p>';
    tplSave(tplFile(tplBody($body), ['word/_rels/document.xml.rels' => $rels]))->assertSessionHasNoErrors();
});

it('takes no other kind of file, and none that is too large', function () {
    tplSave('plain text', name: 'ours.docx')->assertSessionHasErrors('file');
    tplSave(tplFile(tplBody()), name: 'ours.docm')->assertSessionHasErrors('file');
    tplSave(tplFile(tplBody(), ['word/media/image1.png' => random_bytes(5_300_000)]))->assertSessionHasErrors('file');
    expect(ReportTemplate::query()->count())->toBe(0);
});

it('fills a template from right to left', function () {
    $this->tenant->update(['default_locale' => 'en']);
    tplSave(tplFile(tplBody()))->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $report = tplReport();
    $report->locale = 'xx-rtl';
    app()->forgetScopedInstances();
    $xml = tplParts(tplDocx($report))['word/document.xml'];
    // The number stays together between words read from the right, and the tables start there.
    expect($xml)->toContain("\u{200E}{$report->number}\u{200E}")->toContain('w:bidiVisual')
        ->and(tplParts(app(ReportDoc::class)->starter('xx-rtl'))['word/document.xml'])->toContain('<w:bidi');
});

it('stops the DOCX of a report whose template was locked or changed, and says so', function (Closure $harm) {
    tplSave(tplFile(tplBody()))->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $report = tplReport();
    $harm(StoredFile::query()->where('context', 'report_templates')->sole());
    app()->forgetScopedInstances();
    expect(fn () => tplDocx($report))->toThrow(ValidationException::class, __('service_reports:template.unusable', [], 'en'));
    app(ReportFiles::class)->render($report, 'csv');
    $this->get('/service-reports/templates/'.ReportTemplate::query()->sole()->id.'/sample')->assertRedirect()->assertSessionHasErrors('report');
})->with([
    'infected' => [fn (StoredFile $f) => $f->forceFill(['scan_status' => 'infected'])->save()],
    'changed' => [fn (StoredFile $f) => Storage::disk($f->disk)->put($f->storage_key, 'x')],
    'gone' => [fn (StoredFile $f) => Storage::disk($f->disk)->delete($f->storage_key)],
]);

it('is only for who sets up the company, and names no customer one does not see', function () {
    tplSave(tplFile(tplBody()), ['company_id' => $this->first->id])->assertSessionHasNoErrors();
    // A customer without a project of the person is not there.
    tplSave(tplFile(tplBody()), ['company_id' => $this->second->id])->assertSessionHasErrors('company_id');
    tplSave(tplFile(tplBody()), ['locale' => 'tlh'])->assertSessionHasErrors('locale');
    app(TenantContext::class)->set($this->tenant);
    $id = ReportTemplate::query()->sole()->id;
    expect($this->get('/service-reports')->assertOk()->inertiaProps('templatesUrl'))->toBe('/service-reports/templates');
    $controller = tplUser('controller', 'Lena Lead');
    $this->actingAs($controller);
    expect($this->get('/service-reports')->assertOk()->inertiaProps('templatesUrl'))->toBeNull();
    foreach ([['get', ''], ['get', "/{$id}/sample"], ['get', '/starter/en'], ['post', ''], ['delete', "/{$id}"]] as [$method, $path]) {
        app()->forgetScopedInstances();
        $this->{$method}("/service-reports/templates{$path}")->assertForbidden();
    }
    // The password was entered too long ago.
    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => 0]);
    $this->answersConfirmations = false;
    $this->get('/service-reports/templates')->assertRedirect();
});

it('does the same over the API', function () {
    $token = fn (array $scopes): string => app(ApiTokens::class)->create($this->admin, 't', $scopes, 30)['secret'];
    [$read, $all] = [$token(['service_reports:read']), $token(['service_reports:read', 'core:admin'])];
    app('auth')->forgetGuards();
    $to = '/api/v1/service-reports/templates';
    $file = fn (): UploadedFile => UploadedFile::fake()->createWithContent('ours.docx', tplFile(tplBody(tplP('Our form'))));
    $this->withToken($read)->post($to, ['file' => $file()], ['Accept' => 'application/json'])->assertForbidden();
    app('auth')->forgetGuards();
    $id = $this->withToken($all)->post($to, ['file' => $file(), 'locale' => 'en'], ['Accept' => 'application/json'])->assertCreated()->assertJson(['company_id' => null, 'locale' => 'en', 'name' => 'ours.docx', 'usable' => true])->json('id');
    $this->getJson($to)->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('placeholders.0.name', '${number}');
    expect(tplText((string) $this->get("{$to}/{$id}/sample")->assertOk()->getContent()))->toContain('Our form');
    $this->get("{$to}/starter/en")->assertOk();
    $this->deleteJson("{$to}/{$id}")->assertNoContent();
    $this->deleteJson("{$to}/{$id}")->assertNotFound();
});
