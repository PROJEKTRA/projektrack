<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Support\TableFile;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\MemoryDrawing;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/*
 * S-1795: a list from a spreadsheet file, read as it looks, with nothing calculated or fetched.
 */

function sheetFile(Closure $fill): string
{
    $book = new Spreadsheet;
    $fill($book);
    ob_start();
    $writer = new Xlsx($book);
    $writer->setPreCalculateFormulas(false);
    $writer->save('php://output');

    return (string) ob_get_clean();
}

/** The file with these cells or rows, whose style 1 has this format. */
function cellFile(string $format, string $cells, ?string $file = null): string
{
    $rows = str_starts_with($cells, '<row') ? $cells : "<row r=\"1\">{$cells}</row>";
    $file = sheetWith($file ?? wideSheet(1, 1), 'xl/worksheets/sheet1.xml', fn (string $xml): string => (string) preg_replace_callback('~<sheetData>.*</sheetData>~s', fn (): string => "<sheetData>{$rows}</sheetData>", $xml));

    return sheetWith($file, 'xl/styles.xml', fn (): string => '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts><numFmt numFmtId="200" formatCode="'.htmlspecialchars($format, ENT_XML1 | ENT_QUOTES).'"/></numFmts><cellXfs><xf numFmtId="0"/><xf numFmtId="200"/></cellXfs></styleSheet>');
}

/** The file with one part changed or added. */
function sheetWith(string $file, string $part, Closure $change): string
{
    $path = tempnam(sys_get_temp_dir(), 'sheet');
    file_put_contents($path, $file);
    $zip = new ZipArchive;
    $zip->open($path);
    $zip->addFromString($part, $change((string) $zip->getFromName($part)));
    $zip->close();
    $file = (string) file_get_contents($path);
    unlink($path);

    return $file;
}

function tableError(string $content, int $max = 500): string
{
    try {
        TableFile::read($content, $max);
    } catch (ValidationException $e) {
        return $e->errors()['file'][0];
    }

    return '';
}

it('reads the first sheet as it looks', function () {
    $file = sheetFile(function (Spreadsheet $book): void {
        $sheet = $book->getActiveSheet();
        $sheet->fromArray(['Name', 'Postal code', 'VAT', 'Since', 'Days', 'Sum']);
        $sheet->setCellValueExplicit('A2', "\u{160}ume d.o.o.", DataType::TYPE_STRING);
        $sheet->setCellValue('B2', 1067)->getStyle('B2')->getNumberFormat()->setFormatCode('00000');
        $sheet->setCellValueExplicit('C2', '012345678901', DataType::TYPE_STRING);
        $sheet->setCellValue('D2', 46388)->getStyle('D2')->getNumberFormat()->setFormatCode('yyyy-mm-dd');
        $sheet->setCellValue('E2', 14);
        $sheet->setCellValue('F2', '=1+1');
        // Row 3 stays empty; a gap in the middle of row 4.
        $sheet->setCellValue('A4', 'Second')->setCellValue('C4', 'X');
        $book->createSheet()->setCellValue('A1', 'Other');
    });
    $read = TableFile::read($file, 500);

    expect($read['columns'])->toBe(['Name', 'Postal code', 'VAT', 'Since', 'Days', 'Sum'])
        ->and(array_keys($read['rows']))->toBe([2, 4])
        ->and(array_slice($read['rows'][2] ?? [], 0, 5))->toBe(["\u{160}ume d.o.o.", '01067', '012345678901', '2027-01-01', '14'])
        ->and($read['rows'][4])->toBe(['Second', '', 'X']);
});

it('takes the stored value of a formula and never fetches anything', function () {
    $file = sheetFile(fn (Spreadsheet $book) => $book->getActiveSheet()->fromArray([['Name'], ['=WEBSERVICE("http://127.0.0.1:9/x")']]));
    $file = sheetWith($file, 'xl/worksheets/sheet1.xml', fn (string $xml): string => (string) preg_replace('~(<f>[^<]*</f>)<v>[^<]*</v>|(<f>[^<]*</f>)(?!<v>)~', '$1$2<v>stored</v>', $xml));
    expect(TableFile::read($file, 500)['rows'])->toBe([2 => ['stored']]);
});

it('refuses what is no list', function (Closure $content, string $why, int $max = 0) {
    expect(tableError($content()))->toBe(__("core:table.{$why}", ['max' => $max, 'line' => 0]));
})->with([
    'a damaged file' => [fn (): string => substr(sheetFile(fn (Spreadsheet $b) => $b->getActiveSheet()->fromArray([['A'], ['b']])), 0, 900), 'not_table'],
    'another packed file' => [fn (): string => sheetWith('', 'word/document.xml', fn (): string => 'x'), 'not_table'],
    'half a sheet' => [fn (): string => sheetWith(sheetFile(fn (Spreadsheet $b) => $b->getActiveSheet()->fromArray([['A'], ['b']])), 'xl/worksheets/sheet1.xml', fn (string $xml): string => substr($xml, 0, intdiv(strlen($xml), 2))), 'not_table'],
    'cut texts' => [fn (): string => sheetWith(sheetFile(fn (Spreadsheet $b) => $b->getActiveSheet()->fromArray([['A'], ['b']])), 'xl/sharedStrings.xml', fn (string $xml): string => substr($xml, 0, -20)), 'not_table'],
    'cut relations' => [fn (): string => sheetWith(sheetFile(fn (Spreadsheet $b) => $b->getActiveSheet()->fromArray([['A'], ['b']])), 'xl/_rels/workbook.xml.rels', fn (string $xml): string => substr($xml, 0, -20)), 'not_table'],
    'a cell that does not exist' => [fn (): string => sheetWith(sheetFile(fn (Spreadsheet $b) => $b->getActiveSheet()->fromArray([['A'], ['b']])), 'xl/worksheets/sheet1.xml', fn (string $xml): string => str_replace('r="A2"', 'r="A0B"', $xml)), 'not_table'],
    'only headings' => [fn (): string => sheetFile(fn (Spreadsheet $b) => $b->getActiveSheet()->fromArray(['A', 'B'])), 'empty'],
    'nothing' => [fn (): string => sheetFile(fn (Spreadsheet $b) => null), 'empty'],
    'too many rows' => [fn (): string => sheetFile(fn (Spreadsheet $b) => $b->getActiveSheet()->fromArray(array_fill(0, 502, ['x']))), 'too_many', 500],
    'a row far down' => [fn (): string => sheetFile(fn (Spreadsheet $b) => $b->getActiveSheet()->fromArray([['A'], ['b']])->setCellValue('A900000', 'x')), 'too_many', 5000],
    'too many columns' => [fn (): string => sheetFile(fn (Spreadsheet $b) => $b->getActiveSheet()->fromArray([array_fill(0, 61, 'x'), ['x']])), 'too_many_columns', 60],
]);

it('looks at the size before anything is unpacked', function () {
    $file = sheetWith(sheetFile(fn (Spreadsheet $b) => $b->getActiveSheet()->fromArray([['A'], ['b']])), 'xl/media/big.bin', fn (): string => str_repeat("\0", 21_000_000));
    expect(strlen($file))->toBeLessThan(100_000)->and(tableError($file))->toBe(__('core:table.too_large'));
});

it('reads no file of the server by an entity', function () {
    $file = sheetFile(fn (Spreadsheet $b) => $b->getActiveSheet()->fromArray([['A'], ['b']]));
    $file = sheetWith($file, 'xl/sharedStrings.xml', fn (string $xml): string => str_replace('<sst', '<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/hosts">]><sst', str_replace('<t>b</t>', '<t>&e;</t>', $xml)));
    expect(tableError($file))->toBe(__('core:table.not_table'));
});

/** A sheet with these columns widened and these rows of cells. */
function wideSheet(int $rows, int $cells): string
{
    $lines = '';
    for ($r = 1; $r <= $rows; $r++) {
        $lines .= "<row r=\"{$r}\" ht=\"15\">";
        for ($c = 1; $c <= $cells; $c++) {
            $lines .= '<c r="'.Coordinate::stringFromColumnIndex($c).$r.'"><v>1</v></c>';
        }
        $lines .= '</row>';
    }

    return sheetWith(sheetFile(fn (Spreadsheet $b) => $b->getActiveSheet()->fromArray([['A'], ['b']])), 'xl/worksheets/sheet1.xml', fn (string $xml): string => (string) preg_replace('~(<cols>.*?</cols>)?<sheetData>.*</sheetData>~s', "<cols><col min=\"1\" max=\"16384\" width=\"12\"/></cols><sheetData>{$lines}</sheetData>", $xml));
}

/** Seconds this process has worked. A clock on the wall would also count what else the computer does. */
function sheetSeconds(): float
{
    $used = (array) getrusage();

    return $used['ru_utime.tv_sec'] + $used['ru_stime.tv_sec'] + ($used['ru_utime.tv_usec'] + $used['ru_stime.tv_usec']) / 1e6;
}

it('reads a list whose columns are widened to the edge of the sheet, and quickly', function () {
    $file = wideSheet(400, 3);
    $from = sheetSeconds();
    expect(TableFile::read($file, 500)['rows'])->toHaveCount(399)->and(sheetSeconds() - $from)->toBeLessThan(3.0);
});

it('stops at a small file that would take minutes or the memory (security review)', function (int $rows, int $cells, string $why, int $max) {
    $file = wideSheet($rows, $cells);
    expect(strlen($file))->toBeLessThan(1_000_000);
    $from = sheetSeconds();
    memory_reset_peak_usage();
    $before = memory_get_usage();
    expect(tableError($file))->toBe(__("core:table.{$why}", ['max' => $max, 'line' => $max]))
        ->and(sheetSeconds() - $from)->toBeLessThan(5.0)->and(memory_get_peak_usage() - $before)->toBeLessThan(96_000_000);
})->with([
    'many cells' => [3000, 60, 'too_large', 0],
    'more than a list ever has' => [5000, 60, 'too_large', 0],
    'many rows' => [30_000, 1, 'too_many', 5000],
    'more rows than a file has' => [100_000, 1, 'too_many', 5000],
]);

it('takes no more time or memory for a small file full of elements a list does not need (security review of 0.28, M1)', function (string $part, string $before, string $element, int $times, string $why = '') {
    $file = sheetWith(wideSheet(2, 2), $part, fn (string $xml): string => str_contains($xml, $before) ? str_replace($before, $before.str_repeat($element, $times), $xml) : '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si>'.str_repeat($element, $times).'</si></sst>');
    expect(strlen($file))->toBeLessThan(1_000_000);
    $from = sheetSeconds();
    memory_reset_peak_usage();
    $start = memory_get_usage();
    expect(tableError($file))->toBe($why === '' ? '' : __("core:table.{$why}"))->and(sheetSeconds() - $from)->toBeLessThan(5.0)->and(memory_get_peak_usage() - $start)->toBeLessThan(96_000_000);
})->with([
    'formats' => ['xl/styles.xml', '<cellXfs count="1">', '<xf/>', 20_000],
    'formats of numbers' => ['xl/styles.xml', '<numFmts count="0"/>', '<numFmts><numFmt numFmtId="200" formatCode="0.0"/></numFmts>', 5000],
    'pieces of a text' => ['xl/sharedStrings.xml', '@@', '<r><rPr/><t>a</t></r>', 100_000],
    'pieces of a text with a prefix' => ['xl/sharedStrings.xml', '@@', '<x:r xmlns:x="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><x:t>a</x:t></x:r>', 40_000, 'not_table'],
    'conditions' => ['xl/worksheets/sheet1.xml', '</sheetData>', '<conditionalFormatting sqref="A1"><cfRule type="expression" priority="1"><formula>1</formula></cfRule></conditionalFormatting>', 20_000],
    'empty rows' => ['xl/worksheets/sheet1.xml', '<sheetData>', '<row ht="20"/>', 150_000],
    'merged cells' => ['xl/worksheets/sheet1.xml', '</sheetData>', '<mergeCell ref="A9:B9"/>', 20_000],
]);

it('cannot be led around what it counts (second security review of 0.28, M1 to M3)', function (Closure $change, string $why) {
    $file = $change(wideSheet(2, 2));
    expect(strlen($file))->toBeLessThan(1_000_000);
    $from = sheetSeconds();
    memory_reset_peak_usage();
    $start = memory_get_usage();
    expect(tableError($file))->toBe($why === '' ? '' : __("core:table.{$why}"))->and(sheetSeconds() - $from)->toBeLessThan(5.0)->and(memory_get_peak_usage() - $start)->toBeLessThan(96_000_000);
})->with(function () {
    $formats = fn (string $xml): string => str_replace('<cellXfs count="1">', '<cellXfs count="1">'.str_repeat('<xf/>', 20_000), $xml);
    $columns = fn (string $before, string $open = '<cols>', string $close = '</cols>'): Closure => fn (string $file): string => sheetWith($file, 'xl/worksheets/sheet1.xml', fn (string $xml): string => str_replace('<sheetData>', $before.$open.str_repeat('<col min="1" max="16384" width="9"/>', 2000).$close.'<sheetData>', $xml));

    return [
        // Where nobody looks for formats: the library reads a part from wherever the book says it is.
        'formats among the pictures' => [function (string $file) use ($formats): string {
            $styles = '';
            $file = sheetWith($file, 'xl/styles.xml', function (string $xml) use (&$styles, $formats): string {
                $styles = $formats($xml);

                return $xml;
            });

            return sheetWith(sheetWith($file, 'xl/media/styles.xml', fn (): string => $styles), 'xl/_rels/workbook.xml.rels', fn (string $xml): string => str_replace('Target="styles.xml"', 'Target="media/styles.xml"', $xml));
        }, ''],
        ...array_map(fn (string $encoding): array => [fn (string $file): string => sheetWith($file, 'xl/styles.xml', fn (string $xml): string => (string) preg_replace('/encoding="[^"]*"/', "encoding=\"{$encoding}\"", $formats($xml), 1)), 'not_table'], ['8bit' => '8bit', 'HTML-ENTITIES' => 'HTML-ENTITIES', 'SJIS-win' => 'SJIS-win']),
        'formats in UTF-16' => [fn (string $file): string => sheetWith($file, 'xl/styles.xml', fn (string $xml): string => "\xFF\xFE".mb_convert_encoding(str_replace('encoding="UTF-8"', 'encoding="UTF-16"', $formats($xml)), 'UTF-16LE', 'UTF-8')), 'not_table'],
        // Each of these columns is as wide as the sheet.
        'columns behind a comment' => [$columns('<!-- <cols></cols> -->'), ''],
        'columns with a prefix' => [$columns('', '<a-b:cols xmlns:a-b="http://schemas.openxmlformats.org/spreadsheetml/2006/main">', '</a-b:cols >'), ''],
        'columns that are never closed' => [fn (string $file): string => sheetWith($file, 'xl/worksheets/sheet1.xml', fn (string $xml): string => str_replace('<sheetData>', str_repeat('<cols>', 100_000).'<sheetData>', $xml)), 'not_table'],
        'formats behind two marks of the byte order' => [fn (string $file): string => sheetWith($file, 'xl/styles.xml', fn (string $xml): string => "\xEF\xBB\xBF\xEF\xBB\xBF".$formats($xml)), 'not_table'],
        'formats behind an error' => [fn (string $file): string => sheetWith($file, 'xl/styles.xml', fn (string $xml): string => str_replace('<cellXfs', '<a b=c/><cellXfs', $formats($xml))), 'not_table'],
        'attributes nobody wrote' => [fn (string $file): string => sheetWith($file, 'xl/styles.xml', fn (): string => '<!DOCTYPE a [<!ATTLIST q '.implode(' ', array_map(fn (int $i): string => "b{$i} CDATA \"x\"", range(1, 2000))).'>]><a>'.str_repeat('<q/>', 19_000).'</a>'), 'not_table'],
        'one sheet 2,000 times' => [fn (string $file): string => sheetWith($file, 'xl/workbook.xml', fn (string $xml): string => (string) preg_replace_callback('~<sheet [^>]*/>~', fn (array $m): string => str_repeat($m[0], 2000), $xml)), ''],
        'an element of 60,000 attributes' => [fn (string $file): string => sheetWith($file, 'xl/styles.xml', fn (): string => '<a'.implode('', array_map(fn (int $i): string => " a{$i}=\"\"", range(1, 60_000))).'/>'), 'not_table'],
        // Third review: a question to the whole part hidden in a number, the book named 5,000 times, one sheet read again and again, names compared with names.
        'a question instead of a number' => [fn (string $file): string => sheetWith($file, 'xl/styles.xml', fn (string $xml): string => str_replace(['<numFmts count="0"/>', '<cellXfs count="1">'], ['<numFmts count="1"><numFmt numFmtId="200" formatCode="0"/></numFmts>'.str_repeat('<q/>', 2000), '<cellXfs count="1"><xf numFmtId="count(//*[count(//*[count(//*)&gt;0])&gt;0])"/>'], $xml)), ''],
        'one book 5,000 times' => [fn (string $file): string => sheetWith($file, '_rels/.rels', fn (string $xml): string => (string) preg_replace_callback('~<Relationship [^>]*officeDocument"[^>]*/>~', fn (array $m): string => str_repeat($m[0], 5000), $xml)), ''],
        'one sheet of 40,000 empty rows 40 times' => [fn (string $file): string => sheetWith(sheetWith($file, 'xl/workbook.xml', fn (string $xml): string => (string) preg_replace_callback('~<sheet [^>]*/>~', fn (array $m): string => str_repeat($m[0], 40), $xml)), 'xl/worksheets/sheet1.xml', fn (string $xml): string => str_replace('</sheetData>', str_repeat('<row ht="20" s="0" customFormat="1"/>', 40_000).'</sheetData>', $xml)), ''],
        'names within names' => [fn (string $file): string => sheetWith($file, 'xl/styles.xml', fn (): string => str_repeat('<a'.implode('', array_map(fn (int $i): string => " xmlns:p{$i}=\"u\"", range(1, 99))).'>', 240).str_repeat('<q'.implode('', array_map(fn (int $i): string => " p1:a{$i}=\"\"", range(1, 90))).'/>', 3000).str_repeat('</a>', 240)), 'not_table'],
        // Fourth review: letters written in another way, named far behind; a text multiplied by its format; a format that takes long, in every cell.
        'letters named behind a long gap' => [fn (string $file): string => sheetWith($file, 'xl/styles.xml', fn (): string => '<?xml version="1.0"'.str_repeat(' ', 200).'encoding="UTF-7"?>+ADw-+ACE-DOCTYPE a [+ADw-+ACE-ATTLIST q '.implode(' ', array_map(fn (int $i): string => "b{$i} CDATA \"x\"", range(1, 2000))).'+AD4-]+AD4-<a>'.str_repeat('<q/>', 19_000).'</a>'), 'not_table'],
        'one long text 250 times in its cell' => [fn (string $file): string => cellFile(str_repeat('@', 250), '<c t="inlineStr" s="1"><is><t>'.str_repeat('a', 1_200_000).'</t></is></c>', $file), 'too_large'],
        'a slow format in every cell' => [fn (string $file): string => cellFile('[Red]'.str_repeat('\\"', 125), str_repeat('<row>'.str_repeat('<c s="1"><v>46000.123456</v></c>', 60).'</row>', 660), $file), 'too_large'],
    ];
});

it('reads a list beside pictures, comments and a second sheet', function () {
    $file = sheetFile(function (Spreadsheet $book): void {
        $sheet = $book->getActiveSheet();
        $sheet->fromArray([['Name', 'Code'], ['Synthetic', '1']]);
        $sheet->getCell('B2')->getHyperlink()->setUrl('https://customer.example');
        $sheet->getComment('A2')->getText()->createText('For later');
        $sheet->getColumnDimension('A')->setWidth(40);
        $sheet->getStyle('B2')->getNumberFormat()->setFormatCode('00000');
        $picture = new MemoryDrawing;
        $picture->setImageResource(imagecreatetruecolor(20, 20));
        $picture->setCoordinates('D4')->setWorksheet($sheet);
        $book->createSheet()->setTitle('Other')->setCellValue('A1', 'x');
    });
    expect(TableFile::read($file, 500)['rows'])->toBe([2 => ['Synthetic', '00001']]);
});

it('reads a list with the formats, links and coloured texts of an ordinary office file', function () {
    $file = sheetFile(function (Spreadsheet $book): void {
        $sheet = $book->getActiveSheet();
        $sheet->fromArray(['Name', 'Mail']);
        for ($r = 2; $r <= 501; $r++) {
            $text = new RichText;
            $text->createTextRun('Synthetic ')->getFont()?->setBold(true);
            $text->createTextRun("{$r}");
            $sheet->setCellValue("A{$r}", $text)->setCellValue("B{$r}", "a{$r}@customer.example");
            $sheet->getCell("B{$r}")->getHyperlink()->setUrl("mailto:a{$r}@customer.example");
            $sheet->getStyle("A{$r}")->getFill()->setFillType('solid')->getStartColor()->setRGB(sprintf('%06X', $r * 97));
            $sheet->getStyle("B{$r}")->getNumberFormat()->setFormatCode('0.'.str_repeat('0', $r % 20 + 1));
        }
    });
    $table = TableFile::read($file, 500);
    expect($table['rows'])->toHaveCount(500)->and($table['rows'][501])->toBe(['Synthetic 501', 'a501@customer.example']);
});

it('stops at a small file whose cells all repeat one long text, and leaves nothing behind', function (string $text) {
    $before = glob(sys_get_temp_dir().'/tab*') ?: [];
    $lines = '';
    for ($r = 1; $r <= 2000; $r++) {
        $lines .= "<row r=\"{$r}\">".implode('', array_map(fn (int $c): string => '<c r="'.Coordinate::stringFromColumnIndex($c).$r.'" t="s"><v>0</v></c>', range(1, 18))).'</row>';
    }
    $file = sheetWith(wideSheet(1, 1), 'xl/worksheets/sheet1.xml', fn (string $xml): string => (string) preg_replace('~<sheetData>.*</sheetData>~s', "<sheetData>{$lines}</sheetData>", $xml));
    $file = sheetWith($file, 'xl/sharedStrings.xml', fn (): string => '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si>'.$text.'</si></sst>');
    memory_reset_peak_usage();
    $start = memory_get_usage();
    expect(strlen($file))->toBeLessThan(200_000)->and(tableError($file))->toBe(__('core:table.too_large'))
        ->and(memory_get_peak_usage() - $start)->toBeLessThan(150_000_000);
    // Windows removes a file that is still open only at the end of the process.
    if (PHP_OS_FAMILY !== 'Windows') {
        expect(glob(sys_get_temp_dir().'/tab*') ?: [])->toBe($before);
    }
})->with(['plain' => ['<t>'.str_repeat('a', 32_000).'</t>'], 'in pieces' => [str_repeat('<r><t>a</t></r>', 2000)]]);

it('reads texts, numbers and formulas as a spreadsheet program shows and stores them', function () {
    $file = sheetWith(sheetWith(wideSheet(1, 1), 'xl/worksheets/sheet1.xml', fn (string $xml): string => (string) preg_replace('~<sheetData>.*</sheetData>~s', '<sheetData><row><c t="s"><v>0</v></c><c t="inlineStr"><is><t>in_x000A_line</t></is></c><c t="b"><v>1</v></c><c><v>1e999999999</v></c></row>'
        .'<row r="3"><c r="B3"><f>1+1</f></c><c><f>1+1</f><v>2.5</v></c><c t="e"><v>#REF!</v></c><c t="str"><f>A1</f><v>1.234</v></c></row></sheetData>', $xml)), 'xl/sharedStrings.xml', fn (): string => '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><r><t>Word</t></r><r><t> two</t></r><rPh sb="0" eb="1"><t>sound</t></rPh></si></sst>');
    expect(TableFile::cells($file))->toBe([1 => ['Word two', "in\nline", '#', '#'], 3 => ['', '#', '2.5', '#REF!', '#']]);
});

it('reads the number a spreadsheet program reads, whatever stands beside it (fourth security review of 0.28)', function (string $cells, ?array $read) {
    $file = cellFile('General', $cells);
    if ($read === null) {
        expect(fn () => TableFile::cells($file))->toThrow(ValidationException::class);
    } else {
        expect(TableFile::cells($file))->toBe([1 => $read]);
    }
})->with([
    'a remark in the number' => ['<c><v>10<!--0--></v></c>', ['10']],
    'an instruction in the number' => ['<c><v>10<?a 0?></v></c>', ['10']],
    'a number of another language' => ['<c><v>10</v><x:v xmlns:x="u">0</x:v></c>', ['10']],
    'an element of another language in the number' => ['<c><v>1<x:v xmlns:x="u">5</x:v>0</v></c>', ['10']],
    'a cell of another language' => ['<c r="A1"><v>10</v></c><x:c xmlns:x="u" r="A1"><v>99</v></x:c>', ['10']],
    'a number kept for other programs' => ['<c><v>10</v><extLst><ext><v>99</v></ext></extLst></c>', ['10']],
    'a text kept for other programs' => ['<c t="inlineStr"><is><t>10</t></is><extLst><ext><t>9</t></ext></extLst></c>', ['10']],
    'two numbers' => ['<c><v>10</v><v>0</v></c>', null],
    'an element in the number' => ['<c><v>1<t>5</t>0</v></c>', null],
    'one cell twice' => ['<c r="A1"><v>10</v></c><c r="A1"><v>99</v></c>', null],
    'a text that is not there' => ['<c t="s"><v>7</v></c>', null],
    'a remark in a text' => ['<c t="inlineStr"><is><t>1<!--9-->0</t></is></c>', ['10']],
]);

it('knows a day by its format, and shows a number with its own digits (fourth security review of 0.28)', function () {
    foreach (['_-d.m.yyyy', '0 d', 'yyyy-00000', '[h]:mm', '[$-411]ge.m.d', '[Red]d.m.yy', str_repeat("\u{65E5}", 90).'d.m.yyyy'] as $day) {
        expect(TableFile::cells(cellFile($day, '<c s="1"><v>46000.5</v></c>'))[1])->toBe(['#'], $day);
    }
    foreach (['0.00 "days"', '#,##0.00 [$KM-141A]', '[Red]0.00', '0.00_d', '0.00\\d', 'GENERAL', '0.00E+00', '@'] as $number) {
        expect(TableFile::cells(cellFile($number, '<c s="1"><v>46000.5</v></c>'))[1])->toBe(['46000.5'], $number);
    }
    foreach (['General', 'GENERAL', '@'] as $plain) {
        expect(TableFile::read(cellFile($plain, '<row><c><v>1</v></c><c><v>2</v></c></row><row><c s="1"><v>99999.99</v></c><c s="1"><v>7.01</v></c></row>'), 5)['rows'][2])->toBe(['99999.99', '7.01'], $plain);
    }
    // The library loses the minus of the one and the number of the other.
    foreach (['[<100]0.0;0', 'General" kg"'] as $odd) {
        expect(TableFile::read(cellFile($odd, '<row><c><v>1</v></c></row><row><c s="1"><v>-1234.5</v></c></row>'), 5)['rows'][2])->toBe(['-1234.5'], $odd);
    }
    // Longer than any program writes: the number could be a day, so the file is not taken.
    expect(tableError(cellFile(str_repeat('0', 256), '<c s="1"><v>1</v></c>')))->toBe(__('core:table.not_table'));
});

it('takes what ordinary programs write as well: many bars in cells, empty cells far below, room around an index', function () {
    $bar = '<extLst><ext xmlns:x14="http://schemas.microsoft.com/office/spreadsheetml/2009/9/main" uri="x"><x14:id xmlns:xm="http://schemas.microsoft.com/office/excel/2006/main">a</x14:id></ext></extLst>';
    $file = sheetWith(cellFile('General', '<row r="1"><c r="A1" t="s"><v>'."\n0\n".'</v></c></row><row r="2"><c r="A2"><v>7</v></c></row><row r="6000"><c r="A6000" s="1"/></row>'), 'xl/sharedStrings.xml', fn (): string => '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>Name</t></si></sst>');
    $file = sheetWith($file, 'xl/worksheets/sheet1.xml', fn (string $xml): string => str_replace('</worksheet>', str_repeat('<conditionalFormatting>'.$bar.'</conditionalFormatting>', 211).'</worksheet>', $xml));
    expect(TableFile::read($file, 5))->toMatchArray(['columns' => ['Name'], 'rows' => [2 => ['7']]]);
});
