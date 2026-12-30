<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Help;

use App\I18n\Locales;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * The user guides that ship with the program (docs/user), by chapter
 * (PRD-HELP-01). A comment above a heading names the pages it explains:
 * <!-- help: Timesheets::Week Timesheets::Day -->
 * The guide of terms also names the thing, for the box beside the title of a page (S-2116):
 * <!-- help: #quote Quotes::Quotes Quotes::Quote -->
 */
final class HelpLibrary
{
    public const array GUIDES = ['terms', 'employee', 'project-lead', 'controller', 'admin'];

    public function __construct(private readonly Locales $locales) {}

    /**
     * @return list<array{key: string, title: string, topics: list<array{id: ?string, title: string, pages: list<string>, html: string}>}>
     */
    public function guides(string $locale, string $product): array
    {
        $folder = $this->folder($locale);

        return array_map(fn (string $key): array => ['key' => $key, ...$this->read("{$folder}/{$key}.md", $product)], self::GUIDES);
    }

    /** The guides in this language, else in English. */
    public function folder(string $locale): string
    {
        for ($at = $locale; $at !== null; $at = $this->locales->parentOf($at) ?? (str_contains($at, '-') ? Str::beforeLast($at, '-') : null)) {
            // Only names of languages reach the file system.
            if (preg_match('/^[A-Za-z0-9-]+\z/', $at) === 1 && is_dir(base_path("docs/user/{$at}"))) {
                return base_path("docs/user/{$at}");
            }
        }

        return base_path('docs/user/en');
    }

    /** @return array{title: string, topics: list<array{id: ?string, title: string, pages: list<string>, html: string}>} */
    private function read(string $file, string $product): array
    {
        $text = str_replace(["\r\n", 'Projektrack'], ["\n", $product], (string) file_get_contents($file));
        $topics = [];
        // Before the first chapter: the title and a sentence about the guide.
        preg_match('/^# (.+)$/m', $text, $title);
        preg_match_all('/(?:^<!-- help: ([^>]*) -->\n)?^## (.+)\n((?:(?!^(?:## |<!-- help: )).*\n?)*)/m', $text, $found, PREG_SET_ORDER);
        foreach ($found as [, $names, $heading, $body]) {
            [$ids, $pages] = Arr::partition(preg_split('/ /', trim($names), -1, PREG_SPLIT_NO_EMPTY) ?: [], fn (string $name): bool => $name[0] === '#');
            $topics[] = [
                'id' => $ids === [] ? null : ltrim(reset($ids), '#'),
                'title' => trim($heading),
                'pages' => array_values($pages),
                // Our own files; raw HTML is escaped and unsafe links are dropped all the same.
                'html' => Str::markdown(trim($body), ['html_input' => 'escape', 'allow_unsafe_links' => false]),
            ];
        }

        return ['title' => trim($title[1] ?? ''), 'topics' => $topics];
    }
}
