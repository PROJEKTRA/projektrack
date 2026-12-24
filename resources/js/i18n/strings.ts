/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { IntlMessageFormat } from 'intl-messageformat';
import type { PrimitiveType } from 'intl-messageformat';
import { computed, shallowRef } from 'vue';
import type { ComputedRef } from 'vue';
import { numberLocale } from './formats';

/**
 * Client side of the string system (S-0916, ADR-0005 section 3).
 *
 * The server resolves every identifier through the fallback chain and sends one
 * versioned bundle per chain. This module only formats: the same ICU messages
 * as on the server, with the browser's CLDR plural rules.
 */

export type StringArgs = Record<string, PrimitiveType>;

/** Shared Inertia prop that names the current bundle. */
export type StringsMeta = {
    locale: string;
    dir: 'ltr' | 'rtl';
    url: string;
    version: string;
};

export type StringBundle = {
    locale: string;
    dir: 'ltr' | 'rtl';
    version: string;
    /** Identifier to ICU message, already resolved through the chain. */
    messages: Record<string, string>;
    /** Locale a message came from, only where it differs from `locale` (fallback). */
    sources: Record<string, string>;
    /** Values for reserved arguments such as {brand}. */
    reserved: Record<string, string>;
};

const MISSING = 'core:string_missing';

const bundle = shallowRef<StringBundle | null>(null);
// {brand} for signed-in users, from the page (S-0911); the public bundle never carries the product name.
const brandName = shallowRef<string | null>(null);

/** Use the brand of the current page for {brand}. */
export function setBrand(name: string | null | undefined): void {
    brandName.value = name || null;
}
const formatters = new Map<string, IntlMessageFormat>();
const reported = new Set<string>();
const RTL_LOCALES = new Set(['ar', 'fa', 'xx-rtl']);
let loading: Promise<void> | null = null;
// Reactive: what was rendered meanwhile follows when loading starts and ends.
const loadingUrl = shallowRef<string | null>(null);
let requests = 0;

/** Use a bundle that is already in memory (tests, server-provided data). */
export function useBundle(next: StringBundle): void {
    formatters.clear();
    bundle.value = next;
}

/**
 * Load the bundle named by the shared prop unless it is already active.
 * Bundles are immutable per version, so the browser cache serves repeats.
 */
export function loadStrings(
    meta: StringsMeta | null | undefined,
): Promise<void> {
    if (!meta) {
        return Promise.resolve();
    }

    if (bundle.value?.version === meta.version) {
        // Asked for last: a bundle still on its way must not replace this one.
        requests++;
        loading = null;
        loadingUrl.value = null;

        return Promise.resolve();
    }

    if (loading && loadingUrl.value === meta.url) {
        return loading;
    }

    loadingUrl.value = meta.url;
    // Only the bundle asked for last may win: an older one answering later
    // (the public bundle after sign-in) must not replace it (QA-59).
    const request = ++requests;
    const ask = async (cache: RequestCache): Promise<StringBundle> => {
        const response = await fetch(meta.url, {
            credentials: 'same-origin',
            cache,
            // A background request: the server does not keep the bundle as the page to go back to.
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });

        if (!response.ok) {
            throw new Error(
                `String bundle ${meta.url}: HTTP ${response.status}`,
            );
        }

        return (await response.json()) as StringBundle;
    };
    // Once more, past the cache: without the bundle the page shows no text at all (BL-112).
    loading = ask('default')
        .catch(() => ask('reload'))
        .then((next) => {
            if (request === requests) {
                useBundle(next);
            }
        })
        .finally(() => {
            if (request === requests) {
                loading = null;
                loadingUrl.value = null;
            }
        });

    return loading;
}

function formatter(
    id: string,
    message: string,
    locale: string,
): IntlMessageFormat | null {
    const key = `${locale}\u0000${id}`;
    const cached = formatters.get(key);

    if (cached) {
        return cached;
    }

    try {
        // Pseudo-locales (xx, xx-rtl) use the plural rules of en, like the server.
        const formatLocale = locale.startsWith('xx')
            ? 'en'
            : numberLocale(locale);
        const created = new IntlMessageFormat(
            message,
            formatLocale,
            undefined,
            {
                ignoreTag: true,
            },
        );
        formatters.set(key, created);

        return created;
    } catch (error) {
        report(id, `invalid message: ${String(error)}`);

        return null;
    }
}

function report(id: string, reason: string): void {
    if (import.meta.env.DEV && !reported.has(id)) {
        reported.add(id);
        console.warn(`[strings] ${id}: ${reason}`);
    }
}

/** Whether a message locale is written right to left (own RTL languages included). */
function isRtl(locale: string, current: StringBundle): boolean {
    if (locale === current.locale) {
        return current.dir === 'rtl';
    }

    return RTL_LOCALES.has(locale) || RTL_LOCALES.has(locale.split('-')[0]);
}

/** Wrap arguments in Unicode isolates for right-to-left locales (ADR-0005 section 8). */
function isolate(
    args: StringArgs,
    locale: string,
    current: StringBundle,
): StringArgs {
    if (!isRtl(locale, current)) {
        return args;
    }

    const isolated: StringArgs = {};
    for (const [name, value] of Object.entries(args)) {
        isolated[name] = typeof value === 'string' ? `⁨${value}⁩` : value;
    }

    return isolated;
}

/**
 * Resolve and format a string. Never returns the identifier itself: a string
 * that is missing everywhere shows the "text missing" message instead, or
 * nothing while a newer bundle is on its way.
 */
export function t(id: string, args: StringArgs = {}): string {
    const current = bundle.value;

    if (!current) {
        return '';
    }

    const message = current.messages[id];

    if (message === undefined) {
        // Right after sign-in the module texts are still on their way.
        if (loadingUrl.value) {
            return '';
        }

        report(id, 'not found in any language of the chain');

        return id === MISSING ? '' : t(MISSING);
    }

    const locale = current.sources[id] ?? current.locale;
    const compiled = formatter(id, message, locale);

    if (!compiled) {
        return id === MISSING ? '' : t(MISSING);
    }

    const result = compiled.format({
        ...current.reserved,
        ...(brandName.value ? { brand: brandName.value } : {}),
        ...isolate(args, locale, current),
    });

    return Array.isArray(result) ? result.join('') : String(result);
}

/** True when the identifier exists in the active bundle. */
export function hasString(id: string): boolean {
    return bundle.value?.messages[id] !== undefined;
}

export function useStrings(): {
    t: typeof t;
    locale: ComputedRef<string>;
    dir: ComputedRef<'ltr' | 'rtl'>;
} {
    return {
        t,
        locale: computed(
            () => bundle.value?.locale ?? document.documentElement.lang,
        ),
        dir: computed(() => bundle.value?.dir ?? 'ltr'),
    };
}
