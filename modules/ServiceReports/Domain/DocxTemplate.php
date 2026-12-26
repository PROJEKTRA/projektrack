<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\I18n\Strings;
use Closure;
use DOMAttr;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use ZipArchive;

/**
 * A DOCX file from outside with placeholders like ${number} (S-1850). It is looked at when it is uploaded, and again
 * each time it is filled: nothing in it may run, load something from elsewhere or tell the customer what was not meant
 * for them. The program writes the text of the document, its headers and footers; the rest stays as it is.
 */
final readonly class DocxTemplate
{
    private const string W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private const int PARTS = 500;

    private const int UNPACKED_BYTES = 20_000_000;

    /** All parts with text: their elements take many times this in memory. */
    private const int XML_BYTES = 4_000_000;

    /** Relations inside the file that bring another document or a program along. */
    private const string BRINGS = '#/(attachedTemplate|aFChunk|subDocument|oleObject|package|control|activeXControlBinary|vbaProject|frame|mailMergeSource|mailMergeHeaderSource|recipientData|externalLink)$#i';

    /** Fields that read a file, a database or another program when the document is opened. */
    private const string FIELDS = '/^\s*(DDE|DDEAUTO|INCLUDETEXT|INCLUDEPICTURE|INCLUDE|IMPORT|LINK|DATABASE|MACROBUTTON|RD)\b/im';

    /**
     * @param  array<string, DOMDocument>  $texts  the document, its headers and footers, by the name of the part
     * @param  string  $main  the name of the document itself
     */
    private function __construct(private string $bytes, private array $texts, private string $main) {}

    /** @throws ValidationException when the file is not one that may be used */
    public static function open(string $bytes, string $field = 'file'): self
    {
        $refuse = fn (string $why, string $what = '') => throw ValidationException::withMessages([$field => app(Strings::class)->get("service_reports:template.refused_{$why}", ['what' => $what])]);
        /** @var Closure(string, string=): never $refuse */
        $file = self::onDisk($bytes);
        $zip = new ZipArchive;
        $open = false;
        try {
            $open = $zip->open($file, ZipArchive::RDONLY) === true;
            if (! $open || $zip->numFiles > self::PARTS) {
                $refuse('file');
            }
            $names = [];
            [$size, $xml] = [0, 0];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $part = $zip->statIndex($i) ?: $refuse('file');
                $size += $part['size'];
                $xml += self::isXml($part['name']) ? $part['size'] : 0;
                // Two parts of one name: what is looked at here is not what is opened there.
                if (isset($names[strtolower($part['name'])]) || str_contains($part['name'], '..') || $size > self::UNPACKED_BYTES || $xml > self::XML_BYTES) {
                    $refuse('file');
                }
                $names[strtolower($part['name'])] = $part['name'];
            }
            foreach ($names as $name) {
                if (preg_match('#vbaProject|vbaData|/activeX/|/embeddings/|customUI|\.(bin|exe|dll|js|vbs|html?|mht|rtf)$#i', $name) === 1) {
                    $refuse('macros');
                }
                if (preg_match('#^word/comments#i', $name) === 1 && preg_match('/<w:comment\s/', (string) $zip->getFromName($name)) === 1) {
                    $refuse('comments');
                }
            }
            $texts = [];
            $main = '';
            foreach (array_filter($names, self::isXml(...)) as $name) {
                $dom = self::read((string) $zip->getFromName($name)) ?? $refuse('file');
                self::judge($name, $dom, $refuse);
                if ($name === '[Content_Types].xml') {
                    $main = self::main($dom);
                }
                if (preg_match('#^word/(document|header|footer)\w*\.xml$#', $name) === 1) {
                    $texts[$name] = $dom;
                }
            }
            if (! isset($texts[$main])) {
                $refuse('file');
            }

            return new self($bytes, $texts, $main);
        } finally {
            if ($open) {
                $zip->close();
            }
            @unlink($file);
        }
    }

    /** @return array<string, bool> each placeholder => whether it stands on a line of its own in the text itself, where tables can take its place */
    public function placeholders(): array
    {
        $found = [];
        foreach ($this->texts as $name => $dom) {
            foreach (self::paragraphs($dom) as $texts) {
                $line = self::line($texts);
                preg_match_all('/\$\{([^{}]*)\}/', $line, $all);
                foreach ($all[1] as $placeholder) {
                    $found[$placeholder] = ($found[$placeholder] ?? true) && $name === $this->main && trim($line) === "\${{$placeholder}}";
                }
            }
        }

        return $found;
    }

    /**
     * @param  array<string, string>  $values  placeholder => text
     * @param  array<string, string>  $blocks  placeholder => paragraphs and tables as XML; they take the place of its paragraph
     */
    public function fill(array $values, array $blocks, string $title): string
    {
        // Everything is looked for once, so a text of the report that looks like a placeholder stays a text.
        $marks = [];
        $parts = [];
        foreach ($this->texts as $name => $original) {
            $dom = clone $original;
            foreach (self::paragraphs($dom) as $texts) {
                preg_match_all('/\$\{([^{}]*)\}/', self::line($texts), $all, PREG_OFFSET_CAPTURE);
                $block = array_find(array_column($all[1], 0), fn (string $p): bool => isset($blocks[$p]));
                $paragraph = $texts[0]->parentNode;
                while ($paragraph !== null && $paragraph->localName !== 'p') {
                    $paragraph = $paragraph->parentNode;
                }
                if ($block !== null && $name === $this->main && $paragraph instanceof DOMElement) {
                    $mark = bin2hex(random_bytes(16));
                    $marks["<!--{$mark}-->"] = $blocks[$block];
                    // The end of a section can stand in the paragraph: page size and headers hang on it.
                    $section = (new DOMXPath($dom))->query('./*[local-name()="pPr"]/*[local-name()="sectPr"]', $paragraph);
                    $paragraph->parentNode?->insertBefore($dom->createComment($mark), $paragraph);
                    if ($section !== false && $section->length > 0) {
                        array_walk($texts, fn (DOMElement $t) => $t->textContent = '');
                    } else {
                        $paragraph->parentNode?->removeChild($paragraph);
                    }

                    continue;
                }
                foreach (array_reverse($all[0]) as [$placeholder, $at]) {
                    self::put($texts, $at, strlen($placeholder), $values[substr($placeholder, 2, -1)] ?? '');
                }
            }
            $parts[$name] = (string) $dom->saveXML();
        }
        $parts[$this->main] = strtr($parts[$this->main], $marks);

        $file = self::onDisk($this->bytes);
        $zip = new ZipArchive;
        try {
            $zip->open($file);
            // Who made the template is not for the customer.
            $about = self::read((string) $zip->getFromName('docProps/core.xml'));
            if ($about !== null) {
                foreach (['creator' => '', 'lastModifiedBy' => '', 'title' => $title, 'subject' => '', 'description' => '', 'keywords' => ''] as $tag => $value) {
                    foreach ($about->getElementsByTagNameNS('*', $tag) as $element) {
                        $element->textContent = $value;
                    }
                }
                $parts['docProps/core.xml'] = (string) $about->saveXML();
            }
            foreach ($parts as $name => $xml) {
                $zip->addFromString($name, $xml);
            }
            $zip->close();

            return (string) file_get_contents($file);
        } finally {
            @unlink($file);
        }
    }

    /** @param Closure(string, string=): never $refuse */
    private static function judge(string $name, DOMDocument $dom, Closure $refuse): void
    {
        $nodes = new DOMXPath($dom);
        if ($name === '[Content_Types].xml') {
            foreach ($nodes->query('//@ContentType') ?: [] as $type) {
                if (preg_match('/macroEnabled|vbaProject|activeX|oleObject/i', (string) $type->nodeValue) === 1) {
                    $refuse('macros');
                }
            }

            return;
        }
        if (str_ends_with($name, '.rels')) {
            foreach ($nodes->query('//*[local-name()="Relationship"]') ?: [] as $relation) {
                if (! $relation instanceof DOMElement) {
                    continue;
                }
                $link = str_ends_with($relation->getAttribute('Type'), '/hyperlink') && preg_match('#^(https?://|mailto:)#i', $relation->getAttribute('Target')) === 1;
                if (preg_match(self::BRINGS, $relation->getAttribute('Type')) === 1 || (strcasecmp($relation->getAttribute('TargetMode'), 'External') === 0 && ! $link)) {
                    $refuse('links', mb_substr($relation->getAttribute('Target'), 0, 100));
                }
            }

            return;
        }
        if (! str_starts_with($name, 'word/')) {
            return;
        }
        // A field can be cut into pieces: its text is put together again first.
        $fields = '';
        foreach ($nodes->query('//*[local-name()="instrText" or local-name()="delInstrText"] | //*[@*[local-name()="fldCharType"]="begin"] | //@*[local-name()="instr"]') ?: [] as $field) {
            $fields .= $field instanceof DOMAttr ? "\n{$field->value}\n" : ($field->localName === 'fldChar' ? "\n" : $field->nodeValue);
        }
        if (preg_match(self::FIELDS, $fields, $which) === 1) {
            $refuse('links', $which[1]);
        }
        if (($nodes->query('//*[local-name()="ins" or local-name()="del" or local-name()="moveFrom" or local-name()="moveTo"][@*[local-name()="author"]]')->length ?? 0) > 0) {
            $refuse('comments');
        }
    }

    private static function main(DOMDocument $types): string
    {
        foreach ((new DOMXPath($types))->query('//*[local-name()="Override"]') ?: [] as $part) {
            if ($part instanceof DOMElement && str_ends_with($part->getAttribute('ContentType'), 'wordprocessingml.document.main+xml')) {
                return ltrim($part->getAttribute('PartName'), '/');
            }
        }

        return '';
    }

    /** @return list<non-empty-list<DOMElement>> the texts of each paragraph, those of a text box apart */
    private static function paragraphs(DOMDocument $dom): array
    {
        $paragraphs = [];
        foreach ($dom->getElementsByTagNameNS(self::W, 't') as $text) {
            $paragraph = $text->parentNode;
            while ($paragraph !== null && $paragraph->localName !== 'p') {
                $paragraph = $paragraph->parentNode;
            }
            if ($paragraph !== null) {
                $paragraphs[spl_object_id($paragraph)] ??= ['of' => $paragraph, 'texts' => []];
                $paragraphs[spl_object_id($paragraph)]['texts'][] = $text;
            }
        }

        return array_column($paragraphs, 'texts');
    }

    /** @param list<DOMElement> $texts */
    private static function line(array $texts): string
    {
        return implode('', array_map(fn (DOMElement $t): string => $t->textContent, $texts));
    }

    /**
     * Put a text where a placeholder stood, in the look of its first letter; an editor likes to cut one into pieces.
     *
     * @param  list<DOMElement>  $texts
     */
    private static function put(array $texts, int $at, int $length, string $value): void
    {
        $start = 0;
        $end = $at + $length;
        foreach ($texts as $text) {
            $old = $text->textContent;
            [$from, $to] = [max(0, $at - $start), min(strlen($old), $end - $start)];
            if ($from < strlen($old) && $to > 0) {
                $text->textContent = substr($old, 0, $from).($at >= $start ? $value : '').substr($old, $to);
                $text->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
            }
            $start += strlen($old);
        }
    }

    private static function isXml(string $name): bool
    {
        return preg_match('/\.(xml|rels)$/i', $name) === 1;
    }

    /** Null when it is no XML, or one that explains its own words: that can grow without end. */
    private static function read(string $xml): ?DOMDocument
    {
        $dom = new DOMDocument;
        $before = libxml_use_internal_errors(true);
        try {
            return $xml !== '' && $dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT) && $dom->doctype === null ? $dom : null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($before);
        }
    }

    private static function onDisk(string $bytes): string
    {
        $folder = storage_path('framework/sheets');
        File::ensureDirectoryExists($folder, 0700);
        $file = (string) tempnam($folder, 'tpl');
        file_put_contents($file, $bytes);

        return $file;
    }
}
