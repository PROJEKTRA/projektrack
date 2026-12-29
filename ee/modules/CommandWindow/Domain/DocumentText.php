<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\CommandWindow\Domain;

use App\Support\BoundedPdfParser;
use App\Support\PlainXml;
use App\Support\TableFile;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Smalot\PdfParser\Config;
use Throwable;
use XMLReader;
use ZipArchive;

/**
 * The text of a document, taken on our own server (S-1864). What is too large,
 * locked or without text is refused; nothing of it is kept.
 */
final class DocumentText
{
    /** Characters a person sees and sends at once. */
    public const int LONGEST = 20_000;

    /** The same with the number that stands before each line, so that the task of the model fits beside it. */
    private const int LONGEST_NUMBERED = 24_000;

    private const int MOST_BYTES = 1_000_000;

    private const int PDF_PAGES = 50;

    private const int PDF_SECONDS = 15;

    private const int PDF_STREAM = 32 * 1024 * 1024;

    private const int PDF_STREAMS = 64 * 1024 * 1024;

    private const int DOCX_PARTS = 1000;

    private const int DOCX_BYTES = 40_000_000;

    private const int DOCX_XML = 8_000_000;

    private const int TABLE_ROWS = 2000;

    private const int PICTURE_SIDE = 1600;

    private const string WORD = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    /**
     * @return array{text: string, cut: bool, rows: int|null} rows of a table without its heading, null for anything else
     *
     * @throws ValidationException
     */
    public static function of(string $mime, string $extension, string $bytes): array
    {
        $rows = null;
        if ($mime === 'application/pdf') {
            $text = BoundedPdfParser::within(fn (): string => self::pdf($bytes));
        } elseif ($extension === 'docx') {
            $text = self::docx($bytes);
        } elseif (in_array($extension, ['csv', 'xlsx'], true)) {
            $table = TableFile::read($bytes, self::TABLE_ROWS);
            $rows = count($table['rows']);
            $text = implode("\n", array_map(fn (?array $cells): string => implode(' | ', $cells ?? []), [$table['columns'], ...$table['rows']]));
        } else {
            $text = mb_check_encoding($bytes, 'UTF-8') ? $bytes : (string) mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        }
        $long = strlen($text) > self::MOST_BYTES;
        $text = self::plain($text);
        if ($text === '') {
            self::refuse('no_text');
        }

        $fits = self::fitting(mb_substr($text, 0, self::LONGEST));

        return ['text' => $fits, 'cut' => $long || $fits !== $text, 'rows' => $rows];
    }

    /** As many of its lines as can be sent at once. */
    public static function fitting(string $text): string
    {
        $size = 0;
        $lines = explode("\n", $text);
        foreach ($lines as $i => $line) {
            $size += mb_strlen("{$i}: {$line}\n");
            if ($size > self::LONGEST_NUMBERED) {
                return implode("\n", array_slice($lines, 0, $i));
            }
        }

        return $text;
    }

    /** Short lines without what nobody can see: a person reads what is sent. */
    public static function plain(string $text): string
    {
        // The picture of a contact card goes first. The rest is far more than is read: millions of short lines would take all memory.
        $text = (string) preg_replace('~^[ \t]?[A-Za-z0-9+/=]{60,}[ \t]*(?:\r?\n|\z)~m', '', $text);
        $text = mb_scrub(substr(ltrim($text), 0, self::MOST_BYTES), 'UTF-8');
        // Also marks that change the direction or have no width: they could hide words from who reads it.
        $text = (string) preg_replace('/[\x{034F}\x{061C}\x{115F}\x{1160}\x{180B}-\x{180F}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{2800}\x{3164}\x{FE00}-\x{FE0F}\x{FEFF}\x{FFA0}\x{00AD}\x{17B4}\x{17B5}\x{FFF0}-\x{FFFB}\x{1D173}-\x{1D17A}\x{E0000}-\x{E0FFF}]|[^\P{Cc}\n\t]/u', '', str_replace(["\r\n", "\r"], "\n", $text));
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            $line = trim((string) preg_replace('/\s+/u', ' ', $line));
            // The picture of a contact card.
            if ($line !== '' && preg_match('~^(PHOTO|LOGO)[;:]|^[A-Za-z0-9+/=]{60,}$~', $line) !== 1) {
                $lines[] = $line;
            }
        }

        return implode("\n", $lines);
    }

    /** A picture as a JPEG no larger than a model needs to read it. */
    public static function small(string $bytes): string
    {
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            self::refuse('unreadable');
        }
        [$width, $height] = [imagesx($image), imagesy($image)];
        $by = min(1, self::PICTURE_SIDE / max($width, $height));
        [$w, $h] = [max(1, (int) round($width * $by)), max(1, (int) round($height * $by))];
        $small = imagecreatetruecolor($w, $h);
        imagefill($small, 0, 0, (int) imagecolorallocate($small, 255, 255, 255));
        imagecopyresampled($small, $image, 0, 0, 0, 0, $w, $h, $width, $height);
        ob_start();
        imagejpeg($small, null, 85);

        return (string) ob_get_clean();
    }

    private static function pdf(string $bytes): string
    {
        $until = microtime(true) + self::PDF_SECONDS;
        $config = new Config;
        $config->setDecodeMemoryLimit(self::PDF_STREAM);
        $config->setRetainImageContent(false);
        $text = '';
        try {
            foreach ((new BoundedPdfParser($config, self::PDF_STREAMS, true))->parseContent($bytes)->getPages() as $i => $page) {
                $text .= $page->getText()."\n";
                if ($i >= self::PDF_PAGES || mb_strlen($text) > self::LONGEST * 2 || microtime(true) > $until) {
                    break;
                }
            }
        } catch (Throwable $e) {
            self::refuse(str_contains(strtolower($e->getMessage()), 'secured') ? 'locked' : 'unreadable');
        }

        return $text;
    }

    private static function docx(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'doc');
        if ($path === false) {
            self::refuse('unreadable');
        }
        $zip = new ZipArchive;
        try {
            file_put_contents($path, $bytes);
            if ($zip->open($path, ZipArchive::RDONLY) !== true) {
                self::refuse('unreadable');
            }
            // Looked at before anything is unpacked: a small file can hold gigabytes.
            [$size, $parts] = [0, []];
            for ($i = 0; $i < min($zip->numFiles, self::DOCX_PARTS + 1); $i++) {
                $part = $zip->statIndex($i);
                $size += $part['size'] ?? 0;
                // The letterhead stands in the head and foot of the page.
                if ($part !== false && preg_match('~^word/(document|header\d*|footer\d*)\.xml\z~', $part['name'], $m) === 1) {
                    $parts[$part['name']] = [$m[1] === 'document' ? 1 : (str_starts_with($m[1], 'header') ? 0 : 2), $part['size']];
                }
            }
            if ($zip->numFiles > self::DOCX_PARTS || $size > self::DOCX_BYTES || array_sum(array_column($parts, 1)) > self::DOCX_XML) {
                self::refuse('large');
            }
            asort($parts);
            $text = '';
            foreach (array_keys($parts) as $name) {
                $text .= self::words((string) $zip->getFromName($name));
            }

            return $text;
        } catch (RuntimeException) {
            self::refuse('unreadable');
        } finally {
            @$zip->close();
            @unlink($path);
        }
    }

    /** @throws RuntimeException when it is no plain XML */
    private static function words(string $xml): string
    {
        $text = '';
        $in = false;
        foreach (PlainXml::nodes($xml) as $node) {
            $name = $node->namespaceURI === self::WORD ? $node->localName : '';
            if ($node->nodeType === XMLReader::ELEMENT) {
                $in = $name === 't' && ! $node->isEmptyElement;
                $text .= match ($name) {
                    'tab' => ' ', 'br', 'cr' => "\n", default => ''
                };
            } elseif ($node->nodeType === XMLReader::END_ELEMENT) {
                $in = false;
                $text .= match ($name) {
                    'p', 'tr' => "\n", 'tc' => ' | ', default => ''
                };
            } elseif ($in) {
                $text .= $node->value;
            }
            if (strlen($text) > self::LONGEST * 8) {
                break;
            }
        }

        // The cells of a row on one line.
        return str_replace("\n | ", ' | ', $text);
    }

    private static function refuse(string $why): never
    {
        throw ValidationException::withMessages(['file' => __("command_window:document.{$why}")]);
    }
}
