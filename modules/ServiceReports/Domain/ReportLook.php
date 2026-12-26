<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Audit\AuditLog;
use App\I18n\TenantLanguages;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * What a report shows, how its rows are grouped and ordered, and its language (S-1840). Date, hours and text are
 * always there. It is sealed with the report and changes no sum: only which columns stand there and in which order.
 *
 * @phpstan-type Look array{columns: list<string>, group: string|null, order: string, locale: string|null}
 */
final class ReportLook
{
    /** What can be left out or added, in the order in which it stands. */
    public const array COLUMNS = ['user', 'package', 'role', 'category'];

    public const array GROUPS = ['project', 'package', 'user', 'role', 'category'];

    public const array ORDERS = ['date', 'date_desc'];

    /** As every report looked before, and still does without a choice. */
    public const array USUAL = ['columns' => ['user', 'package'], 'group' => null, 'order' => 'date', 'locale' => null];

    public function __construct(private readonly AuditLog $audit, private readonly TenantLanguages $languages) {}

    /**
     * @param  string  $at  the name of the field that holds the look, empty for the body itself
     * @return Look|null null when the request says nothing about it
     */
    public function from(Request $request, string $at = ''): ?array
    {
        $in = $at === '' ? '' : "{$at}.";
        $request->validate([
            ...($at === '' ? [] : [$at => ['nullable', 'array:columns,group,order,locale']]),
            "{$in}columns" => ['nullable', 'list', 'max:4'], "{$in}columns.*" => ['string', Rule::in(self::COLUMNS)],
            "{$in}group" => ['nullable', 'string', Rule::in(self::GROUPS)], "{$in}order" => ['nullable', 'string', Rule::in(self::ORDERS)],
            "{$in}locale" => ['nullable', 'string', Rule::in($this->languages->forOrganization())],
        ]);
        $sent = $at === '' ? $request->all() : $request->input($at);
        if (! is_array($sent)) {
            return null;
        }
        $look = self::read($sent);
        if ($look['group'] === 'user' && ! in_array('user', $look['columns'], true)) {
            throw ValidationException::withMessages(["{$in}group" => __('service_reports:errors.look_person')]);
        }

        return $look;
    }

    /**
     * @param  array<array-key, mixed>  $look
     * @return Look
     */
    public static function read(array $look): array
    {
        $columns = is_array($look['columns'] ?? null) ? $look['columns'] : self::USUAL['columns'];

        return [
            'columns' => array_values(array_filter(self::COLUMNS, fn (string $c): bool => in_array($c, $columns, true))),
            'group' => in_array($look['group'] ?? null, self::GROUPS, true) ? $look['group'] : null,
            'order' => ($look['order'] ?? null) === 'date_desc' ? 'date_desc' : 'date',
            'locale' => is_string($look['locale'] ?? null) ? $look['locale'] : null,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $content  what a report has sealed
     * @return Look
     */
    public static function of(array $content): array
    {
        return self::read(is_array($content['look'] ?? null) ? $content['look'] : []);
    }

    /**
     * What stands between the date and the text: the chosen columns and what the rows are grouped by.
     *
     * @param  array<array-key, mixed>  $content
     * @return list<string>
     */
    public static function columns(array $content): array
    {
        $look = self::of($content);

        return array_values(array_filter(self::COLUMNS, fn (string $c): bool => in_array($c, $look['columns'], true) || $c === $look['group']));
    }

    /**
     * What hours are added up by at the end: the columns that are shown. Without a look of its own job role and service category stand there too.
     *
     * @param  array<array-key, mixed>  $content
     * @return list<string>
     */
    public static function sums(array $content): array
    {
        return ['project', ...self::columns($content), ...(isset($content['look']) ? [] : ['role', 'category'])];
    }

    /**
     * The rows as they are printed: before those of a group one with its name and its minutes.
     *
     * @param  array<array-key, mixed>  $content
     * @return list<array<array-key, mixed>> a row with "heading" is that of a group
     */
    public static function rows(array $content): array
    {
        $lines = array_values(array_filter(is_array($content['lines'] ?? null) ? $content['lines'] : [], is_array(...)));
        $by = self::of($content)['group'];
        if ($by === null) {
            return $lines;
        }
        $name = fn (array $line): string => is_scalar($line[$by] ?? null) ? (string) $line[$by] : '';
        $minutes = [];
        foreach ($lines as $line) {
            $minutes[$name($line)] = ($minutes[$name($line)] ?? 0) + (is_int($line['minutes'] ?? null) ? $line['minutes'] : 0);
        }
        $rows = [];
        $last = null;
        foreach ($lines as $line) {
            if ($name($line) !== $last) {
                $last = $name($line);
                $rows[] = ['heading' => $last, 'minutes' => $minutes[$last]];
            }
            $rows[] = $line;
        }

        return $rows;
    }

    /** @return Look the one kept for the customer, else the usual one */
    public function kept(?string $companyId): array
    {
        return self::read($companyId === null ? [] : KeptLook::query()->where('company_id', $companyId)->first()->look ?? []);
    }

    /** @return array<string, Look> by customer, only of those with one of their own */
    public function all(): array
    {
        $looks = [];
        foreach (KeptLook::query()->get() as $kept) {
            $looks[$kept->company_id] = self::read($kept->look);
        }

        return $looks;
    }

    /** @param Look $look */
    public function keep(string $companyId, array $look, User $actor): void
    {
        if ($look === $this->kept($companyId)) {
            return;
        }
        if ($look === self::USUAL) {
            KeptLook::query()->where('company_id', $companyId)->delete();
        } else {
            KeptLook::query()->updateOrCreate(['company_id' => $companyId], ['look' => $look]);
        }
        $this->audit->record('service_reports.look_kept', null, ['company' => $companyId, 'look' => $look], $actor);
    }
}
