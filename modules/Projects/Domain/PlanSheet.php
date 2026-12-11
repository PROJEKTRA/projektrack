<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Documents\Pdf;
use App\I18n\Strings;
use Carbon\CarbonImmutable;

/**
 * The plan on paper (PRD-GANTT-08): the whole time fits on the width of the
 * page, the rows go on over as many pages as they need. Right to left
 * languages get a mirrored time axis.
 *
 * @phpstan-import-type Item from Plan
 * @phpstan-import-type Link from Plan
 */
final class PlanSheet
{
    /** Width and height of the paper in millimetres, upright. */
    public const array PAPERS = ['a4' => [210, 297], 'a3' => [297, 420], 'letter' => [216, 279]];

    private const int LABELS = 76;

    private const int ROW = 6;

    public function __construct(private readonly Pdf $pdf) {}

    /**
     * @param  list<Item>  $items
     * @param  list<Link>  $links
     */
    public function pdf(string $name, array $items, array $links, string $paper, bool $landscape, string $today, string $locale, ?string $formatLocale): string
    {
        [$width, $height] = $landscape ? array_reverse(self::PAPERS[$paper]) : self::PAPERS[$paper];
        $rows = self::tree($items);
        $days = array_filter([...array_column($items, 'from'), ...array_column($items, 'to')], is_string(...));
        $first = CarbonImmutable::parse($days === [] ? $today : min($days), 'UTC')->startOfMonth();
        $last = CarbonImmutable::parse($days === [] ? $today : max($days), 'UTC')->endOfMonth()->startOfDay();
        $chart = $width - 30 - self::LABELS;
        $pages = array_chunk($rows, max(5, intdiv($height - 40 - 34, self::ROW)));
        $sheets = [];
        $places = array_flip(array_map(fn (array $r): string => $r['item']['key'], $rows));
        foreach ($pages as $n => $page) {
            $sheets[] = ['rows' => $page, 'svg' => self::picture($page, $links, $places, $n * count($pages[0]), $first, $last, $chart, $today, $this->mirrored($locale))];
        }

        return $this->pdf->render('projects::plan', ['name' => $name, 'sheets' => $sheets, 'months' => self::months($first, $last), 'chart' => $chart, 'labels' => self::LABELS, 'row' => self::ROW, 'today' => $today], $locale, $name, formatLocale: $formatLocale, paper: strtoupper($paper === 'letter' ? 'Letter' : $paper).($landscape ? '-L' : ''));
    }

    private function mirrored(string $locale): bool
    {
        return app(Strings::class)->direction($locale) === 'rtl';
    }

    /**
     * @param  list<Item>  $items
     * @return list<array{item: Item, depth: int}>
     */
    private static function tree(array $items): array
    {
        $below = [];
        foreach ($items as $item) {
            $below[$item['parent'] ?? ''][] = $item;
        }
        $rows = [];
        $open = array_map(fn (array $i): array => ['item' => $i, 'depth' => 0], array_reverse($below[''] ?? []));
        while ($open !== []) {
            $row = array_pop($open);
            $rows[] = $row;
            foreach (array_reverse($below[$row['item']['key']] ?? []) as $child) {
                $open[] = ['item' => $child, 'depth' => min(8, $row['depth'] + 1)];
            }
        }

        return $rows;
    }

    /**
     * Columns above the time: months, or years when months would be too narrow.
     *
     * @return list<array{label: string, share: float}>
     */
    private static function months(CarbonImmutable $first, CarbonImmutable $last): array
    {
        $all = (int) $first->diffInDays($last) + 1;
        $years = $all > 750;
        $columns = [];
        for ($at = $first; $at->lte($last); $at = $next) {
            $next = $years ? $at->startOfYear()->addYear() : $at->addMonth();
            $until = $next->gt($last) ? $last->addDay() : $next;
            $columns[] = ['label' => $years ? $at->format('Y') : $at->format('m.Y'), 'share' => round($at->diffInDays($until) / $all * 100, 3)];
        }

        return $columns;
    }

    /**
     * Bars and arrows of one page, in tenths of a millimetre.
     *
     * @param  list<array{item: Item, depth: int}>  $rows
     * @param  list<Link>  $links
     * @param  array<string, int>  $places
     */
    private static function picture(array $rows, array $links, array $places, int $skip, CarbonImmutable $first, CarbonImmutable $last, int $width, string $today, bool $mirrored): string
    {
        $w = $width * 10;
        $h = count($rows) * self::ROW * 10;
        $perDay = $w / ((int) $first->diffInDays($last) + 1);
        $x = fn (string $day, int $add = 0): float => ((int) $first->diffInDays(CarbonImmutable::parse($day, 'UTC')) + $add) * $perDay;
        $m = fn (float $at): float => round($mirrored ? $w - $at : $at, 1);
        $bar = fn (float $a, float $b, float $y, float $height, string $colour): string => sprintf('<rect x="%s" y="%s" width="%s" height="%s" fill="%s"/>', min($m($a), $m($b)), $y, max(4, round($b - $a, 1)), $height, $colour);
        $line = fn (float $a, float $y1, float $b, float $y2, string $colour, int $thick = 2): string => sprintf('<line x1="%s" y1="%s" x2="%s" y2="%s" stroke="%s" stroke-width="%d"/>', $m($a), round($y1, 1), $m($b), round($y2, 1), $colour, $thick);
        $svg = '';
        for ($at = $first; $at->lte($last); $at = $at->addMonth()) {
            $svg .= $line($x($at->toDateString()), 0, $x($at->toDateString()), $h, '#dddddd', 1);
        }
        foreach (array_keys($rows) as $i) {
            $svg .= $line(0, ($i + 1) * self::ROW * 10, $w, ($i + 1) * self::ROW * 10, '#eeeeee', 1);
        }
        if ($today >= $first->toDateString() && $today <= $last->toDateString()) {
            $svg .= $line($x($today) + $perDay / 2, 0, $x($today) + $perDay / 2, $h, '#d92d20', 3);
        }
        $ends = [];
        foreach ($rows as $i => ['item' => $item]) {
            if ($item['from'] === null || $item['to'] === null) {
                continue;
            }
            [$a, $b, $y] = [$x($item['from']), $x($item['to'], 1), $i * self::ROW * 10];
            $middle = $y + self::ROW * 5;
            if ($item['type'] === 'milestone') {
                $c = ($x($item['to']) + $b) / 2;
                $svg .= sprintf('<polygon points="%s,%s %s,%s %s,%s %s,%s" fill="%s"/>', $m($c), $middle - 16, $m($c + 16), $middle, $m($c), $middle + 16, $m($c - 16), $middle, $item['done'] ? '#18794e' : '#c2410c');
                $ends[$item['key']] = [$c, $c, $middle];

                continue;
            }
            $svg .= $item['summary'] ? $bar($a, $b, $y + 20, 12, '#4a5a63') : $bar($a, $b, $y + 14, 32, $item['done'] ? '#18794e' : ($item['type'] === 'package' ? '#0e285c' : '#257de0'));
            $ends[$item['key']] = [$a, $b, $middle];
        }
        // An arrow to another page ends at the edge of this one.
        foreach ($links as $link) {
            $from = $ends[$link['from']] ?? null;
            $to = $ends[$link['to']] ?? null;
            if ($from === null && $to === null) {
                continue;
            }
            $colour = $link['late'] ? '#d92d20' : '#4a5a63';
            $edge = fn (string $key): float => ($places[$key] ?? 0) < $skip ? 0 : $h;
            if ($from === null || $to === null) {
                $here = $from ?? $to;
                $at = $link['kind'][$from === null ? 1 : 0] === 'F' ? $here[1] : $here[0];
                $svg .= $line($at, $here[2], $at, $edge($link[$from === null ? 'from' : 'to']), $colour);

                continue;
            }
            [$out, $in] = [$link['kind'][0] === 'F' ? 1 : -1, $link['kind'][1] === 'S' ? 1 : -1];
            [$x1, $x2] = [$from[$out === 1 ? 1 : 0] + 10 * $out, $to[$in === 1 ? 0 : 1] - 12 * $in];
            $bend = $to[2] + ($to[2] > $from[2] ? -1 : 1) * self::ROW * 5;
            $svg .= $line($x1 - 10 * $out, $from[2], $x1, $from[2], $colour).$line($x1, $from[2], $x1, $bend, $colour).$line($x1, $bend, $x2, $bend, $colour).$line($x2, $bend, $x2, $to[2], $colour).$line($x2, $to[2], $x2 + 12 * $in, $to[2], $colour)
                .sprintf('<polygon points="%s,%s %s,%s %s,%s" fill="%s"/>', $m($x2 + 12 * $in), $to[2], $m($x2 + 2 * $in), $to[2] - 6, $m($x2 + 2 * $in), $to[2] + 6, $colour);
        }

        return sprintf('<svg xmlns="http://www.w3.org/2000/svg" width="%dmm" height="%dmm" viewBox="0 0 %d %d">%s</svg>', $width, intdiv($h, 10), $w, $h, $svg);
    }
}
