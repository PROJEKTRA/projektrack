<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers;

use App\Authorization\Permissions;
use App\Branding\Brand;
use App\Branding\Licensor;
use App\I18n\Strings;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * About (S-0911): the brand the user sees, the version and the licensor.
 * Only for signed-in users: before sign-in nothing reveals the software.
 */
class AboutController extends Controller
{
    /** What it does not do yet. */
    private const array LIMITS = ['core:about.limit.legal', 'core:about.limit.validators', 'core:about.limit.missing'];

    public function __invoke(Brand $brand, Licensor $licensor): Response
    {
        // The version only for administrators (INV-10); the release notes name it too.
        $admin = app(Permissions::class)->allows($this->currentUser(request()), 'core.admin');

        return Inertia::render('About', [
            'product' => $brand->name(),
            'version' => $admin ? config('app.version') : null,
            'news' => [
                'title' => __('core:about.news'), 'limits_title' => __('core:about.limits'),
                'limits' => array_map(fn (string $id): string => app(Strings::class)->get($id), self::LIMITS),
            ],
            'releases' => $admin ? $this->releases(app()->getLocale()) : [],
            // The endorsement line names the shipped product and its licensor (docs/ux/brand.md).
            'poweredBy' => $brand->current()['poweredBy']
                ? ['product' => config()->string('brand.name'), 'licensor' => config()->string('licensor.short_name')]
                : null,
            'licensor' => $licensor->details(),
            'licenses' => ['program' => 'AGPL-3.0-only', 'commercial' => is_dir(base_path('ee/modules')), 'parts' => $this->parts()],
        ]);
    }

    /**
     * The licenses of what others made and this program holds, from the lists
     * it was built with. They stay in every edition (S-1884).
     *
     * @return list<array{license: string, names: list<string>}>
     */
    private function parts(): array
    {
        $parts = [];
        foreach (['composer.lock' => 'name', 'package-lock.json' => null] as $file => $name) {
            $list = json_decode((string) @file_get_contents(base_path($file)), true);
            foreach (is_array($list) && is_array($list['packages'] ?? null) ? $list['packages'] : [] as $path => $package) {
                // The first one of package-lock.json is this program.
                if (! is_array($package) || $path === '' || ($package['dev'] ?? false) === true || ($package['devOptional'] ?? false) === true) {
                    continue;
                }
                $license = implode(' / ', array_filter((array) ($package['license'] ?? null), is_string(...)));
                $label = $name === null ? (string) preg_replace('#^.*node_modules/#', '', (string) $path) : ($package[$name] ?? null);
                if ($license !== '' && is_string($label)) {
                    $parts[$license][] = $label;
                }
            }
        }
        ksort($parts);

        return array_map(function (string $license, array $names): array {
            sort($names);

            return ['license' => $license, 'names' => array_values(array_unique($names))];
        }, array_keys($parts), $parts);
    }

    /**
     * The release notes of every version (QA-65), newest first, in the
     * language of the user, else English. Our own files, rendered with raw
     * HTML escaped and unsafe links dropped.
     *
     * @return list<array{version: string, html: string}>
     */
    private function releases(string $locale): array
    {
        $releases = [];
        foreach (glob(resource_path('release-notes/*'), GLOB_ONLYDIR) ?: [] as $dir) {
            $file = is_file("{$dir}/{$locale}.md") ? "{$dir}/{$locale}.md" : "{$dir}/en.md";
            if (! is_file($file)) {
                continue;
            }
            $html = Str::markdown((string) file_get_contents($file), ['html_input' => 'escape', 'allow_unsafe_links' => false]);
            $releases[] = ['version' => basename($dir), 'html' => $html];
        }
        usort($releases, fn (array $a, array $b): int => version_compare($b['version'], $a['version']));

        return $releases;
    }
}
