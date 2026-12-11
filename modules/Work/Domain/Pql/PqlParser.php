<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain\Pql;

/**
 * The query language for tasks (PRD-TASK-06): text into a tree.
 *
 *   project = Portal AND (assignee = currentUser() OR assignee IS EMPTY)
 *   AND status WAS NOT "In review" AND due <= +7d ORDER BY priority, due DESC
 *
 * Keywords are English in every language; what the names of fields and values
 * mean is decided later, by PqlSearch.
 *
 * @phpstan-type Clause array{do: 'clause', field: string, op: string, values: list<string>, after?: string, before?: string}
 * @phpstan-type Node Clause|array{do: 'and'|'or', of: list<mixed>}|array{do: 'not', of: list<mixed>}
 * @phpstan-type Token array{0: 'word'|'text'|'sign'|'end', 1: string}
 */
final class PqlParser
{
    public const int LENGTH = 4000;

    private const int DEPTH = 20;

    private const int CLAUSES = 60;

    public const array SIGNS = ['=', '!=', '~', '!~', '<', '<=', '>', '>='];

    /** @var list<Token> */
    private array $tokens = [];

    private int $at = 0;

    private int $clauses = 0;

    /** @return array{where: Node|null, order: list<array{field: string, desc: bool}>} */
    public static function parse(string $query): array
    {
        return (new self)->read($query);
    }

    /** @return array{where: Node|null, order: list<array{field: string, desc: bool}>} */
    private function read(string $query): array
    {
        if (mb_strlen($query) > self::LENGTH) {
            throw PqlError::at('long');
        }
        $this->tokens = self::tokens($query);
        $where = $this->isWord('ORDER') || $this->isEnd() ? null : $this->either(0);
        $order = [];
        if ($this->word('ORDER')) {
            $this->need('BY');
            do {
                $field = $this->name();
                $desc = $this->word('DESC');
                if (! $desc) {
                    $this->word('ASC');
                }
                $order[] = ['field' => $field, 'desc' => $desc];
            } while ($this->sign(','));
            if (count($order) > 5) {
                throw PqlError::at('many');
            }
        }
        if (! $this->isEnd()) {
            throw PqlError::at('unexpected', $this->tokens[$this->at][1]);
        }

        return ['where' => $where, 'order' => $order];
    }

    /** @return Node */
    private function either(int $depth): array
    {
        $parts = [$this->both($depth)];
        while ($this->word('OR')) {
            $parts[] = $this->both($depth);
        }

        return count($parts) === 1 ? $parts[0] : ['do' => 'or', 'of' => $parts];
    }

    /** @return Node */
    private function both(int $depth): array
    {
        $parts = [$this->one($depth)];
        while ($this->word('AND')) {
            $parts[] = $this->one($depth);
        }

        return count($parts) === 1 ? $parts[0] : ['do' => 'and', 'of' => $parts];
    }

    /** @return Node */
    private function one(int $depth): array
    {
        if ($depth > self::DEPTH || ++$this->clauses > self::CLAUSES) {
            throw PqlError::at('many');
        }
        if ($this->word('NOT')) {
            return ['do' => 'not', 'of' => [$this->one($depth + 1)]];
        }
        if ($this->sign('(')) {
            $inner = $this->either($depth + 1);
            if (! $this->sign(')')) {
                throw PqlError::at('close');
            }

            return $inner;
        }

        return $this->clause($this->name());
    }

    /** @return Node */
    private function clause(string $field): array
    {
        if ($this->word('IS')) {
            $no = $this->word('NOT');
            $this->need('EMPTY');

            return self::is($field, 'empty', [], $no);
        }
        if ($this->word('WAS')) {
            $no = $this->word('NOT');

            return self::is($field, 'was', [$this->value()], $no);
        }
        if ($this->word('CHANGED')) {
            $clause = ['do' => 'clause', 'field' => $field, 'op' => 'changed', 'values' => []];
            while ($this->isWord('AFTER') || $this->isWord('BEFORE')) {
                $side = $this->word('AFTER') ? 'after' : 'before';
                if ($side === 'before') {
                    $this->word('BEFORE');
                }
                $clause[$side] = $this->value();
            }

            return $clause;
        }
        $no = $this->word('NOT');
        if ($this->word('IN')) {
            if (! $this->sign('(')) {
                throw PqlError::at('list');
            }
            $values = [];
            do {
                $values[] = $this->value();
            } while ($this->sign(','));
            if (! $this->sign(')')) {
                throw PqlError::at('close');
            }
            if (count($values) > 200) {
                throw PqlError::at('many');
            }

            return self::is($field, '=', $values, $no);
        }
        [$kind, $sign] = $this->tokens[$this->at];
        if ($no || $kind !== 'sign' || ! in_array($sign, self::SIGNS, true)) {
            throw PqlError::at('operator', $field);
        }
        $this->at++;

        return match ($sign) {
            '!=' => self::is($field, '=', [$this->value()], true),
            '!~' => self::is($field, '~', [$this->value()], true),
            default => self::is($field, $sign, [$this->value()], false),
        };
    }

    /**
     * @param  list<string>  $values
     * @return Node
     */
    private static function is(string $field, string $op, array $values, bool $not): array
    {
        $clause = ['do' => 'clause', 'field' => $field, 'op' => $op, 'values' => $values];

        return $not ? ['do' => 'not', 'of' => [$clause]] : $clause;
    }

    /** A value; a function keeps its brackets, so it is never taken for a text. */
    private function value(): string
    {
        [$kind, $text] = $this->tokens[$this->at];
        if ($kind !== 'word' && $kind !== 'text') {
            throw PqlError::at('value', $text);
        }
        $this->at++;
        if ($kind === 'word' && $this->sign('(')) {
            if (! $this->sign(')')) {
                throw PqlError::at('close');
            }

            return "{$text}()";
        }

        return $text;
    }

    private function name(): string
    {
        [$kind, $text] = $this->tokens[$this->at];
        if ($kind !== 'word' && $kind !== 'text') {
            throw PqlError::at('field', $text);
        }
        $this->at++;

        return $text;
    }

    private function isEnd(): bool
    {
        return $this->tokens[$this->at][0] === 'end';
    }

    private function isWord(string $word): bool
    {
        return $this->tokens[$this->at][0] === 'word' && strtoupper($this->tokens[$this->at][1]) === $word;
    }

    private function word(string $word): bool
    {
        return $this->isWord($word) && ++$this->at > 0;
    }

    private function need(string $word): void
    {
        if (! $this->word($word)) {
            throw PqlError::at('keyword', $word);
        }
    }

    private function sign(string $sign): bool
    {
        return $this->tokens[$this->at][0] === 'sign' && $this->tokens[$this->at][1] === $sign && ++$this->at > 0;
    }

    /** @return list<Token> */
    private static function tokens(string $query): array
    {
        $tokens = [];
        $rest = trim($query);
        while ($rest !== '') {
            if (preg_match('/^"((?:[^"\\\\]|\\\\.)*)"/us', $rest, $m) === 1 || preg_match("/^'((?:[^'\\\\]|\\\\.)*)'/us", $rest, $m) === 1) {
                $tokens[] = ['text', (string) preg_replace('/\\\\(.)/us', '$1', $m[1])];
            } elseif (preg_match('/^(?:!=|!~|<=|>=|[=~<>(),])/', $rest, $m) === 1) {
                $tokens[] = ['sign', $m[0]];
            } elseif (preg_match('/^[^\s=!<>~(),"\']+/u', $rest, $m) === 1) {
                $tokens[] = ['word', $m[0]];
            } else {
                throw PqlError::at('unexpected', mb_substr($rest, 0, 20));
            }
            $rest = ltrim(substr($rest, strlen($m[0])));
        }
        $tokens[] = ['end', ''];

        return $tokens;
    }
}
