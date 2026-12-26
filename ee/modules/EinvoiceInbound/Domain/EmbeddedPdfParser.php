<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Domain;

use Error;
use Exception;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Document;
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
 * characters, a tree of pages for the same branch again and again.
 */
final class EmbeddedPdfParser extends Parser
{
    /** Characters of all fonts and visits of all pages together; a page or a whole script have far fewer. */
    private const int MOST_STEPS = 500_000;

    /** @var array<int, int|null> visits below a node of the page tree; null while it is on the way */
    private array $visits = [];

    public function __construct(Config $config, int $total)
    {
        parent::__construct([], $config);
        $this->rawDataParser = new class($config, $total) extends RawDataParser
        {
            public function __construct(Config $config, int $total)
            {
                parent::__construct([], $config);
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
        };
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
            [$steps, $maps] = [0, []];
            foreach ($this->objects as $object) {
                $map = $object instanceof Font ? $this->target(self::entry($object, 'ToUnicode')) : null;
                $steps += ($map === null ? 0 : $maps[spl_object_id($map)] ??= self::characters((string) $map->getContent())) + ($object instanceof Pages ? $this->visits($object) : 0);
                if ($steps > self::MOST_STEPS) {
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
    private static function characters(string $map): int
    {
        $count = intdiv(strlen($map), 16);
        preg_match_all('/beginbfrange(.*?)endbfrange/s', $map, $sections);
        foreach ($sections[1] as $section) {
            preg_match_all('/<([0-9A-F]+)> *<([0-9A-F]+)> *</i', $section, $ranges, PREG_SET_ORDER);
            foreach ($ranges as [, $from, $to]) {
                $count += (int) min(self::MOST_STEPS, max(0, hexdec($to) - hexdec($from) + 1));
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

        return $this->visits[$id] = $count;
    }
}
