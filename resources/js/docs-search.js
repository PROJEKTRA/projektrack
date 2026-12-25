/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/*
 * Search of the documentation website (S-1771), copied there as it is by
 * `projektrack:docs`. The chapters come from search-index.js beside the page,
 * loaded with the first use; nothing is sent anywhere, and the website also
 * works when it is opened from a folder.
 */
(() => {
    const form = document.querySelector('[data-docs-search]');

    if (!form) {
        return;
    }

    const LIMIT = 30;
    const field = form.querySelector('input');
    const list = form.querySelector('ul');
    const none = form.querySelector('p');
    const more = form.querySelector('[data-more]');
    // "racun" finds "račun".
    const plain = (text) =>
        text
            .toLowerCase()
            .normalize('NFD')
            .replace(/\p{M}/gu, '')
            .replace(/đ/g, 'd')
            .replace(/ß/g, 'ss');
    let chapters = null;

    const show = () => {
        const words = plain(field.value).split(/\s+/).filter(Boolean);
        list.replaceChildren();
        none.hidden = more.hidden = true;

        if (!chapters || words.length === 0) {
            return;
        }

        const inTitle = (c) => words.every((w) => c.heading.includes(w));
        const found = chapters.filter((c) =>
            words.every((w) => c.all.includes(w)),
        );
        found.sort((a, b) => Number(inTitle(b)) - Number(inTitle(a)));
        none.hidden = found.length > 0;
        more.hidden = found.length <= LIMIT;

        for (const c of found.slice(0, LIMIT)) {
            const item = document.createElement('li');
            const link = document.createElement('a');
            link.href = c.url;
            link.textContent = c.title;
            item.append(link, ` (${c.page})`);
            list.append(item);
        }
    };

    field.addEventListener(
        'focus',
        () => {
            const script = document.createElement('script');
            script.src = 'search-index.js';
            script.onload = () => {
                chapters = window.docsIndex.map(([url, page, title, text]) => ({
                    url,
                    page,
                    title,
                    heading: plain(title),
                    all: plain(`${title} ${text}`),
                }));
                show();
            };
            document.head.append(script);
        },
        { once: true },
    );
    field.addEventListener('input', show);
    form.addEventListener('submit', (event) => event.preventDefault());
    form.hidden = false;
})();
