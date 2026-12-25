/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { readFileSync } from 'node:fs';
import { beforeEach, expect, it } from 'vitest';

const code = readFileSync('resources/js/docs-search.js', 'utf8');

function type(word: string): string[] {
    const field = document.querySelector('input')!;
    field.dispatchEvent(new Event('focus'));
    document
        .querySelector<HTMLScriptElement>('script[src="search-index.js"]')
        ?.onload?.(new Event('load'));
    field.value = word;
    field.dispatchEvent(new Event('input'));

    return [...document.querySelectorAll('li')].map((li) => li.textContent);
}

beforeEach(() => {
    document.head.innerHTML = '';
    document.body.innerHTML =
        '<form data-docs-search hidden><input><ul></ul><p hidden>none</p><p data-more hidden>more</p></form>';
    Object.assign(window, {
        docsIndex: [
            ['a.html#c1', 'Vodič', 'Izrada', 'Backup i <b>račun</b> firme'],
            ['a.html#c2', 'Vodič', 'Đačka kartica', 'Straße'],
            ['b.html#c1', 'Server', 'Backup', 'Svaku noć'],
        ],
    });
    new Function(code)();
});

it('appears only with the script, and loads the chapters with the first use', () => {
    expect(document.querySelector('form')!.hidden).toBe(false);
    expect(document.querySelector('script')).toBeNull();
});

it('finds the chapters with every word, those that are about it first', () => {
    expect(type('backup')).toEqual(['Backup (Server)', 'Izrada (Vodič)']);
    expect(document.querySelector('a')!.getAttribute('href')).toBe('b.html#c1');
    expect(type('backup firme')).toEqual(['Izrada (Vodič)']);
    expect(type(' ')).toEqual([]);
});

it('says when there are more than it shows', () => {
    const more = document.querySelector<HTMLElement>('[data-more]')!;
    Object.assign(window, {
        docsIndex: Array.from({ length: 31 }, (_, i) => [
            `a.html#c${i}`,
            'Vodič',
            `Poglavlje ${i}`,
            i === 0 ? 'jedno' : '',
        ]),
    });
    expect(type('poglavlje')).toHaveLength(30);
    expect(more.hidden).toBe(false);
    expect(type('jedno')).toHaveLength(1);
    expect(more.hidden).toBe(true);
});

it('finds letters without their marks and says when there is nothing', () => {
    const none = document.querySelector('p')!;
    expect(type('RACUN')).toEqual(['Izrada (Vodič)']);
    expect(type('dacka strasse')).toEqual(['Đačka kartica (Vodič)']);
    expect(none.hidden).toBe(true);
    expect(type('xyz')).toEqual([]);
    expect(none.hidden).toBe(false);
});
