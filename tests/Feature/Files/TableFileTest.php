<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Support\TableFile;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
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
