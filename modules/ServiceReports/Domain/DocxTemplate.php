<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\I18n\Strings;
use App\Support\PlainXml;
use Closure;
use DOMAttr;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;
use ZipArchive;

/**
 * A DOCX file from outside with placeholders like ${number} (S-1850). It is looked at when it is uploaded, and again
 * each time it is filled: nothing in it may run, load something from elsewhere or tell the customer what was not meant
 * for them. Only parts, relations and fields that are known are taken. The program writes the text of the document, its
 * headers and footers, and leaves out what says something about the people who made it; the rest stays as it is.
 */
final readonly class DocxTemplate
{
    private const string W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private const int PARTS = 500;

    private const int UNPACKED_BYTES = 20_000_000;

    /** All parts with text: their elements take many times this in memory. */
    private const int XML_BYTES = 4_000_000;

    /** Of the text; an editor cuts it at every change of its look. */
    private const int PIECES = 20_000;

    /** Of all placeholders together: each is written on its own. */
    public const int MAX_PLACEHOLDERS = 200;

    /** Of all parts together; each picture, header and link is one. */
    private const int RELATIONS = 1_000;

    /** Of all parts together: each piece looks at what stands around it. */
    private const int FIELD_PIECES = 5_000;

    private const array IN_LINE = ['p', 'hyperlink', 'smartTag', 'customXml', 'fldSimple', 'dir', 'bdo', 'sdtContent'];

    private const array BLOCKS = ['body', 'tc', 'txbxContent', 'hdr', 'ftr', 'footnote', 'endnote', 'docPartBody', 'sdtContent', 'customXml'];

    /** Where each element of the text can stand; an office program may leave one out that stands elsewhere. */
    private const array INSIDE = [
        'r' => self::IN_LINE, 'hyperlink' => self::IN_LINE, 'smartTag' => self::IN_LINE, 'fldSimple' => self::IN_LINE, 'dir' => self::IN_LINE, 'bdo' => self::IN_LINE,
        'p' => self::BLOCKS, 'tbl' => self::BLOCKS, 'tr' => ['tbl', 'sdtContent', 'customXml'], 'tc' => ['tr', 'sdtContent', 'customXml'],
        'sdt' => [...self::IN_LINE, ...self::BLOCKS, 'tbl', 'tr'], 'customXml' => [...self::IN_LINE, ...self::BLOCKS, 'tbl', 'tr'], 'sdtContent' => ['sdt'],
        'drawing' => ['r'], 'pict' => ['r'], 'txbxContent' => [], 'body' => ['document'], 'footnote' => ['footnotes'], 'endnote' => ['endnotes'], 'docPartBody' => ['docPart'], 'docPart' => ['docParts'], 'docParts' => ['glossaryDocument'],
    ];

    private const array ROOTS = ['document', 'hdr', 'ftr', 'footnotes', 'endnotes', 'glossaryDocument'];

    private const string BRANCHES = 'http://schemas.openxmlformats.org/markup-compatibility/2006';

    /** Drawings and text boxes. */
    private const array DRAWN = [
        'http://schemas.openxmlformats.org/drawingml/2006/main', 'http://schemas.openxmlformats.org/drawingml/2006/picture', 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing',
        'http://schemas.microsoft.com/office/word/2010/wordprocessingShape', 'http://schemas.microsoft.com/office/word/2010/wordprocessingGroup', 'http://schemas.microsoft.com/office/word/2010/wordprocessingCanvas', 'http://schemas.microsoft.com/office/word/2010/wordprocessingDrawing',
        'urn:schemas-microsoft-com:vml', 'urn:schemas-microsoft-com:office:office', 'urn:schemas-microsoft-com:office:word',
    ];

    private const string KNOWN_PARTS = '~^(\[Content_Types\]\.xml|_rels/\.rels|docProps/(app|core|custom)\.xml|docProps/(?i:thumbnail\.(jpe?g|png|emf|wmf))|docMetadata/LabelInfo\.xml|customXml/(_rels/)?item(Props)?\d+\.xml(\.rels)?|word/(glossary/)?((_rels/)?[A-Za-z0-9]+\.xml(\.rels)?|theme/(_rels/)?theme\d+\.xml(\.rels)?|(media|fonts)/[\w-]+\.(?i:png|jpe?g|gif|bmp|tiff?|emf|wmf|odttf|ttf)))\z~';

    private const string KNOWN_TYPES = '~^application/(xml|vnd\.openxmlformats-package\.core-properties\+xml|vnd\.ms-word\.stylesWithEffects\+xml|vnd\.ms-office\.classificationlabels\+xml|vnd\.openxmlformats-officedocument\.((extended|custom)-properties|theme|themeOverride|customXmlProperties|wordprocessingml\.(document\.(main|glossary)|styles|settings|webSettings|fontTable|numbering|header|footer|footnotes|endnotes|comments\w*|people))\+xml)\z~';

    /** A switch of the text that is not switched off. */
    private const string ON = 'not(@*[local-name()="val" and (.="0" or .="false" or .="off")])';

    /** Relations by the last part of their type. */
    private const array KNOWN_RELATIONS = [
        'officeDocument', 'core-properties', 'styles', 'stylesWithEffects', 'settings', 'webSettings', 'fontTable', 'font', 'numbering', 'theme', 'themeOverride', 'header', 'footer', 'footnotes', 'endnotes', 'image', 'hyperlink',
        ...self::LEFT_OUT_RELATIONS,
    ];

    /** What the customer does not get: who made the template and with what, notes, and data a program keeps beside the text. */
    private const string LEFT_OUT = '~^(docProps/(app|custom|(?i:thumbnail))\.|docMetadata/|customXml/|word/(comments\w*|people)\.xml|word/_rels/(comments\w*|people)\.xml|word/glossary/)~i';

    /** The same by the type of the part: under another name it would stay. */
    private const string LEFT_OUT_TYPES = '~\.(document\.glossary|comments\w*|people|customXmlProperties|classificationlabels|(extended|custom)-properties)\+xml\z~';

    private const array LEFT_OUT_RELATIONS = ['extended-properties', 'custom-properties', 'thumbnail', 'customXml', 'customXmlProps', 'glossaryDocument', 'comments', 'commentsExtended', 'commentsIds', 'commentsExtensible', 'people', 'classificationlabels', self::BASE];

    /** What an office program finds by the kind of the relation alone. Every other relation counts only where its id is used. */
    private const array WITHOUT_ID = ['styles', 'stylesWithEffects', 'settings', 'webSettings', 'fontTable', 'numbering', 'theme', 'themeOverride', 'footnotes', 'endnotes'];

    /** The file a document was made from, on some computer: named only in the settings, and never given on, as a program loads macros from it. */
    private const string BASE = 'attachedTemplate';

    /** Fields that show something of the document itself, or the day. All others can read files, databases or programs. */
    private const array KNOWN_FIELDS = ['PAGE', 'NUMPAGES', 'SECTION', 'SECTIONPAGES', 'DATE', 'TIME', 'TOC', 'REF', 'PAGEREF', 'NOTEREF', 'STYLEREF', 'SEQ', 'TITLE', 'SYMBOL', 'FORMTEXT', 'FORMCHECKBOX', 'FORMDROPDOWN'];

    private const string ELSEWHERE = '~^\s*HYPERLINK\s+(\\\\l\s+)?"(?(1)[^"]*|(https?://|mailto:)[^"]*)"~i';

    /**
     * @param  array<string, DOMDocument>  $texts  the document, its headers and footers, by the name of the part
     * @param  string  $main  the name of the document itself
     * @param  array<string, array<string, true>>  $kept  the parts a filled file has, in small letters: those the document leads to; of a list of relations the ids that stay (S-1947)
     * @param  int  $unused  how many parts nothing in the document refers to; they are not given out
     * @param  array<string, DOMDocument>  $notes  the footnotes and endnotes, by the name of the part
     * @param  list<array{string, string}>  $unseen  what no page shows and is left out: why, and its words. A new template with it is refused
     */
    private function __construct(private string $bytes, private array $texts, private string $main, private array $kept, public int $unused, private array $notes, public array $unseen) {}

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
                // A folder is an entry of its own in some files.
                if (! str_ends_with($name, '/') && (preg_match(self::KNOWN_PARTS, $name) !== 1 || str_contains($name, '_rels/') !== str_ends_with($name, '.rels'))) {
                    $refuse('part', mb_substr($name, 0, 100));
                }
            }
            $doms = [];
            foreach (array_filter($names, self::isXml(...)) as $name) {
                $doms[$name] = self::read((string) $zip->getFromName($name)) ?? $refuse('file');
            }
            $types = self::types($doms['[Content_Types].xml'] ?? $refuse('file'), $names, $refuse);
            // Names of parts are the same whatever their letters.
            $outside = [];
            $relations = 0;
            foreach ($doms as $name => $dom) {
                if (str_ends_with($name, '.rels')) {
                    $relations += $dom->getElementsByTagNameNS('*', 'Relationship')->length;
                    if ($relations > self::RELATIONS) {
                        $refuse('file');
                    }
                    $of = self::owner($name);
                    $outside[strtolower($of)] = self::relations($dom, $of, $names, $refuse);
                }
            }
            if (array_sum(array_map(fn (DOMDocument $dom): int => array_sum(array_map(fn (string $piece): int => $dom->getElementsByTagNameNS('*', $piece)->length, ['fldChar', 'instrText', 'fldSimple'])), $doms)) > self::FIELD_PIECES) {
                $refuse('file');
            }
            foreach ($doms as $name => $dom) {
                if (str_starts_with($name, 'word/') && ! str_ends_with($name, '.rels')) {
                    self::judge($dom, $outside[strtolower($name)] ?? [], $refuse);
                }
            }
            // One document, and the one an office program opens.
            $main = (string) array_find_key($types, fn (string $type): bool => str_ends_with($type, '.document.main+xml'));
            $opened = [];
            foreach (self::all($doms['_rels/.rels'] ?? $refuse('file'), '//*[local-name()="Relationship"]') as $relation) {
                if (str_ends_with($relation->getAttribute('Type'), '/officeDocument')) {
                    $opened[] = ltrim($relation->getAttribute('Target'), '/');
                }
            }
            if ($opened !== [$main] || ! isset($doms[$main])) {
                $refuse('file');
            }
            $ids = [];
            foreach ($doms as $name => $dom) {
                $ids[strtolower($name)] = self::ids($dom);
            }
            $kept = self::kept($main, $doms, $names, $ids);
            $unused = count(array_filter(array_diff_key($types, array_flip(array_intersect_key($names, $kept))), fn (string $name): bool => ! str_ends_with($name, '.rels') && preg_match(self::LEFT_OUT, $name) !== 1, ARRAY_FILTER_USE_KEY));
            // Headers that are switched off go before the parts are chosen, so theirs go with them.
            $unseen = [];
            $off = self::switchedOff($doms[$main], self::part($main, 'settings', $doms, $names));
            if ($off !== []) {
                $ids[strtolower($main)] = self::ids($doms[$main]);
                [$before, $kept] = [$kept, self::kept($main, $doms, $names, $ids)];
                foreach (array_intersect_key($names, array_diff_key($before, $kept)) as $name) {
                    $words = preg_match('/\.(header|footer)\+xml$/', $types[$name] ?? '') === 1 ? self::words($doms[$name]) : '';
                    if ($words !== '') {
                        $unseen[] = ['header', mb_substr($words, 0, 40)];
                    }
                }
            }
            $texts = array_filter($doms, fn (string $name): bool => isset($kept[strtolower($name)]) && preg_match('/\.(document\.main|header|footer)\+xml$/', $types[$name] ?? '') === 1, ARRAY_FILTER_USE_KEY);
            // More pieces of text than any template has: each placeholder looks at those around it.
            if (array_sum(array_map(fn (DOMDocument $dom): int => $dom->getElementsByTagNameNS(self::W, 't')->length, $texts)) > self::PIECES) {
                $refuse('file');
            }
            // Tables of the program are written with this short name.
            if (array_any(self::all($doms[$main], '//*[local-name()="p"]'), fn (DOMElement $p): bool => $p->lookupNamespaceURI('w') !== self::W)) {
                $refuse('file');
            }
            // The sample does not show it either, so nobody would notice.
            foreach ($texts as $dom) {
                $outer = null;
                foreach (self::all($dom, '//*[local-name()="r"][*[local-name()="rPr"]/*[local-name()="vanish" or local-name()="specVanish"]['.self::ON.']] | //*[local-name()="tr"][*[local-name()="trPr"]/*[local-name()="hidden"]['.self::ON.']]') as $part) {
                    // Runs in one another: the outermost has the text of all, and each is looked through only once.
                    if ($outer !== null && $outer->contains($part)) {
                        continue;
                    }
                    $outer = $part;
                    $hidden = trim(implode('', array_map(fn (DOMElement $t): string => $t->textContent, self::all($dom, './/*[local-name()="t"]', $part))));
                    if ($hidden !== '') {
                        $refuse('hidden', mb_substr($hidden, 0, 40));
                    }
                }
            }

            $styles = self::hiding(self::part($main, 'styles', $doms, $names));
            $notes = array_filter($doms, fn (string $name): bool => isset($kept[strtolower($name)]) && in_array($doms[$name]->documentElement?->localName, ['footnotes', 'endnotes'], true), ARRAY_FILTER_USE_KEY);
            foreach ([...array_values($texts), ...array_values($notes)] as $dom) {
                $words = '';
                foreach (self::unseen($dom, $styles) as $text) {
                    $words .= $text->textContent;
                    $text->textContent = '';
                }
                if (trim($words) !== '') {
                    $unseen[] = ['hidden', mb_substr(trim($words), 0, 40)];
                }
            }

            return new self($bytes, $texts, $main, $kept, $unused, $notes, $unseen);
        } finally {
            if ($open) {
                $zip->close();
            }
            @unlink($file);
        }
    }

    /** @return array<string, array{times: int, alone: bool, shown: bool}> each placeholder: how often it stands somewhere, whether always on a line of its own in the text itself, where tables can take its place, and whether it can be seen there */
    public function placeholders(): array
    {
        $found = [];
        $count = 0;
        foreach ($this->texts as $name => $dom) {
            foreach (self::paragraphs($dom) as $texts) {
                $line = self::line($texts);
                if (preg_match_all('/\$\{([^{}]*)\}/', $line, $all) === 0) {
                    continue;
                }
                // Beyond the most a template can have it is refused anyway, so nobody has to look around each one.
                $count += count($all[1]);
                $shown = $name === $this->main && $count <= self::MAX_PLACEHOLDERS && self::shown($texts);
                foreach ($all[1] as $placeholder) {
                    $before = $found[$placeholder] ?? ['times' => 0, 'alone' => true, 'shown' => false];
                    $found[$placeholder] = [
                        'times' => $before['times'] + 1,
                        'alone' => $before['alone'] && $name === $this->main && trim($line) === "\${{$placeholder}}",
                        'shown' => $before['shown'] || $shown,
                    ];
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
            // A field bound to data beside the text shows those data and not what is written here.
            foreach (self::all($dom, '//*[local-name()="dataBinding"]') as $binding) {
                $binding->parentNode?->removeChild($binding);
            }
            self::clean($dom);
            foreach (self::paragraphs($dom) as $texts) {
                preg_match_all('/\$\{([^{}]*)\}/', self::line($texts), $all, PREG_OFFSET_CAPTURE);
                $block = array_find(array_column($all[1], 0), fn (string $p): bool => isset($blocks[$p]));
                $paragraph = $texts[0]->parentNode;
                while ($paragraph !== null && $paragraph->localName !== 'p') {
                    $paragraph = $paragraph->parentNode;
                }
                if ($block !== null && $name === $this->main && $paragraph instanceof DOMElement) {
                    $mark = bin2hex(random_bytes(16));
                    $marks["<!--{$mark}-->"] = self::allowed($blocks[$block]);
                    // The end of a section can stand in the paragraph (page size and headers hang on it), a picture or a text box, and a cell has to end with a paragraph.
                    $keep = ! $paragraph->parentNode instanceof DOMElement || $paragraph->parentNode->localName !== 'body' || self::all($dom, './*[local-name()="pPr"]/*[local-name()="sectPr"] | .//*[local-name()="drawing" or local-name()="pict" or local-name()="AlternateContent"]', $paragraph) !== [];
                    $paragraph->parentNode?->insertBefore($dom->createComment($mark), $paragraph);
                    if ($keep) {
                        array_walk($texts, fn (DOMElement $t) => $t->textContent = '');
                    } else {
                        $paragraph->parentNode->removeChild($paragraph);
                    }

                    continue;
                }
                foreach (array_reverse($all[0]) as [$placeholder, $at]) {
                    self::put($texts, $at, strlen($placeholder), self::allowed($values[substr($placeholder, 2, -1)] ?? ''));
                }
            }
            $parts[$name] = (string) $dom->saveXML();
        }
        $parts[$this->main] = strtr($parts[$this->main], $marks);
        foreach ($this->notes as $name => $original) {
            $dom = clone $original;
            self::clean($dom);
            $parts[$name] = (string) $dom->saveXML();
        }

        $file = self::onDisk($this->bytes);
        $new = self::onDisk('');
        $zip = new ZipArchive;
        // Written anew: a file can hold more beside its parts, for example a comment or a folder with a name.
        $filled = new ZipArchive;
        try {
            $zip->open($file, ZipArchive::RDONLY);
            $filled->open($new, ZipArchive::OVERWRITE);
            // Who made the template is not for the customer.
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (! isset($this->kept[strtolower($name)])) {
                    continue;
                }
                if ($name === 'docProps/core.xml') {
                    $parts[$name] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>'.htmlspecialchars(self::allowed($title), ENT_XML1).'</dc:title></cp:coreProperties>';
                } elseif ($name === '[Content_Types].xml' || str_ends_with($name, '.rels')) {
                    $dom = self::read((string) $zip->getFromIndex($i)) ?? throw new LogicException("The template has no {$name} any more.");
                    foreach (self::all($dom, '//*[local-name()="Override"]') as $entry) {
                        if (! isset($this->kept[strtolower(ltrim($entry->getAttribute('PartName'), '/'))])) {
                            $entry->parentNode?->removeChild($entry);
                        }
                    }
                    foreach (self::all($dom, '//*[local-name()="Relationship"]') as $entry) {
                        $stays = $name === '_rels/.rels'
                            ? ! in_array(basename($entry->getAttribute('Type')), self::LEFT_OUT_RELATIONS, true) && isset($this->kept[self::target('', $entry->getAttribute('Target'))])
                            : isset($this->kept[strtolower($name)][$entry->getAttribute('Id')]);
                        if (! $stays) {
                            $entry->parentNode?->removeChild($entry);
                        }
                    }
                    $parts[$name] = (string) $dom->saveXML();
                } elseif (! isset($parts[$name]) && self::isXml($name) && preg_match('/docVars|attachedTemplate|permStart|docPr|cNvPr|imagedata|textbox/', $xml = (string) $zip->getFromIndex($i)) === 1) {
                    $dom = self::read($xml) ?? throw new LogicException("The template has no {$name} any more.");
                    self::clean($dom);
                    $parts[$name] = (string) $dom->saveXML();
                }
                $filled->addFromString($name, $parts[$name] ?? (string) $zip->getFromIndex($i));
            }
            $zip->close();
            if (! $filled->close()) {
                throw new RuntimeException('The filled template could not be written.');
            }

            return (string) file_get_contents($new);
        } finally {
            @unlink($file);
            @unlink($new);
        }
    }

    /**
     * What a filled file has: all that the relations lead to from the document, however far, with these relations, and
     * what every file needs. What is left out leads nowhere, and neither does a relation whose id nobody uses.
     *
     * @param  array<string, DOMDocument>  $doms
     * @param  array<array-key, string>  $names  all parts, by their name in small letters
     * @param  array<string, array<string, true>>  $ids  the ids each part uses, by its name in small letters
     * @return array<string, array<string, true>> in small letters; of a list of relations the ids that stay
     */
    private static function kept(string $main, array $doms, array $names, array $ids): array
    {
        $of = [];
        foreach ($doms as $name => $dom) {
            if (str_ends_with($name, '.rels')) {
                $of[strtolower(self::owner($name))] = [strtolower($name), $dom];
            }
        }
        $kept = ['[content_types].xml' => [], '_rels/.rels' => [], 'docprops/core.xml' => []];
        $next = [strtolower($main)];
        while (($part = array_pop($next)) !== null) {
            if (isset($kept[$part]) || ! isset($names[$part]) || preg_match(self::LEFT_OUT, $part) === 1) {
                continue;
            }
            $kept[$part] = [];
            if (isset($of[$part])) {
                [$relations, $dom] = $of[$part];
                $kept[$relations] = [];
                foreach (self::all($dom, '//*[local-name()="Relationship"]') as $relation) {
                    $kind = basename($relation->getAttribute('Type'));
                    if (in_array($kind, self::LEFT_OUT_RELATIONS, true) || (! in_array($kind, self::WITHOUT_ID, true) && ! isset($ids[$part][$relation->getAttribute('Id')]))) {
                        continue;
                    }
                    $kept[$relations][$relation->getAttribute('Id')] = true;
                    // A link to a page or to a place in the document itself leads to no part.
                    if (! self::outside($relation) && ! str_starts_with($relation->getAttribute('Target'), '#')) {
                        $next[] = self::target($part, $relation->getAttribute('Target'));
                    }
                }
            }
        }

        return $kept;
    }

    /** @return array<string, true> the ids of relations a part uses */
    private static function ids(DOMDocument $dom): array
    {
        return array_fill_keys(array_map(fn (DOMAttr $id): string => $id->value, self::attributes($dom, '//@*[local-name()="relid" or contains(namespace-uri(), "relationships")]')), true);
    }

    /**
     * The part of a kind the document has one of.
     *
     * @param  array<string, DOMDocument>  $doms
     * @param  array<array-key, string>  $names
     */
    private static function part(string $main, string $kind, array $doms, array $names): ?DOMDocument
    {
        foreach ($doms as $name => $dom) {
            if (str_ends_with($name, '.rels') && strcasecmp(self::owner($name), $main) === 0) {
                foreach (self::all($dom, '//*[local-name()="Relationship"]') as $relation) {
                    if (basename($relation->getAttribute('Type')) === $kind) {
                        return $doms[$names[self::target($main, $relation->getAttribute('Target'))] ?? ''] ?? null;
                    }
                }
            }
        }

        return null;
    }

    private static function words(DOMDocument $dom): string
    {
        return trim(implode('', array_map(fn (DOMElement $t): string => $t->textContent, self::all($dom, '//*[local-name()="t"]'))));
    }

    /**
     * Takes the headers and footers out of the sections that no page shows: those of the first page where it is none of
     * its own, those of even pages where all are alike. A section without one takes over that of the section before.
     *
     * @return list<DOMElement>
     */
    private static function switchedOff(DOMDocument $dom, ?DOMDocument $settings): array
    {
        $even = $settings !== null && self::all($settings, '//*[local-name()="evenAndOddHeaders"]['.self::ON.']') !== [];
        [$all, $shown, $now] = [[], [], []];
        foreach (self::all($dom, '//*[local-name()="sectPr"]') as $section) {
            $first = self::all($dom, './*[local-name()="titlePg"]['.self::ON.']', $section) !== [];
            foreach (self::all($dom, './*[local-name()="headerReference" or local-name()="footerReference"]', $section) as $reference) {
                $type = $reference->getAttributeNS(self::W, 'type');
                $now[$reference->localName.$type] = [$type, $reference];
                $all[spl_object_id($reference)] = $reference;
            }
            foreach ($now as [$type, $reference]) {
                if (match ($type) {
                    'first' => $first,
                    'even' => $even,
                    default => true,
                }) {
                    $shown[spl_object_id($reference)] = true;
                }
            }
        }
        $off = array_values(array_diff_key($all, $shown));
        foreach ($off as $reference) {
            $reference->parentNode?->removeChild($reference);
        }

        return $off;
    }

    /** Whether a look hides the text, as its own properties say; null when they say nothing. */
    private static function hides(?DOMElement $look): ?bool
    {
        $says = null;
        foreach ($look === null ? [] : $look->childNodes as $property) {
            if ($property instanceof DOMElement && in_array($property->localName, ['vanish', 'specVanish'], true)) {
                $says = $says === true || ! in_array($property->getAttributeNS(self::W, 'val'), ['0', 'false', 'off'], true);
            }
        }

        return $says;
    }

    private static function child(?DOMElement $of, string ...$path): ?DOMElement
    {
        foreach ($path as $name) {
            $of = array_find($of === null ? [] : iterator_to_array($of->childNodes), fn (DOMNode $node): bool => $node instanceof DOMElement && $node->localName === $name);
        }

        return $of instanceof DOMElement ? $of : null;
    }

    /**
     * The styles that hide their text, by their id; under "" and the kind the one that counts where none is named.
     *
     * @return array<string, true>
     */
    private static function hiding(?DOMDocument $styles): array
    {
        [$own, $over, $usual] = [[], [], []];
        foreach ($styles === null ? [] : self::all($styles, '//*[local-name()="style"]') as $style) {
            $id = $style->getAttributeNS(self::W, 'styleId');
            $own[$id] = self::hides(self::child($style, 'rPr'));
            $over[$id] = self::child($style, 'basedOn')?->getAttributeNS(self::W, 'val') ?? '';
            if (in_array($style->getAttributeNS(self::W, 'default'), ['1', 'true', 'on'], true)) {
                $usual[' '.$style->getAttributeNS(self::W, 'type')] = $id;
            }
        }
        $hiding = [];
        foreach (array_keys($own) as $id) {
            // What a style does not say, the one it is made from does; a circle ends.
            for ($at = (string) $id, $seen = []; isset($over[$at]) && ! isset($seen[$at]); $at = $over[$at]) {
                $seen[$at] = true;
                if ($own[$at] !== null) {
                    $hiding += $own[$at] ? [(string) $id => true] : [];

                    break;
                }
            }
        }
        foreach ($usual as $kind => $id) {
            $hiding += isset($hiding[$id]) ? [$kind => true] : [];
        }
        if ($styles !== null && self::hides(self::child($styles->documentElement, 'docDefaults', 'rPrDefault', 'rPr')) === true) {
            $hiding[' '] = true;
        }

        return $hiding;
    }

    /**
     * The texts no page shows, by their own look, their row or a style.
     *
     * @param  array<string, true>  $styles  those that hide
     * @return list<DOMElement>
     */
    private static function unseen(DOMDocument $dom, array $styles): array
    {
        $unseen = [];
        /** @var array<int, array{DOMElement, bool}> $known what was found for each run and row; the element is kept, so its number stays its own */
        $known = [];
        foreach ($dom->getElementsByTagNameNS(self::W, 't') as $text) {
            for ($at = $text->parentElement; $at !== null; $at = $at->parentElement) {
                if ($at->localName !== 'r' && $at->localName !== 'tr') {
                    continue;
                }
                $known[spl_object_id($at)] ??= [$at, $at->localName === 'r' ? self::hiddenRun($at, $styles) : self::child($at, 'trPr', 'hidden') !== null && ! in_array(self::child($at, 'trPr', 'hidden')->getAttributeNS(self::W, 'val'), ['0', 'false', 'off'], true)];
                if ($known[spl_object_id($at)][1]) {
                    $unseen[] = $text;

                    break;
                }
            }
        }

        return $unseen;
    }

    /** @param array<string, true> $styles */
    private static function hiddenRun(DOMElement $run, array $styles): bool
    {
        $own = self::hides(self::child($run, 'rPr'));
        if ($own !== null || $styles === []) {
            return $own === true;
        }
        if (isset($styles[' '])) {
            return true;
        }
        $around = ['p' => null, 'tbl' => null];
        for ($at = $run->parentElement; $at !== null && $around['tbl'] === null; $at = $at->parentElement) {
            if (in_array($at->localName, ['p', 'tbl'], true)) {
                $around[$at->localName] ??= $at;
            }
        }
        $names = [
            self::child($run, 'rPr', 'rStyle')?->getAttributeNS(self::W, 'val'),
            self::child($around['p'], 'pPr', 'pStyle')?->getAttributeNS(self::W, 'val') ?? ' paragraph',
            $around['tbl'] === null ? null : self::child($around['tbl'], 'tblPr', 'tblStyle')?->getAttributeNS(self::W, 'val') ?? ' table',
        ];

        // Two styles that both hide switch one another off (ECMA-376, 17.7.3).
        return count(array_filter($names, fn (?string $name): bool => $name !== null && isset($styles[$name]))) % 2 === 1;
    }

    /** The part a list of relations belongs to; none for the file as a whole. */
    private static function owner(string $relations): string
    {
        return str_replace('_rels/', '', substr($relations, 0, -5));
    }

    private static function outside(DOMElement $relation): bool
    {
        return strcasecmp(trim($relation->getAttribute('TargetMode')), 'External') === 0;
    }

    /** Values a program keeps, who may change what in the template, and where a picture came from, are not for the customer. */
    private static function clean(DOMDocument $dom): void
    {
        foreach (self::all($dom, '//*[local-name()="docVars" or local-name()="'.self::BASE.'" or local-name()="permStart" or local-name()="permEnd"]') as $mark) {
            $mark->parentNode?->removeChild($mark);
        }
        foreach (self::attributes($dom, '//@*[local-name()="descr" or local-name()="title" or local-name()="alt" or (local-name()="name" and (local-name(..)="docPr" or local-name(..)="cNvPr"))][contains(., "\\") or starts-with(., "/") or contains(., "file:") or substring(., 2, 1)=":"]') as $place) {
            $place->value = '';
        }
    }

    /**
     * The type of each part. One that is named twice or in another way than it is, or that nobody knows, is refused.
     *
     * @param  array<array-key, string>  $names
     * @param  Closure(string, string=): never  $refuse
     * @return array<string, string>
     */
    private static function types(DOMDocument $dom, array $names, Closure $refuse): array
    {
        [$types, $endings] = [[], []];
        foreach (self::all($dom, '//*[local-name()="Override" or local-name()="Default"]') as $entry) {
            $override = $entry->localName === 'Override';
            $of = strtolower($override ? ltrim($entry->getAttribute('PartName'), '/') : $entry->getAttribute('Extension'));
            if (array_key_exists($of, $override ? $types : $endings)) {
                $refuse('file');
            }
            if (preg_match('/macroEnabled|vbaProject|activeX|oleObject/i', $entry->getAttribute('ContentType')) === 1) {
                $refuse('macros');
            }
            $override ? $types[$of] = $entry->getAttribute('ContentType') : $endings[$of] = $entry->getAttribute('ContentType');
        }
        $found = [];
        foreach ($names as $name) {
            $type = $types[strtolower($name)] ?? $endings[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? '';
            if ($name === '[Content_Types].xml' || str_ends_with($name, '/')) {
                continue;
            }
            $known = match (true) {
                str_ends_with($name, '.rels') => $type === 'application/vnd.openxmlformats-package.relationships+xml',
                str_ends_with($name, '.xml') => preg_match(self::KNOWN_TYPES, $type) === 1,
                default => preg_match('~^(image/[\w.+-]+|application/(x-fontdata|x-font-ttf|vnd\.openxmlformats-officedocument\.obfuscatedFont))\z~', $type) === 1,
            };
            if (! $known || (preg_match(self::LEFT_OUT_TYPES, $type) === 1 && preg_match(self::LEFT_OUT, $name) !== 1)
                // Who made it stands in one place only, which is written anew.
                || (str_ends_with($type, '.core-properties+xml') && $name !== 'docProps/core.xml')) {
                $refuse('part', mb_substr($name, 0, 100));
            }
            $found[$name] = $type;
        }
        if (count(array_filter($found, fn (string $type): bool => str_ends_with($type, '.document.main+xml'))) !== 1) {
            $refuse('file');
        }

        return $found;
    }

    /**
     * @param  string  $of  the part these relations belong to
     * @param  array<array-key, string>  $names  all parts, by their name in small letters
     * @param  Closure(string, string=): never  $refuse
     * @return array<string, true> the ids of links to pages outside
     */
    private static function relations(DOMDocument $dom, string $of, array $names, Closure $refuse): array
    {
        $outside = [];
        foreach (self::all($dom, '//*[local-name()="Relationship"]') as $relation) {
            $kind = basename($relation->getAttribute('Type'));
            $external = self::outside($relation);
            if (! in_array($kind, self::KNOWN_RELATIONS, true) || ($external && ! ($kind === self::BASE && $of === 'word/settings.xml') && ($kind !== 'hyperlink' || preg_match('#^(https?://|mailto:)#i', $relation->getAttribute('Target')) !== 1))) {
                $refuse('links', mb_substr($relation->getAttribute('Target'), 0, 100));
            }
            // What is written anew or left out is known by its name: under another one, of the general type, it would stay.
            $part = self::target($of, $relation->getAttribute('Target'));
            if (! $external && (($kind === 'core-properties' && $part !== 'docprops/core.xml') || (in_array($kind, self::LEFT_OUT_RELATIONS, true) && preg_match(self::LEFT_OUT, $part) !== 1))) {
                $refuse('part', mb_substr($relation->getAttribute('Target'), 0, 100));
            }
            if ($external) {
                $outside[$relation->getAttribute('Id')] = true;
            } elseif (($kind !== 'hyperlink' || ! str_starts_with($relation->getAttribute('Target'), '#')) && ! isset($names[self::target($of, $relation->getAttribute('Target'))])) {
                // What is not in the file would have to come from somewhere else.
                $refuse('links', mb_substr($relation->getAttribute('Target'), 0, 100));
            }
        }

        return $outside;
    }

    /** The part a relation leads to, in small letters. */
    private static function target(string $of, string $target): string
    {
        $path = str_starts_with($target, '/') ? [] : array_slice(explode('/', $of), 0, -1);
        foreach (explode('/', str_starts_with($target, '/') ? substr($target, 1) : $target) as $step) {
            if ($step === '..') {
                array_pop($path);
            } elseif ($step !== '.') {
                $path[] = $step;
            }
        }

        return strtolower(implode('/', $path));
    }

    /**
     * @param  array<string, true>  $outside  the ids of links to pages outside
     * @param  Closure(string, string=): never  $refuse
     */
    private static function judge(DOMDocument $dom, array $outside, Closure $refuse): void
    {
        self::fields($dom, $refuse);
        if (self::all($dom, '//*[local-name()="mailMerge"]') !== []) {
            $refuse('links', 'mailMerge');
        }
        // A picture may only come from the file, also when it hides behind a link somebody could press.
        foreach (self::attributes($dom, '//@*[local-name()="src" or local-name()="href" or local-name()="althref" or local-name()="relid" or (contains(namespace-uri(), "relationships"))]') as $attribute) {
            $link = in_array($attribute->ownerElement?->localName, ['hyperlink', 'hlinkClick', 'hlinkHover', 'hlinkMouseOver', self::BASE], true);
            if (in_array($attribute->localName, ['src', 'href', 'althref', 'link'], true) || (! $link && isset($outside[$attribute->value]))) {
                $refuse('links', mb_substr($attribute->value, 0, 100));
            }
        }
        if (self::attributes($dom, '//@*[local-name()="author"]') !== [] || self::all($dom, '//*[local-name()="comment"]') !== []) {
            $refuse('comments');
        }
    }

    /**
     * Fields can be cut into pieces and stand in one another. Only one whose own words say what it is is taken.
     *
     * @param  Closure(string, string=): never  $refuse
     */
    private static function fields(DOMDocument $dom, Closure $refuse): void
    {
        $check = function (string $field) use ($refuse): void {
            $word = strtoupper(preg_match('/^\s*(\w+)/', $field, $first) === 1 ? $first[1] : '');
            if (! in_array($word, self::KNOWN_FIELDS, true) && preg_match(self::ELSEWHERE, $field) !== 1) {
                $refuse('links', mb_substr(trim($field), 0, 40));
            }
        };
        /** @var list<string|null> $open the words of each field that has begun; null once its result follows */
        $open = [];
        /** @var list<DOMNode|null> $where the drawing or branch each of them began in; null in the text itself */
        $where = [];
        /** @var list<DOMNode|null> $begun what the run of each beginning stands in */
        $begun = [];
        foreach (self::all($dom, '//*[local-name()="fldChar" or local-name()="instrText" or local-name()="delInstrText" or local-name()="fldSimple"] | //*[local-name()="r"]/*[local-name()!="rPr" and local-name()!="lastRenderedPageBreak"] | //*[local-name()="t" or local-name()="delText"]') as $node) {
            $last = array_key_last($open);
            if (! in_array($node->localName, ['fldChar', 'instrText', 'delInstrText', 'fldSimple'], true)) {
                // Text among the words of a field is one of its words to some programs.
                if ($last !== null && $open[$last] !== null) {
                    $refuse('links', mb_substr(trim($open[$last].$node->textContent) ?: (string) $node->localName, 0, 40));
                }

                continue;
            }
            if ($node->localName === 'delInstrText') {
                $refuse('comments');
            }
            // Every piece where an office program looks for it, and all of one field in the same place: it leaves out what it does not know and reads one of two branches.
            $around = self::around($node);
            if ($node->namespaceURI !== self::W || $around === false || ($node->localName !== 'fldSimple' && $node->parentElement?->localName !== 'r') || ($node->localName === 'instrText' && $node->firstElementChild !== null) || ($last !== null && $node->localName !== 'fldSimple' && $node->getAttributeNS(self::W, 'fldCharType') !== 'begin' && ($where[$last] !== $around || ($open[$last] !== null && $begun[$last] !== $node->parentElement->parentNode)))) {
                $refuse('links', mb_substr(trim($last !== null && ($open[$last] ?? '') !== '' ? $open[$last] : $node->textContent), 0, 40));
            }
            if ($node->localName === 'fldSimple' || $node->localName === 'fldChar') {
                $does = $node->localName === 'fldSimple' ? 'simple' : $node->getAttributeNS(self::W, 'fldCharType');
                // A field that stands among the words of another one decides what that one does.
                if (in_array($does, ['simple', 'begin'], true) && $last !== null && $open[$last] !== null) {
                    $refuse('links', mb_substr(trim($open[$last]), 0, 40));
                }
                if ($does === 'simple') {
                    $check($node->getAttributeNS(self::W, 'instr'));
                } elseif ($does === 'begin') {
                    $open[] = '';
                    $where[] = $around;
                    $begun[] = $node->parentElement?->parentNode;
                } elseif ($last !== null && in_array($does, ['separate', 'end'], true)) {
                    if ($open[$last] !== null) {
                        $check($open[$last]);
                    }
                    $open[$last] = null;
                    if ($does === 'end') {
                        array_pop($open);
                        array_pop($where);
                        array_pop($begun);
                    }
                } else {
                    $refuse('file');
                }
            } elseif ($last === null || $open[$last] === null) {
                $check($node->textContent);
            } else {
                $open[$last] .= $node->textContent;
            }
        }
        if ($open !== []) {
            $refuse('file');
        }
    }

    /** The nearest element around that is none of the text, like a drawing or a branch; null when there is none, false when a run does not stand there. */
    private static function around(DOMElement $node): DOMNode|false|null
    {
        $first = null;
        for ($at = $node->localName === 'fldSimple' ? $node : $node->parentElement; $at !== null; $at = $at->parentElement) {
            if (! self::stands($at)) {
                return false;
            }
            $first ??= $at->namespaceURI === self::W ? null : $at;
        }

        return $first;
    }

    /** Whether an office program expects an element where it is. */
    private static function stands(DOMElement $at): bool
    {
        $over = $at->parentElement;
        if ($at->namespaceURI !== self::W) {
            return $at->namespaceURI === self::BRANCHES ? $over !== null : in_array($at->namespaceURI, self::DRAWN, true) && $over !== null && ($over->namespaceURI !== self::W || in_array($over->localName, ['r', 'drawing', 'pict'], true));
        }
        if ($over === null) {
            return in_array($at->localName, self::ROOTS, true);
        }

        return match ($over->namespaceURI) {
            self::W => in_array($over->localName, self::INSIDE[$at->localName] ?? [], true),
            self::BRANCHES => isset(self::INSIDE[$at->localName]),
            default => $at->localName === 'txbxContent',
        };
    }

    /**
     * Whether every piece of a paragraph can be seen, as far as the text itself says. White letters or a tiny font can
     * hide it as well; the sample shows that.
     *
     * @param  non-empty-list<DOMElement>  $texts
     */
    private static function shown(array $texts): bool
    {
        // Pieces of one run have the same look: asked once for each run, and once for what stands around the runs.
        $runs = [];
        $around = null;
        foreach ($texts as $text) {
            $run = $text->parentElement;
            if ($run === null || isset($runs[spl_object_id($run)])) {
                continue;
            }
            $runs[spl_object_id($run)] = $run;
            if (self::all($run->ownerDocument ?? new DOMDocument, './*[local-name()="rPr"]/*[local-name()="vanish" or local-name()="specVanish" or local-name()="webHidden"]['.self::ON.']', $run) !== []) {
                return false;
            }
            // Runs beside one another have the same around them.
            if ($run->localName !== 'r' || ! self::stands($run) || ($run->parentElement !== $around && ! self::seen($run->parentElement))) {
                return false;
            }
            $around = $run->parentElement;
        }

        return true;
    }

    /** Whether an office program shows what stands in an element: all around it is known, and it is no second branch and none for a program nobody has. */
    private static function seen(?DOMElement $at): bool
    {
        for (; $at !== null; $at = $at->parentElement) {
            $needs = $at->namespaceURI === self::BRANCHES && $at->localName === 'Choice' ? array_filter(explode(' ', $at->getAttribute('Requires'))) : [];
            if (! self::stands($at) || ($at->namespaceURI === self::BRANCHES && $at->localName === 'Fallback') || array_any($needs, fn (string $prefix): bool => ! in_array($at->lookupNamespaceURI($prefix), self::DRAWN, true))) {
                return false;
            }
        }

        return true;
    }

    /** @return list<DOMElement> */
    private static function all(DOMDocument $dom, string $query, ?DOMElement $from = null): array
    {
        return array_values(array_filter(iterator_to_array((new DOMXPath($dom))->query($query, $from) ?: []), fn (mixed $node): bool => $node instanceof DOMElement));
    }

    /** @return list<DOMAttr> */
    private static function attributes(DOMDocument $dom, string $query): array
    {
        return array_values(array_filter(iterator_to_array((new DOMXPath($dom))->query($query) ?: []), fn (mixed $node): bool => $node instanceof DOMAttr));
    }

    /** Without the characters XML knows no way to write: a part with one of them cannot be opened. */
    public static function allowed(string $text): string
    {
        return (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);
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

    /** Null when it is no plain XML from its beginning to its end. */
    private static function read(string $xml): ?DOMDocument
    {
        $dom = new DOMDocument;
        $before = libxml_use_internal_errors(true);
        try {
            return PlainXml::is($xml) && $dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT) && $dom->doctype === null ? $dom : null;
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
