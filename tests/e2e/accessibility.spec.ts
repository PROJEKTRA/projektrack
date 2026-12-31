/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import type { CDPSession, Page } from '@playwright/test';
import { BASE_URL } from '../../playwright.config';
import { confirmWithCode, PASSWORD, signIn, USERS } from './support';

/*
 * S-1767: every page a person reaches by links is checked for accessibility
 * (WCAG 2.2 AA) with what the browser brings along: the names of its
 * accessibility tree (4.1.2, 1.1.1) and the colours it paints (contrast,
 * 1.4.3), in light and in dark, also of the windows for a client, a task and
 * an invoice (S-1821). Further dialogs that open by a click and the page that
 * confirms an address are not covered.
 */

test.describe.configure({ timeout: 900_000 });

const HOST = new URL(BASE_URL).host;

/** Roles a person operates: without a name a screen reader can only say "button". */
const NAMED = new Set([
    'button',
    'checkbox',
    'combobox',
    'dialog',
    'image',
    'link',
    'listbox',
    'menuitem',
    'radio',
    'searchbox',
    'slider',
    'spinbutton',
    'switch',
    'tab',
    'textbox',
]);

async function nameless(cdp: CDPSession): Promise<string[]> {
    const { nodes } = await cdp.send('Accessibility.getFullAXTree');
    const problems: string[] = [];

    for (const node of nodes) {
        const role = String(node.role?.value ?? '');

        if (
            node.ignored ||
            !NAMED.has(role) ||
            String(node.name?.value ?? '').trim() !== '' ||
            node.backendDOMNodeId === undefined
        ) {
            continue;
        }
        const { outerHTML } = await cdp.send('DOM.getOuterHTML', {
            backendNodeId: node.backendDOMNodeId,
        });
        problems.push(`${role} without a name: ${outerHTML.slice(0, 160)}`);
    }

    return problems;
}

/**
 * Text against the colours behind it, both themes. The browser resolves every
 * notation of a colour; text on a picture or a gradient is left out, and so
 * are switched-off controls, which WCAG exempts.
 */
const contrast = (page: Page): Promise<string[]> =>
    page.evaluate(() => {
        type Colour = [number, number, number, number];
        const canvas = document.createElement('canvas');
        canvas.width = canvas.height = 1;
        const pen = canvas.getContext('2d', { willReadFrequently: true })!;
        const known = new Map<string, Colour>();
        const colour = (css: string): Colour => {
            if (!known.has(css)) {
                pen.clearRect(0, 0, 1, 1);
                pen.fillStyle = css;
                pen.fillRect(0, 0, 1, 1);
                const [r, g, b, a] = pen.getImageData(0, 0, 1, 1).data;
                known.set(css, [r, g, b, a / 255]);
            }

            return known.get(css)!;
        };
        const over = (top: Colour, below: Colour): Colour => [
            ...([0, 1, 2].map(
                (i) => top[i] * top[3] + below[i] * (1 - top[3]),
            ) as [number, number, number]),
            1,
        ];
        const light = (c: Colour): number =>
            [0.2126, 0.7152, 0.0722].reduce((sum, share, i) => {
                const v = c[i] / 255;

                return (
                    sum +
                    share *
                        (v <= 0.04045
                            ? v / 12.92
                            : ((v + 0.055) / 1.055) ** 2.4)
                );
            }, 0);
        const problems: string[] = [];
        // Colours that still move would be measured halfway.
        const still = new CSSStyleSheet();
        still.replaceSync(
            '*,*::before,*::after{transition:none!important;animation:none!important}',
        );
        document.adoptedStyleSheets = [...document.adoptedStyleSheets, still];
        const before = document.documentElement.classList.contains('dark');

        for (const dark of [false, true]) {
            document.documentElement.classList.toggle('dark', dark);
            const texts: [string, Element, string][] = [];
            const walk = document.createTreeWalker(
                document.body,
                NodeFilter.SHOW_TEXT,
            );

            while (walk.nextNode()) {
                const e = walk.currentNode.parentElement!;
                const style = getComputedStyle(e);
                texts.push([
                    walk.currentNode.textContent?.trim() ?? '',
                    e,
                    e instanceof SVGElement ? style.fill : style.color,
                ]);
            }

            // What stands in a field is no text of the page.
            for (const e of document.querySelectorAll<
                HTMLInputElement | HTMLTextAreaElement
            >(
                'input:not([type=checkbox],[type=radio],[type=file],[type=hidden],[type=color],[type=range]),textarea',
            )) {
                texts.push(
                    [e.value, e, getComputedStyle(e).color],
                    [
                        e.value === '' ? e.placeholder : '',
                        e,
                        getComputedStyle(e, '::placeholder').color,
                    ],
                );
            }

            for (const [text, e, css] of texts) {
                const style = getComputedStyle(e);

                if (
                    text === '' ||
                    !e.checkVisibility({
                        opacityProperty: true,
                        visibilityProperty: true,
                    }) ||
                    e.closest(
                        '.sr-only,:disabled,[aria-disabled="true"],[data-disabled]',
                    )
                ) {
                    continue;
                }
                const layers: Colour[] = [];
                let opacity = 1;
                let picture = false;

                for (
                    let at: Element | null = e;
                    at !== null;
                    at = at.parentElement
                ) {
                    const s = getComputedStyle(at);
                    opacity *= Number(s.opacity);
                    picture ||= s.backgroundImage !== 'none';
                    const c = colour(s.backgroundColor);

                    if (c[3] > 0) {
                        layers.push(c);
                    }
                    if (c[3] === 1) {
                        break;
                    }
                }
                if (picture) {
                    continue;
                }
                const back = layers.reduceRight<Colour>(
                    (below, top) => over(top, below),
                    [255, 255, 255, 1],
                );
                const ink = colour(css);
                const front = over(
                    [ink[0], ink[1], ink[2], ink[3] * opacity],
                    back,
                );
                const [a, b] = [light(front), light(back)].sort(
                    (x, y) => y - x,
                );
                const ratio = (a + 0.05) / (b + 0.05);
                const size = parseFloat(style.fontSize);
                const large =
                    size >= 24 ||
                    (size >= 18.66 && Number(style.fontWeight) >= 700);

                if (ratio < (large ? 3 : 4.5)) {
                    problems.push(
                        `${dark ? 'dark' : 'light'}: contrast ${ratio.toFixed(2)} of "${text.slice(0, 40)}" (${e.tagName.toLowerCase()}.${(e.getAttribute('class') ?? '').slice(0, 80)})`,
                    );
                }
            }
        }
        document.documentElement.classList.toggle('dark', before);

        return problems;
    });

const structure = (page: Page): Promise<string[]> =>
    page.evaluate(() => {
        const problems: string[] = [];
        const shown = (e: Element): boolean =>
            e.getClientRects().length > 0 &&
            e.closest('[aria-hidden="true"]') === null;
        const mains = [...document.querySelectorAll('main')].filter(shown);
        const levels = [...document.querySelectorAll('h1,h2,h3,h4,h5,h6')]
            .filter(shown)
            .map((h) => ({
                level: Number(h.tagName[1]),
                text: h.textContent?.trim() ?? '',
            }));

        if (document.documentElement.lang === '') {
            problems.push('no language');
        }
        if (mains.length !== 1) {
            problems.push(`${mains.length} main areas`);
        }
        if (levels.filter((h) => h.level === 1).length !== 1) {
            problems.push(
                `${levels.filter((h) => h.level === 1).length} first headings`,
            );
        }
        levels.forEach((h, i) => {
            if (i > 0 && h.level > levels[i - 1].level + 1) {
                problems.push(
                    `heading "${h.text}" jumps from ${levels[i - 1].level} to ${h.level}`,
                );
            }
        });
        const ids = [...document.querySelectorAll('[id]')].map((e) => e.id);
        const twice = ids.filter((id, i) => ids.indexOf(id) !== i);

        if (twice.length > 0) {
            problems.push(`the same id twice: ${[...new Set(twice)]}`);
        }

        return problems;
    });

async function check(page: Page, path: string): Promise<string[]> {
    const cdp = await page.context().newCDPSession(page);
    await cdp.send('DOM.enable');
    await cdp.send('Accessibility.enable');
    const problems = [
        ...(await structure(page)),
        ...(await nameless(cdp)),
        ...(await contrast(page)),
    ];
    await cdp.detach();

    return [...new Set(problems)].map((p) => `${path}: ${p}`);
}

test('the check finds what it is there for', async ({ page }) => {
    await page.setContent(
        '<main><h1>Page</h1><h3>Jump</h3><button><svg></svg></button><input><p style="color:#aaa;background:#fff">Pale</p><p>Fine</p><button>Named</button><input aria-label="a" placeholder="Hint" style="background:#fff"><input aria-label="b" value="Typed" style="color:#ccc;background:#fff"><svg><text y="20" fill="#ccc">Drawn</text></svg><p style="background:#fff;color:#000" class="night">Night</p></main><style>.dark .night{color:#ddd!important}input::placeholder{color:#bbb}</style>',
    );
    const problems = (await check(page, 'x')).join('\n');

    expect(problems).toContain('no language');
    expect(problems).toContain('jumps from 1 to 3');
    expect(problems).toContain('button without a name');
    expect(problems).toContain('textbox without a name');
    expect(problems).toMatch(/light: contrast 2\.\d+ of "Pale"/);
    expect(problems).toMatch(/light: contrast 1\.\d+ of "Hint"/);
    expect(problems).toMatch(/light: contrast 1\.\d+ of "Typed"/);
    expect(problems).toMatch(/light: contrast 1\.\d+ of "Drawn"/);
    expect(problems).toMatch(/dark: contrast 1\.\d+ of "Night"/);
    expect(problems).not.toMatch(/light: contrast .*"Night"/);
    expect(problems.match(/without a name/g)).toHaveLength(2);
});

test('pages before the sign-in are accessible', async ({ page }) => {
    const problems: string[] = [];

    // The links are those of E2eSeeder::SHARED: a quote, and one that asks for its password.
    const link = (name: string) => `/s/shl_e2e${name}${'x'.repeat(36)}`;

    for (const [path, status] of [
        ['/login', 200],
        ['/forgot-password', 200],
        ['/reset-password/abc?email=a%40example.test', 200],
        [link('open'), 200],
        [link('lock'), 200],
        ['/does-not-exist', 404],
    ] as const) {
        expect((await page.goto(path))?.status(), path).toBe(status);
        await page.waitForLoadState('networkidle');
        problems.push(...(await check(page, path)));
    }

    // The question for the code, after the password.
    await page.goto('/login');
    await page.locator('#email').fill(USERS.access.email);
    await page.locator('#password').fill(PASSWORD);
    await page.getByTestId('login-button').click();
    await page.waitForURL('**/two-factor-challenge');
    await page.waitForLoadState('networkidle');
    problems.push(...(await check(page, 'two-factor-challenge')));

    expect(problems).toEqual([]);
});

test('every page behind the sign-in is accessible', async ({ page }) => {
    await signIn(page, 'access');
    // Some pages ask for a code once although the sign-in had one: this opens them all (S-2150).
    await page.goto('/settings/security');
    await confirmWithCode(page, 'access');
    await page.waitForURL('**/settings/security');

    // One page of each kind: the ids do not matter, of the query only the view.
    const seen = new Set<string>();
    const problems: string[] = [];
    let checked = 0;
    let frontier = [
        '/dashboard',
        ...['board', 'calendar', 'timeline'].map((v) => `/tasks?view=${v}`),
    ];

    for (let depth = 0; depth < 4; depth++) {
        const next: string[] = [];

        for (const path of frontier) {
            const kind = path
                .split('?')[0]
                .replace(/\/[0-9a-z]{26}(?=\/|$)/g, '/{id}')
                .replace(/\/\d[\d-]*(?=\/|$)/g, '/{n}')
                .concat(/[?&](view=\w+)/.exec(path)?.[1] ?? '');

            if (
                seen.has(kind) ||
                /\/(export|design-sample|logout|pdf|xml|download)(\/|$)|^\/(files|brand)\//.test(
                    kind,
                )
            ) {
                continue;
            }
            seen.add(kind);
            const response = await page.goto(path).catch(() => null);

            // A download is no page.
            if (!response?.headers()['content-type']?.includes('text/html')) {
                continue;
            }
            // An error page is clean too.
            if (!response.ok()) {
                problems.push(`${path}: answers ${response.status()}`);

                continue;
            }
            await page.waitForLoadState('networkidle');
            problems.push(...(await check(page, kind)));
            checked++;
            next.push(
                ...(await page
                    .locator('a[href]')
                    .evaluateAll((all) =>
                        all.map((a) => (a as HTMLAnchorElement).href),
                    )),
            );
        }
        frontier = next
            .map((href) => new URL(href))
            .filter((url) => url.host === HOST)
            .map((url) => url.pathname + url.search);
    }

    // Windows that a click opens. What lies behind them is hidden, so only names and colours count.
    const cdp = await page.context().newCDPSession(page);
    for (const [path, button] of [
        ['/crm/companies', 'new-company'],
        ['/tasks', 'new-task'],
        ['/invoices', 'new-invoice'],
    ] as const) {
        await page.goto(path);
        await page.getByTestId(button).click();
        const window = page.getByRole('dialog').first();
        await expect(window).toBeVisible();
        await page.waitForLoadState('networkidle');
        await window.evaluate((e) =>
            Promise.all(e.getAnimations().map((a) => a.finished)),
        );
        problems.push(
            ...[...(await nameless(cdp)), ...(await contrast(page))].map(
                (p) => `${button}: ${p}`,
            ),
        );
    }
    await cdp.detach();

    console.log(`${checked} kinds of pages checked`);
    expect(checked).toBeGreaterThan(40);
    expect(problems).toEqual([]);
});
