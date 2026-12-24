<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Branding\Brand;
use App\Documents\Pdf;
use App\I18n\RegionalFormat;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Modules\Invoices\Contracts\DocumentBasis;

/**
 * The look of the invoice document and the own fields of one company (BL-067,
 * BL-068). Only the look and additional information change; the legally
 * required content is always printed.
 *
 * @property string $id
 * @property string $tenant_id
 * @property array<array-key, mixed> $options
 * @property array<array-key, mixed> $fields
 * @property array<array-key, mixed>|null $documents own look per document type; a type without one looks like invoices
 */
#[Fillable(['options', 'fields'])]
class InvoiceDesign extends Model
{
    use BelongsToTenant, HasUlids;

    /** The values an option takes besides its default, which is never stored. */
    public const array CHOICES = [
        'font' => ['serif', 'condensed', 'freesans', 'freeserif'],
        // The code to pay with a phone (S-1745); none unless chosen.
        'payment_qr' => ['generated', 'own'],
        'size' => ['small', 'large'],
        'logo_position' => ['center', 'end'],
        'logo_size' => ['small', 'large'],
        'address_position' => ['end'],
    ];

    /** The choices another document type may have as its own (S-1704). */
    public const array OWN = ['color', 'font', 'size', 'logo_position', 'logo_size', 'header_line', 'footer_line'];

    /** The document types besides invoices that can have their own look. */
    public const array DOCUMENTS = [DocumentBasis::QUOTES, DocumentBasis::REPORTS];

    /** Columns of the lines in the default order; only the position may be left out. */
    public const array COLUMNS = ['position', 'description', 'quantity', 'unit_price', 'tax_rate', 'net'];

    public const array FIELD_TYPES = ['text', 'number', 'date', 'select'];

    public const int MAX_FIELDS = 10;

    public const int MAX_TEXT = 1000;

    /** A header or footer text is short, in characters and in lines: the footer has little room on every page. */
    public const int MAX_LINE = 200;

    public const int MAX_LINES = 4;

    /** The design of the current tenant, a fresh one when nothing was chosen yet. */
    public static function current(): self
    {
        return self::query()->first() ?? new self(['options' => [], 'fields' => []]);
    }

    /**
     * The options that differ from the default, each checked; anything else is dropped.
     * Used for what is stored, what is sealed and what is printed.
     *
     * @param  array<array-key, mixed>  $options
     * @return array{color?: string, font?: string, size?: string, logo_position?: string, logo_size?: string, address_position?: string, payment_qr?: string, payment_qr_file?: string, columns?: list<string>, intro?: string, outro?: string, header_line?: string, footer_line?: string}
     */
    public static function clean(array $options): array
    {
        $clean = [];
        $color = $options['color'] ?? null;
        if (is_string($color) && Brand::isColor(strtolower($color))) {
            $clean['color'] = strtolower($color);
        }
        foreach (self::CHOICES as $key => $choices) {
            if (in_array($options[$key] ?? null, $choices, true)) {
                $clean[$key] = $options[$key];
            }
        }
        // The uploaded payment code is set by its own action, never by the form.
        $file = $options['payment_qr_file'] ?? null;
        if (is_string($file) && Str::isUlid($file)) {
            $clean['payment_qr_file'] = $file;
        }
        $columns = self::columns($options['columns'] ?? null);
        if ($columns !== self::COLUMNS) {
            $clean['columns'] = $columns;
        }
        foreach (['intro', 'outro'] as $key) {
            $text = is_string($options[$key] ?? null) ? trim($options[$key]) : '';
            if ($text !== '') {
                $clean[$key] = mb_substr($text, 0, self::MAX_TEXT);
            }
        }
        foreach (['header_line', 'footer_line'] as $key) {
            // No braces: the PDF library reads {DATE …} and the like in a page footer as commands,
            // so a sealed document would print differently later.
            $text = is_string($options[$key] ?? null) ? implode("\n", array_slice(self::lines(str_replace(['{', '}'], '', $options[$key])), 0, self::MAX_LINES)) : '';
            if ($text !== '') {
                $clean[$key] = rtrim(mb_substr($text, 0, self::MAX_LINE));
            }
        }

        return $clean;
    }

    /**
     * The lines of a header or footer text, without the empty ones.
     *
     * @return list<string>
     */
    public static function lines(string $text): array
    {
        return array_values(array_filter(array_map(trim(...), preg_split('/\r\n|\r|\n/', $text) ?: []), static fn (string $line): bool => $line !== ''));
    }

    /**
     * What a version keeps: the layout and the options, without uploaded files.
     *
     * @return array<string, mixed>
     */
    public function look(string $layout): array
    {
        $options = self::clean($this->options);
        unset($options['payment_qr_file']);

        return ['layout' => $layout, ...$options];
    }

    /**
     * The own choices of a document type, each checked; null when it looks like invoices.
     *
     * @return array{color?: string, font?: string, size?: string, logo_position?: string, logo_size?: string, header_line?: string, footer_line?: string}|null
     */
    public function own(string $document): ?array
    {
        $own = $this->documents[$document] ?? null;

        return is_array($own) ? self::ownOptions($own) : null;
    }

    /**
     * @param  array<array-key, mixed>  $options
     * @return array{color?: string, font?: string, size?: string, logo_position?: string, logo_size?: string, header_line?: string, footer_line?: string}
     */
    public static function ownOptions(array $options): array
    {
        return array_intersect_key(self::clean($options), array_flip(self::OWN));
    }

    /**
     * Every required column once, in the chosen order; a missing one is added at the end.
     *
     * @return list<string>
     */
    public static function columns(mixed $chosen): array
    {
        if (! is_array($chosen)) {
            return self::COLUMNS;
        }
        $columns = array_values(array_unique(array_filter($chosen, fn (mixed $c): bool => in_array($c, self::COLUMNS, true))));
        foreach (array_diff(self::COLUMNS, ['position']) as $required) {
            if (! in_array($required, $columns, true)) {
                $columns[] = $required;
            }
        }

        return $columns;
    }

    /** @return list<array{key: string, label: string, type: string, options: list<string>, print: bool}> */
    public function fieldList(): array
    {
        $fields = [];
        foreach ($this->fields as $field) {
            if (! is_array($field) || ! is_string($field['key'] ?? null) || ! is_string($field['label'] ?? null) || ! in_array($field['type'] ?? null, self::FIELD_TYPES, true)) {
                continue;
            }
            $options = is_array($field['options'] ?? null) ? array_values(array_filter($field['options'], is_string(...))) : [];
            $fields[] = ['key' => $field['key'], 'label' => $field['label'], 'type' => $field['type'], 'options' => $options, 'print' => ($field['print'] ?? false) === true];
        }

        return $fields;
    }

    /** The pattern of a number: three decimals are refused, as "1.000" also means a thousand. */
    public const string NUMBER = '/^-?\d{1,12}([.,](\d{1,2}|\d{4}))?\z/';

    /** @param array{type: string, options: list<string>} $field */
    public static function fits(array $field, string $value): bool
    {
        return match ($field['type']) {
            'number' => preg_match(self::NUMBER, $value) === 1,
            'date' => preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $value, $d) === 1 && checkdate((int) $d[2], (int) $d[3], (int) $d[1]),
            'select' => in_array($value, $field['options'], true),
            default => mb_strlen($value) <= 200,
        };
    }

    /** A value as written on the document: the same words in PDF, Word and e-invoice. */
    public static function display(string $type, string $value, RegionalFormat $format): string
    {
        return match ($type) {
            'date' => $format->day($value),
            'number' => Pdf::decimal($value, 0, $format->locale),
            default => $value,
        };
    }

    /**
     * Whether a value of a defined field no longer fits it, for example after its type changed.
     *
     * @param  array<array-key, mixed>|null  $values  key => value
     */
    public function hasMisfits(?array $values): bool
    {
        return array_any($this->fieldList(), fn (array $field): bool => is_string($value = $values[$field['key']] ?? null) && $value !== '' && ! self::fits($field, $value));
    }

    /**
     * The filled in values of an invoice with their fields, as sealed with it.
     *
     * @param  array<array-key, mixed>|null  $values  key => value
     * @return list<array{label: string, type: string, value: string, print: bool}>
     */
    public function filled(?array $values): array
    {
        $filled = [];
        foreach ($this->fieldList() as $field) {
            $value = $values[$field['key']] ?? null;
            if (is_string($value) && $value !== '' && self::fits($field, $value)) {
                $filled[] = ['label' => $field['label'], 'type' => $field['type'], 'value' => $value, 'print' => $field['print']];
            }
        }

        return $filled;
    }

    protected function casts(): array
    {
        return ['options' => 'array', 'fields' => 'array', 'documents' => 'array'];
    }
}
