/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mkdirSync, writeFileSync } from 'node:fs';
import { expect, test } from '@playwright/test';
import type { APIRequestContext } from '@playwright/test';
import { confirmWithCode, signIn } from '../e2e/support';

/*
 * Performance budget with 100,000 time entries and 50,000 tasks, 10,000 of
 * them in one project (S-1768), in one tenant: the server
 * answers a page within 300 ms (p95), those of a product (S-1933) within a
 * second, and ten people working at once (far
 * more than 50 users cause) wait at most a second and see no error.
 */

const PAGE_BUDGET = 300;
// The figures of a product are counted from all its tasks, 10,000 here.
const PRODUCT_BUDGET = 1000;
const LOAD_BUDGET = 1000;
const ROUNDS = 20;
// Samples per page, taken in turns over all pages: a short stall of the shared
// runner then costs each page one slow sample instead of several in a row.
const SAMPLES = 40;
const CLIENTS = 10;

const PAGES = [
    '/dashboard',
    '/crm/companies',
    '/crm/companies?search=Customer%201',
    '/projects',
    '/projects/portfolio',
    '/timesheets',
    '/timesheets/utilization',
    '/timesheets/utilization/teams',
    '/timesheets/approvals',
    '/timesheets/periods',
    '/rates',
    '/rates/margin',
    '/service-reports',
    '/invoices',
    '/invoices?show=open',
    '/invoices?page=40',
    '/admin/users',
    '/notifications',
    '/tasks',
    '/tasks?state=open&assignee=me',
    '/tasks?q=backup',
    '/tasks?label=label%203&sort=due',
    '/tasks?view=board',
    '/tasks?view=calendar',
    '/tasks?view=timeline',
    '/search?q=backup',
];

type Result = { path: string; p50: number; p95: number; max: number };

function summary(path: string, times: number[]): Result {
    const sorted = [...times].sort((a, b) => a - b);
    const at = (share: number) =>
        Math.round(sorted[Math.ceil(sorted.length * share) - 1]);

    return { path, p50: at(0.5), p95: at(0.95), max: at(1) };
}

async function timed(request: APIRequestContext, path: string) {
    const start = performance.now();
    const response = await request.get(path, { maxRedirects: 0 });
    await response.body();

    return { ms: performance.now() - start, status: response.status() };
}

test('stays within the performance budget', async ({ page }) => {
    await signIn(page, 'bs');
    // User administration asks for a code.
    await page.goto('/admin/users');
    await confirmWithCode(page, 'bs');
    await page.waitForURL('**/admin/users');
    await page.goto('/projects');
    // A project, not a page beside the list such as the own fields: its address ends with its id.
    let project: string | undefined;
    await expect(async () => {
        const links = await page
            .locator('a[href*="/projects/"]')
            .evaluateAll((all) => all.map((a) => a.getAttribute('href')));
        project = links.find((href) =>
            /\/projects\/[0-9a-z]{26}$/.test(href ?? ''),
        )!;
        expect(project).toBeDefined();
    }).toPass({ timeout: 20_000 });
    // The largest project, by the filter of the tasks.
    await page.goto('/tasks');
    const large = await page
        .locator('option', { hasText: /^\s*Project 1\s*$/ })
        .first()
        .getAttribute('value');
    expect(large).toMatch(/^[0-9a-z]{26}$/);
    const request = page.request;
    // The product with this project, and its release with the longest way.
    await page.goto('/products');
    const product = await page
        .locator('a[href*="/products/"]', { hasText: 'Product 1' })
        .first()
        .getAttribute('href');
    expect(product).toMatch(/^\/products\/[0-9a-z]{26}$/);
    await page.goto(`${product}/releases`);
    const release = await page
        .locator('a[href*="/releases/"]', { hasText: 'Release 0' })
        .first()
        .getAttribute('href');
    const products = [
        '/products',
        '/products/roadmap',
        `${product}`,
        `${product}/goals`,
        `${product}/initiatives`,
        `${product}/backlog`,
        `${product}/releases`,
        new URL(release ?? '', page.url()).pathname,
        `${new URL(release ?? '', page.url()).pathname}/progress`,
    ];
    const paths = [
        ...PAGES,
        new URL(project ?? '', page.url()).pathname,
        `/tasks?project=${large}`,
        `/tasks?project=${large}&view=timeline`,
        `/tasks/projects/${large}/board`,
        `/tasks/projects/${large}/backlog`,
        `/tasks/projects/${large}/reports`,
        ...products,
    ];

    // The first request warms the caches, as any running installation has.
    for (const path of paths) {
        expect((await timed(request, path)).status, path).toBe(200);
    }
    const samples = new Map<string, number[]>(paths.map((p) => [p, []]));
    for (let i = 0; i < SAMPLES; i++) {
        for (const path of paths) {
            const { ms, status } = await timed(request, path);
            expect(status, path).toBe(200);
            samples.get(path)!.push(ms);
        }
    }
    const single = paths.map((path) => summary(path, samples.get(path)!));

    // Ten at once open the pages of daily work, as before; those of a product are measured one by one.
    const daily = paths.filter((path) => !products.includes(path));
    const failures: string[] = [];
    const times: number[] = [];
    await Promise.all(
        Array.from({ length: CLIENTS }, async (_, client) => {
            for (let i = 0; i < ROUNDS; i++) {
                const path = daily[(client * 3 + i) % daily.length];
                const { ms, status } = await timed(request, path);
                times.push(ms);
                if (status !== 200) {
                    failures.push(`${path}: ${status}`);
                }
            }
        }),
    );
    const load = summary(`${CLIENTS} at once`, times);

    console.table([...single, load]);
    mkdirSync('test-results', { recursive: true });
    writeFileSync(
        'test-results/performance.json',
        JSON.stringify({ single, load, failures }, null, 2),
    );

    expect(failures).toEqual([]);
    expect(
        single.filter(
            (r) =>
                r.p95 >
                (products.includes(r.path) ? PRODUCT_BUDGET : PAGE_BUDGET),
        ),
    ).toEqual([]);
    expect(load.p95).toBeLessThanOrEqual(LOAD_BUDGET);
});
