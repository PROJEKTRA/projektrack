<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Support;

use Closure;
use Error;
use Exception;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Document;
use Smalot\PdfParser\Element;
use Smalot\PdfParser\Element\ElementArray;
use Smalot\PdfParser\Element\ElementXRef;
use Smalot\PdfParser\Font;
use Smalot\PdfParser\Pages;
use Smalot\PdfParser\Parser;
use Smalot\PdfParser\PDFObject;
use Smalot\PdfParser\RawData\FilterHelper;
use Smalot\PdfParser\RawData\RawDataParser;

/**
 * The parser of the library with a limit for all streams of a PDF together: it
 * knows one only for each stream, and keeps every one of them in memory. A few
 * hundred bytes can also ask it for billions of steps: a font for a range of
 * characters, a tree of pages for the same branch again and again. What is known
 * of that is refused; within() ends the rest.
 */
final class BoundedPdfParser extends Parser
{
    /** Of all fonts together: some sixty of the largest a writer makes, in the memory a web server has. */
    private const int MOST_CHARACTERS = 4_000_000;

    /** In a range of characters; above it PHP counts no longer. */
    private const int LAST_CODE = 0xFFFFFFFF;

    /** Visits of all nodes of the page tree together. */
    private const int MOST_STEPS = 500_000;

    /** Pages of one PDF; for each the library copies the list of those before it. */
    private const int MOST_PAGES = 20_000;

    private const int SECONDS = 15;

    /** @var array<int, int|null> visits below a node of the page tree; null while it is on the way */
    private array $visits = [];

    /** @param bool $text whether the text is read, which needs the characters of the fonts */
    public function __construct(Config $config, int $total, private readonly bool $text = false)
    {
        parent::__construct([], $config);
        $this->rawDataParser = new class($config, $total) extends RawDataParser
        {
            private readonly float $until;

            public function __construct(Config $config, int $total)
            {
                parent::__construct([], $config);
                $this->until = microtime(true) + 10;
                $this->filterHelper = new class($total) extends FilterHelper
                {
                    /** Streams that were too large by themselves; each costs the time to find out. */
                    private int $failed = 0;

                    public function __construct(private int $left) {}

                    public function decodeFilter(string $filter, string $data, int $decodeMemoryLimit = 0): string
                    {
                        try {
                            $decoded = parent::decodeFilter($filter, $data, $decodeMemoryLimit);
                        } catch (Exception $e) {
                            throw ++$this->failed > 20 ? new Error('Too many unreadable streams.') : $e;
                        }
                        $this->left -= strlen($decoded);

                        // The library passes over an exception, but not over an error.
                        return $this->left < 0 ? throw new Error('The streams are too large.') : $decoded;
                    }
                };
            }

            /**
             * @param  array<array-key, mixed>|null  $headerDic
             * @return array<array-key, mixed>
             */
            protected function getRawObject(string $pdfData, int $offset = 0, ?array $headerDic = null, int $depth = 0): array
            {
                $object = microtime(true) > $this->until ? throw new Error('The file asks for too much work.') : parent::getRawObject($pdfData, $offset, $headerDic, $depth);
                // Any name can stand anywhere, and the library takes what comes behind it.
                $entries = $object[0] === '<<' && is_array($object[1]) ? array_values($object[1]) : [];
                $table = false;
                [$fields, $columns] = [[], 0];
                foreach ($entries as $i => $entry) {
                    $name = is_array($entry) && $entry[0] === '/' ? $entry[1] : null;
                    $next = $entries[$i + 1] ?? null;
                    $value = $name !== null && is_array($next) ? $next[1] : null;
                    $table = $table || ($name === 'Type' && $value === 'XRef');
                    $fields = [...$fields, ...($name === 'W' && is_array($value) ? $value : [])];
                    $columns = max($columns, $name === 'Columns' && is_numeric($value) ? (int) $value : 0);
                }
                // The library goes through a table of contents byte by byte, and as far as it says; eight are the largest number there is.
                if ($columns > 100_000 || ($table && array_any($fields, fn (mixed $w): bool => is_array($w) && is_numeric($w[1]) && (int) $w[1] > 8))) {
                    throw new Error('The file asks for too much work.');
                }

                return $object;
            }
        };
    }

    /**
     * The last fence: a file nobody thought of ends the process instead of keeping it for hours.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    public static function within(Closure $read): mixed
    {
        // Some hosts take the function away; a web server has a limit of its own.
        if (! function_exists('set_time_limit')) {
            return $read();
        }
        $before = (int) ini_get('max_execution_time');
        set_time_limit(self::SECONDS);
        try {
            return $read();
        } finally {
            set_time_limit($before);
        }
    }

    /**
     * Called when every object is read and none is started yet.
     *
     * @param  array<array-key, mixed>  $structure
     */
    protected function parseTrailer(array $structure, ?Document $document): mixed
    {
        // A part of the trailer comes without a document.
        if ($document !== null) {
            [$steps, $characters] = [0, 0];
            foreach ($this->objects as $object) {
                if ($object instanceof Font && $this->text) {
                    // A stream of its own, or a text in the font.
                    $map = self::entry($object, 'ToUnicode');
                    $map = $map instanceof ElementXRef ? $this->target($map) : $map;
                    $characters += $map instanceof PDFObject || $map instanceof Element ? self::characters($map->getContent()) : 0;
                } elseif ($object instanceof Font) {
                    // They can cost anything.
                    $object->setTable([]);
                }
                $steps += $object instanceof Pages ? $this->visits($object) : 0;
                if ($steps > self::MOST_STEPS || $characters > self::MOST_CHARACTERS) {
                    throw new Error('The file asks for too much work.');
                }
            }
        }

        return parent::parseTrailer($structure, $document);
    }

    private static function entry(PDFObject $object, string $name): mixed
    {
        $elements = $object->getHeader()?->getElements();

        return is_array($elements) ? $elements[$name] ?? null : null;
    }

    /** The document does not know its objects yet. */
    private function target(mixed $element): ?PDFObject
    {
        return $element instanceof ElementXRef ? $this->objects[$element->getId()] ?? null : null;
    }

    /** What the library writes down for the map of a font, one by one. */
    private static function characters(mixed $map): int
    {
        if (! is_string($map)) {
            return 0;
        }
        $count = intdiv(strlen($map), 16);
        preg_match_all('/beginbfrange(.*?)endbfrange/s', $map, $sections);
        foreach ($sections[1] as $section) {
            // As the library reads them, or the pairs would be others.
            preg_match_all('/<([0-9A-F]+)> *<([0-9A-F]+)> *(?:<[0-9A-F]+>|\[[\r\n<>0-9A-F ]+\])[ \r\n]+/i', $section, $ranges, PREG_SET_ORDER);
            foreach ($ranges as [, $from, $to]) {
                $count += max(hexdec($from), hexdec($to)) > self::LAST_CODE ? throw new Error('The file asks for too much work.') : (int) max(0, hexdec($to) - hexdec($from) + 1);
            }
        }

        return $count;
    }

    private function visits(Pages $node): int
    {
        $id = spl_object_id($node);
        if (array_key_exists($id, $this->visits)) {
            return $this->visits[$id] ?? throw new Error('The file asks for too much work: its pages hold themselves.');
        }
        $this->visits[$id] = null;
        $count = 1;
        $kids = self::entry($node, 'Kids');
        foreach ($kids instanceof ElementArray ? $kids->getRawContent() : [] as $kid) {
            $kid = $this->target($kid);
            $count = min(self::MOST_STEPS + 1, $count + ($kid instanceof Pages ? $this->visits($kid) : 1));
        }

        return $this->visits[$id] = $count > self::MOST_PAGES ? throw new Error('The file asks for too much work.') : $count;
    }
}
