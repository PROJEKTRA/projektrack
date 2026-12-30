<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Console\Commands;

use App\Help\HelpLibrary;
use App\I18n\StringCatalog;
use App\I18n\Strings;
use App\Support\Lists;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * The documentation of this release as plain HTML files (PRD-HELP-05): a
 * folder per version, so older ones stay beside it. Any web server can show
 * it; like every page of the product it asks search engines to stay away.
 */
class BuildDocs extends Command
{
    protected $signature = 'projektrack:docs {folder : Where the website is written} {--screens= : Folder with screenshots, <language>/<page>.png}';

    protected $description = 'Write the documentation of this release as a website';

    private const array LOCALES = ['bs' => 'Bosanski', 'en' => 'English', 'de' => 'Deutsch'];

    /** Whole tasks step by step (S-1818); the text names what the pages say by its string. */
    private const array TUTORIALS = ['first-invoice', 'employee-week', 'project-report'];

    private const array OPERATION = ['plain-hosting', 'docker', 'server', 'licensing', 'releases'];

    public function handle(HelpLibrary $help, Strings $strings, StringCatalog $texts): int
    {
        $folder = $this->argument('folder');
        $version = config()->string('app.version');
        if (preg_match('/^[0-9A-Za-z.-]+\z/', $version) !== 1) {
            return self::FAILURE;
        }
        if (! is_dir(base_path('docs/admin'))) {
            $this->error('The documentation is built from the source code, not from an installation.');

            return self::FAILURE;
        }
        $root = rtrim($folder, '/\\');
        $out = "{$root}/{$version}";
        File::deleteDirectory($out);
        File::ensureDirectoryExists($out);
        File::copy(resource_path('css/docs.css'), "{$out}/docs.css");
        File::copy(resource_path('js/docs-search.js'), "{$out}/docs-search.js");
        $screens = $this->option('screens');
        if (is_string($screens) && is_dir($screens)) {
            File::copyDirectory($screens, "{$out}/screens");
        }

        $product = config()->string('brand.name');
        foreach (self::LOCALES as $locale => $language) {
            app()->setLocale($locale);
            $pages = $cards = [];
            foreach ($help->guides($locale, $product) as $guide) {
                $html = '';
                // The guide of terms is for everybody, so no role has a card of it.
                if (is_file($file = base_path("docs/cards/{$locale}/{$guide['key']}.md"))) {
                    $card = $this->markdown($file);
                    $cards[] = ['file' => "card-{$guide['key']}", 'group' => 'cards', ...$card];
                    $html = "<p><a href=\"card-{$guide['key']}.html\">".e($card['title']).'</a></p>';
                }
                foreach ($guide['topics'] as $i => $topic) {
                    $html .= '<h2 id="c'.($i + 1).'">'.e($topic['title']).'</h2>'.$topic['html'].$this->pictures($out, $locale, $topic['pages'], $topic['title']);
                }
                $pages[] = ['file' => $guide['key'], 'title' => $guide['title'], 'group' => 'guides', 'html' => $html];
            }
            $tutorials = array_map(fn (string $name): array => ['file' => $name, 'group' => 'tutorials', ...$this->tutorial($out, $locale, $name, $texts)], self::TUTORIALS);
            $pages = [...$tutorials, ...$pages, ...$cards];
            foreach (self::OPERATION as $name) {
                $file = is_file(base_path("docs/admin/{$locale}/{$name}.md")) ? base_path("docs/admin/{$locale}/{$name}.md") : base_path("docs/admin/{$name}.md");
                $pages[] = ['file' => $name, 'group' => 'operation', ...$this->markdown($file)];
            }
            $notes = '';
            $releases = $this->folders(resource_path('release-notes'));
            usort($releases, fn (string $a, string $b): int => version_compare($b, $a));
            foreach ($releases as $release) {
                $file = resource_path("release-notes/{$release}/{$locale}.md");
                $note = $this->markdown(is_file($file) ? $file : resource_path("release-notes/{$release}/en.md"));
                // One chapter for each release: their headings are the same every time.
                $id = 'v'.str_replace('.', '-', $release);
                $notes .= "<h2 id=\"{$id}\">".e($note['title']).'</h2>'.preg_replace_callback('/<(\/?)h([23])( id=")?/', fn (array $m): string => "<{$m[1]}h".((int) $m[2] + 1).(isset($m[3]) ? "{$m[3]}{$id}-" : ''), $note['html']);
            }
            $pages[] = ['file' => 'release-notes', 'title' => $strings->get('core:docs.notes'), 'group' => 'development', 'html' => $notes];
            // Written in English, like the description of the API (S-1819).
            $guide = $this->markdown(base_path('docs/api/developer-guide.md'));
            $pages[] = ['file' => 'developer-guide', 'title' => $guide['title'], 'group' => 'development', 'html' => "<div lang=\"en\">{$guide['html']}</div>"];
            $pages[] = ['file' => 'api', 'title' => $strings->get('core:docs.api'), 'group' => 'development', 'html' => $this->api($strings)];

            $index = '';
            foreach (['tutorials', 'guides', 'cards', 'operation', 'development'] as $group) {
                $index .= '<h2>'.e($strings->get("core:docs.{$group}")).'</h2><ul>';
                foreach (array_filter($pages, fn (array $p): bool => $p['group'] === $group) as $page) {
                    $index .= '<li><a href="'.e($page['file']).'.html">'.e($page['title']).'</a></li>';
                }
                $index .= '</ul>';
            }
            File::ensureDirectoryExists("{$out}/{$locale}");
            File::put("{$out}/{$locale}/search-index.js", 'window.docsIndex = '.json_encode(array_merge(...array_map($this->chapters(...), $pages)), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).";\n");
            foreach ([['file' => 'index', 'title' => $strings->get('core:docs.title'), 'html' => $index], ...$pages] as $page) {
                $this->write("{$out}/{$locale}/{$page['file']}.html", ['locale' => $locale, 'title' => $page['title'], 'html' => $page['html'], 'version' => $version, 'languages' => self::LOCALES, 'file' => $page['file'], 'base' => '../']);
            }
        }

        File::copy("{$out}/docs.css", "{$root}/docs.css");
        File::put("{$root}/robots.txt", "User-agent: *\nDisallow: /\n");
        $versions = array_values(array_filter($this->folders($root), fn (string $v): bool => preg_match('/^\d/', $v) === 1));
        usort($versions, fn (string $a, string $b): int => version_compare($b, $a));
        $list = '';
        foreach ($versions as $v) {
            $list .= '<li>'.e($v).': '.implode(', ', array_map(fn (string $l, string $name): string => '<a lang="'.$l.'" href="'.e($v)."/{$l}/index.html\">".e($name).'</a>', array_keys(self::LOCALES), self::LOCALES)).'</li>';
        }
        $this->write("{$root}/index.html", ['locale' => 'en', 'title' => $product, 'html' => "<ul>{$list}</ul>", 'version' => null, 'languages' => [], 'file' => 'index', 'base' => '']);
        $this->info("Written: {$out}");

        return self::SUCCESS;
    }

    /** @return list<string> names of the folders inside */
    private function folders(string $path): array
    {
        return array_map(fn (string $folder): string => basename($folder), Lists::strings(File::directories($path)));
    }

    /** @param array<string, mixed> $data */
    private function write(string $file, array $data): void
    {
        File::ensureDirectoryExists(dirname($file));
        $html = $data['html'] ?? '';
        File::put($file, view('docs.page', [...$data, 'html' => new HtmlString(is_string($html) ? $html : '')])->render());
    }

    /** @return array{title: string, html: string} */
    private function markdown(string $file): array
    {
        $text = str_replace("\r\n", "\n", (string) file_get_contents($file));
        preg_match('/^# (.+)$/m', $text, $title);
        $html = Str::markdown((string) preg_replace('/^# .+$/m', '', $text, 1), ['html_input' => 'strip', 'allow_unsafe_links' => false]);
        // Chapters can be linked to, and guides link to each other.
        $html = (string) preg_replace_callback('/<h([23])>(.*?)<\/h\1>/', fn (array $m): string => "<h{$m[1]} id=\"".e(Str::slug(strip_tags($m[2])))."\">{$m[2]}</h{$m[1]}>", $html);

        return ['title' => $title[1] ?? basename($file, '.md'), 'html' => (string) preg_replace('/href="(?:\.\.\/)*([a-z-]+)\.md(#[^"]*)?"/', 'href="$1.html$2"', $html)];
    }

    /** @return array{title: string, html: string} with the picture of each step below it */
    private function tutorial(string $out, string $locale, string $name, StringCatalog $texts): array
    {
        $page = $this->markdown(base_path("docs/tutorials/{$locale}/{$name}.md"));
        $html = (string) preg_replace_callback('/\{([a-z_]+:[a-z_.]+)\}/', fn (array $m): string => e($texts->message($locale, $m[1]) ?? ''), $page['html']);
        $steps = preg_split('/(?=<h2 )/', $html) ?: [];
        foreach ($steps as $i => $step) {
            $title = preg_match('/<h2[^>]*>(.*?)<\/h2>/', $step, $m) === 1 ? strip_tags($m[1]) : '';
            $steps[$i] .= $this->pictures($out, $locale, ["tutorial-{$name}-{$i}"], $title);
        }

        return ['title' => $page['title'], 'html' => implode('', $steps)];
    }

    /**
     * The chapters of a page for the search (S-1771): address, page, title and words.
     *
     * @param  array{file: string, title: string, html: string, ...}  $page
     * @return list<array{string, string, string, string}>
     */
    private function chapters(array $page): array
    {
        $words = fn (string $html): string => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html)))));
        $parts = preg_split('/<h2 id="([^"]*)">(.*?)<\/h2>/s', $page['html'], -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $chapters = [["{$page['file']}.html", $page['title'], $page['title'], $words($parts[0] ?? '')]];
        for ($i = 1; $i + 2 < count($parts); $i += 3) {
            $chapters[] = ["{$page['file']}.html#".html_entity_decode($parts[$i]), $page['title'], $words($parts[$i + 1]), $words($parts[$i + 2])];
        }

        return $chapters;
    }

    /** @param list<string> $pages */
    private function pictures(string $out, string $locale, array $pages, string $title): string
    {
        $html = '';
        foreach ($pages as $page) {
            $name = Str::slug(str_replace(['::', '/'], '-', $page)).'.png';
            if (is_file("{$out}/screens/{$locale}/{$name}")) {
                $html .= '<figure><img loading="lazy" alt="'.e($title)."\" src=\"../screens/{$locale}/{$name}\"></figure>";
            }
        }

        return $html;
    }

    /** Every operation of the REST API, from the committed OpenAPI document. */
    private function api(Strings $strings): string
    {
        $document = json_decode((string) file_get_contents(base_path('docs/api/openapi.json')), true);
        $rows = [];
        foreach (is_array($document) && is_array($document['paths'] ?? null) ? $document['paths'] : [] as $path => $operations) {
            foreach (is_array($operations) ? $operations : [] as $method => $operation) {
                if (is_array($operation) && is_string($operation['summary'] ?? null)) {
                    $tag = is_array($operation['tags'] ?? null) && is_string($operation['tags'][0] ?? null) ? $operation['tags'][0] : '';
                    $scope = is_string($operation['x-scope'] ?? null) ? $operation['x-scope'] : '';
                    $rows[$tag][] = '<tr><td><code dir="ltr">'.e(strtoupper((string) $method).' '.$path).'</code></td><td lang="en">'.e($operation['summary']).'</td><td><code dir="ltr">'.e($scope).'</code></td></tr>';
                }
            }
        }
        $html = '<p>'.e($strings->get('core:docs.api_text')).'</p>';
        foreach ($rows as $tag => $list) {
            $html .= '<h2 id="'.e($tag).'">'.e($tag).'</h2><table><tbody>'.implode('', $list).'</tbody></table>';
        }

        return $html;
    }
}
