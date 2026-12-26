<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Installation;

use App\I18n\Locales;
use App\I18n\StringCatalog;
use App\I18n\Strings;
use App\I18n\TenantLanguages;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use MessageFormatter;

/**
 * Language and texts of the installer (S-1874). There is no company yet, so
 * the drafts among the languages are offered too, and a sentence can be
 * written while the PHP extension for languages is still missing.
 */
final class InstallerText
{
    public const string COOKIE = 'setup_language';

    private string $locale;

    public function __construct(private readonly Application $app, private readonly StringCatalog $catalog)
    {
        $this->locale = config()->string('i18n.default');
    }

    /** The language chosen on the page, else that of the browser, else the default. */
    public function speak(Request $request): void
    {
        $locales = $this->locales();
        $asked = $request->query('language');
        $kept = $request->cookies->all()[self::COOKIE] ?? null;
        $this->locale = match (true) {
            is_string($asked) && in_array($asked, $locales, true) => $asked,
            is_string($kept) && in_array($kept, $locales, true) => $kept,
            default => $request->getPreferredLanguage($locales) ?? $locales[0],
        };

        // Messages about wrong fields speak it as well, also where it is a draft.
        config(['i18n.locales' => $locales]);
        foreach ([Locales::class, TenantLanguages::class, Strings::class] as $built) {
            $this->app->forgetInstance($built);
        }
        $this->app->setLocale($this->locale);
    }

    /** @return non-empty-list<string> the default first: it is taken when the browser asks for none of them */
    private function locales(): array
    {
        $known = array_filter([...config()->array('i18n.locales'), config('i18n.source'), ...config()->array('i18n.preview')], is_string(...));

        return array_values(array_unique([config()->string('i18n.default'), ...$known]));
    }

    public function locale(): string
    {
        return $this->locale;
    }

    public function direction(): string
    {
        return in_array($this->locale, config()->array('i18n.rtl'), true) ? 'rtl' : 'ltr';
    }

    /** @return array<string, string> each language as it calls itself */
    public function languages(): array
    {
        $names = [];
        foreach ($this->locales() as $locale) {
            $names[$locale] = $this->catalog->message($locale, 'core:installer.language_name') ?? $locale;
        }

        return $names;
    }

    /** A style or script of the installer without its comments: their first one names the maker. */
    public static function asset(string $file): string
    {
        return trim((string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(resource_path($file))));
    }

    /** @param  array<string, string|int>  $args */
    public function get(string $identifier, array $args = []): string
    {
        $message = $this->catalog->message($this->locale, $identifier) ?? $this->catalog->message(config()->string('i18n.source'), $identifier) ?? '';

        return class_exists(MessageFormatter::class)
            ? $this->app->make(Strings::class)->format($identifier, $message, $args, $this->locale) ?? ''
            : self::plain($message, $args);
    }

    /**
     * The sentence without the extension "intl": the general form of a plural and the values in it.
     *
     * @param  array<string, string|int>  $args
     */
    public static function plain(string $message, array $args): string
    {
        foreach ($args as $name => $value) {
            $message = (string) preg_replace_callback('/\{'.$name.', plural,(?:[^{}]|\{[^{}]*\})*other \{([^{}]*)\}\}/', fn (array $form): string => str_replace('#', (string) $value, $form[1]), $message);
            $message = str_replace('{'.$name.'}', (string) $value, $message);
        }

        return $message;
    }
}
