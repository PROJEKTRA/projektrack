<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Contracts;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;

/**
 * The words of an HTML mail as plain text. Nothing is loaded and nothing of the HTML is kept: scripts, styles and
 * what the mail hides from its reader are left out, quoted parts get a ">" as in a plain mail.
 */
final class MailHtml
{
    private const array LEFT_OUT = ['head', 'script', 'style', 'template', 'svg', 'math', 'iframe', 'object', 'noscript', 'select', 'textarea'];

    private const array BLOCKS = ['p', 'div', 'table', 'tr', 'ul', 'ol', 'li', 'blockquote', 'pre', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'section', 'article', 'header', 'footer', 'dl', 'dt', 'dd', 'form', 'fieldset', 'address', 'center'];

    /** Beyond these the parser takes minutes: its time grows with the square of the depth and of the attributes of one tag. */
    private const int MAX_TAGS = 10_000;

    private const int MAX_ATTRIBUTES = 3_000;

    private string $text = '';

    private string $line = '';

    private int $quotes = 0;

    /** @param string $html in UTF-8 */
    public static function text(string $html): string
    {
        if (self::tooMuch($html)) {
            return self::plainly($html);
        }
        // The parser repeats every open <b> in every paragraph that follows, so 30 kB could fill the memory. A <span> it does not.
        $html = (string) preg_replace('~<(/?)(?:b|big|code|em|font|i|nobr|s|small|strike|strong|tt|u)(?=[\s/>])~i', '<$1span', $html);
        $body = @HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8')->body;

        return $body === null ? '' : (new self)->read($body);
    }

    private static function tooMuch(string $html): bool
    {
        if (substr_count($html, '<') > self::MAX_TAGS) {
            return true;
        }

        return array_any(explode('<', $html), fn (string $tag): bool => strlen($tag) > self::MAX_ATTRIBUTES && strlen($tag) - strlen(str_replace([' ', "\t", "\r", "\n", "\f", '/', '"', "'"], '', $tag)) > self::MAX_ATTRIBUTES);
    }

    /** All words, also hidden ones, without marks of quotes: nothing is lost, and it takes no time. */
    private static function plainly(string $html): string
    {
        $words = preg_replace('~<(script|style)\b(?:[^<]++|<(?!/\1\s*>))*+(?:</\1\s*>|\z)~is', '', $html) ?? $html;
        $words = strip_tags((string) preg_replace('~<(?:br|/?(?:'.implode('|', self::BLOCKS).'))\b~i', "\n$0", (string) preg_replace('/\s+/', ' ', $words)));

        return trim((string) preg_replace(['/ *\n */', "/\n{3,}/"], ["\n", "\n\n"], html_entity_decode($words, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /** Step by step, never by calling itself: how deep a mail nests is up to who wrote it. */
    private function read(Element $body): string
    {
        $node = $body->firstChild;
        while ($node !== null) {
            $inside = $node instanceof Element && $this->enter($node) ? $node->firstChild : null;
            if ($node instanceof Text) {
                $this->say($node);
            }
            if ($inside !== null) {
                $node = $inside;

                continue;
            }
            $at = $node;
            while ($at !== null && $at !== $body) {
                if ($at instanceof Element && self::shown($at)) {
                    $this->leave($at);
                }
                if ($at->nextSibling !== null) {
                    break;
                }
                $at = $at->parentNode;
            }
            $node = $at === null || $at === $body ? null : $at->nextSibling;
        }
        $this->end();

        return trim((string) preg_replace("/\n{3,}/", "\n\n", $this->text));
    }

    /** @return bool whether what is inside is read */
    private function enter(Element $element): bool
    {
        if (! self::shown($element)) {
            return false;
        }
        $name = strtolower($element->localName);
        if ($name === 'br') {
            $this->end(true);
        } elseif (in_array($name, self::BLOCKS, true)) {
            $this->end();
        }
        match ($name) {
            'blockquote' => $this->quotes = min($this->quotes + 1, 10),
            'li' => $this->line .= '- ',
            'td', 'th' => $this->line .= $this->line === '' ? '' : ' ',
            default => null,
        };

        return true;
    }

    private function leave(Element $element): void
    {
        $name = strtolower($element->localName);
        if ($name === 'a') {
            // Where a link really leads is shown: its words can say something else.
            $to = trim((string) $element->getAttribute('href'));
            if (preg_match('~^https?://\S{1,2000}\z~i', $to) === 1 && ! str_contains($this->line, $to)) {
                $this->line = rtrim($this->line)." ({$to})";
            }
        } elseif (in_array($name, self::BLOCKS, true)) {
            $this->end();
            if (in_array($name, ['p', 'ul', 'ol', 'table', 'blockquote', 'pre'], true) && ! str_ends_with($this->text, "\n\n") && $this->text !== '') {
                $this->text .= "\n";
            }
        }
        if ($name === 'blockquote') {
            $this->quotes = max(0, $this->quotes - 1);
        }
    }

    private function say(Text $node): void
    {
        $words = (string) $node->data;
        if (strtolower($node->parentElement->localName ?? '') === 'pre') {
            foreach (explode("\n", str_replace("\r", '', $words)) as $i => $line) {
                $i === 0 || $this->end(true);
                $this->line .= $line;
            }

            return;
        }
        $words = (string) preg_replace('/\s+/u', ' ', $words);
        $this->line .= $this->line === '' || str_ends_with($this->line, ' ') ? ltrim($words, ' ') : $words;
    }

    /** The line is done; an empty one counts only when the mail breaks it on purpose. */
    private function end(bool $always = false): void
    {
        if ($always || trim($this->line) !== '') {
            $this->text .= rtrim(str_repeat('> ', $this->quotes).rtrim($this->line))."\n";
        }
        $this->line = '';
    }

    private static function shown(Node $node): bool
    {
        if (! $node instanceof Element) {
            return true;
        }
        $style = strtolower((string) preg_replace('/\s+/', '', (string) $node->getAttribute('style')));

        return ! in_array(strtolower($node->localName), self::LEFT_OUT, true) && ! $node->hasAttribute('hidden')
            && preg_match('/(?:^|;)(?:display:none|visibility:hidden|font-size:0(?:px|pt|em|%)?(?:!important)?(?:;|$)|mso-hide:all)/', $style) !== 1;
    }
}
