/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import type { Browser, Locator, Page } from '@playwright/test';
import { BASE_URL } from '../../playwright.config';
import { seededVacationDay, signIn } from './support';

// A phone, 375 x 812 with a finger: the key pages fit the width, the menu
// opens as a sheet, controls are at least 24 x 24 CSS px (WCAG 2.2, 2.5.8) and
// a create dialog stays on the screen with its close and save buttons. One user
// signs in once (a code of the authenticator app is accepted only once); every
// test opens its own window with that session. Nothing is saved except one task.
const PHONE = {
    viewport: { width: 375, height: 812 },
    hasTouch: true,
    isMobile: true,
    baseURL: BASE_URL,
    locale: 'en-GB',
    timezoneId: 'UTC',
};
test.use(PHONE);

/** The smallest size of a control that a finger has to hit (WCAG 2.2, 2.5.8). */
const TARGET = 24;

/** Everything that did not fit, by page; a test ends with this list empty. */
const found: string[] = [];

/** Opens a window of the phone with the session of the signed-in user. */
async function phone(browser: Browser, state: unknown): Promise<Page> {
    const context = await browser.newContext({
        ...PHONE,
        storageState: state as never,
    });

    return context.newPage();
}

/** The page reaches past the screen sideways, or a control is cut off at the edge. */
async function overflow(page: Page, scope: string): Promise<string[]> {
    return page.evaluate(
        ([root, width]) => {
            const result: string[] = [];
            const scroll = document.documentElement.scrollWidth - width;
            // The width of the phone, not of the page: a page that is too wide can widen its own viewport.
            const wide = document.documentElement.clientWidth - width;

            if (wide > 0) {
                result.push(`page is ${wide}px wider than the screen`);
            }

            if (scroll > 0) {
                result.push(`page scrolls sideways by ${scroll}px`);
            }

            const name = (e: Element) =>
                `${e.tagName.toLowerCase()}${e.getAttribute('data-test') ? `[${e.getAttribute('data-test')}]` : ''}${e.getAttribute('name') ? `[name=${e.getAttribute('name')}]` : ''}${e.id ? `#${e.id}` : ''} "${(e.getAttribute('aria-label') ?? e.textContent ?? '').trim().slice(0, 30)}"`;
            const out: Element[] = [];

            for (const e of (
                document.querySelector(root as string) ?? document.body
            ).querySelectorAll('*')) {
                if (e.closest('svg') && e.tagName.toLowerCase() !== 'svg') {
                    continue;
                }

                const r = e.getBoundingClientRect();
                const style = getComputedStyle(e);

                if (
                    r.width === 0 ||
                    r.height === 0 ||
                    style.visibility === 'hidden' ||
                    style.position === 'fixed' ||
                    e.closest('.sr-only, [aria-hidden="true"]') ||
                    (r.right <= width + 1 && r.left >= -1)
                ) {
                    continue;
                }

                // Inside a box that scrolls sideways the rest is reachable.
                let boxed = false;

                for (let p = e.parentElement; p; p = p.parentElement) {
                    const o = getComputedStyle(p).overflowX;

                    if (o === 'auto' || o === 'scroll') {
                        boxed = true;
                        break;
                    }
                }

                if (!boxed) {
                    out.push(e);
                }
            }

            // Only the outermost: its children overflow with it.
            for (const e of out) {
                if (!out.some((o) => o !== e && o.contains(e))) {
                    result.push(`${name(e)} reaches past the screen`);
                }
            }

            return result;
        },
        [scope, PHONE.viewport.width] as const,
    );
}

/** Visible, enabled buttons, links and fields smaller than 24 x 24 px; links in running text are exempt. */
async function small(page: Page, scope: string): Promise<string[]> {
    return page.evaluate(
        ([root, min]) => {
            const result: string[] = [];
            const selector =
                'a[href], button, input:not([type="hidden"]), select, textarea, summary, [role="button"], [role="link"], [role="checkbox"], [role="radio"], [role="switch"], [role="tab"], [role="menuitem"], [role="combobox"]';

            for (const e of (
                document.querySelector(root as string) ?? document.body
            ).querySelectorAll(selector)) {
                const r = e.getBoundingClientRect();
                const style = getComputedStyle(e);

                if (
                    r.width === 0 ||
                    r.height === 0 ||
                    style.visibility === 'hidden' ||
                    (e as HTMLButtonElement).disabled ||
                    e.getAttribute('aria-hidden') === 'true' ||
                    e.getAttribute('aria-disabled') === 'true' ||
                    e.closest('[inert], [hidden], .sr-only')
                ) {
                    continue;
                }

                // A link in a sentence is exempt (WCAG 2.2, 2.5.8, inline).
                const parent = e.parentElement;

                if (
                    e.tagName === 'A' &&
                    style.display === 'inline' &&
                    parent &&
                    (parent.textContent ?? '').trim().length >
                        (e.textContent ?? '').trim().length + 3
                ) {
                    continue;
                }

                if (
                    r.width < (min as number) - 0.5 ||
                    r.height < (min as number) - 0.5
                ) {
                    result.push(
                        `${e.tagName.toLowerCase()}${e.getAttribute('data-test') ? `[${e.getAttribute('data-test')}]` : ''}${e.getAttribute('name') ? `[name=${e.getAttribute('name')}]` : ''}${e.getAttribute('type') ? `[type=${e.getAttribute('type')}]` : ''} "${(e.getAttribute('aria-label') ?? e.textContent ?? '').trim().slice(0, 30)}" is ${Math.round(r.width)} x ${Math.round(r.height)}`,
                    );
                }
            }

            return result;
        },
        [scope, TARGET] as const,
    );
}

/** Waits until an element stopped moving (the slide or zoom animation is over), so it is measured at rest. */
async function atRest(element: Locator): Promise<void> {
    let last = '';
    let still = 0;

    await expect
        .poll(
            async () => {
                const box = JSON.stringify(await element.boundingBox());
                still = box === last ? still + 1 : 0;
                last = box;

                return still;
            },
            { intervals: [100], timeout: 10_000 },
        )
        .toBeGreaterThanOrEqual(3);
}

/** The three checks of a page (or of a part of it): width, edges, size of controls. */
async function fits(page: Page, label: string, scope = 'body'): Promise<void> {
    for (const line of await overflow(page, scope)) {
        found.push(`${label}: ${line}`);
    }

    for (const line of await small(page, scope)) {
        found.push(`${label}: ${line}`);
    }
}

/** The sheet of the menu opens, and a link in it takes to another page and closes it. */
async function menu(page: Page, href: string): Promise<void> {
    const trigger = page.locator('[data-sidebar="trigger"]');
    await expect(trigger).toBeVisible();
    await trigger.click();
    const sheet = page.locator('[data-mobile="true"]');
    await expect(sheet).toBeVisible();
    // The sheet slides in; it is measured at rest.
    await atRest(sheet);

    const box = (await sheet.boundingBox())!;
    expect(box.x).toBeGreaterThanOrEqual(-1);
    expect(box.x + box.width).toBeLessThanOrEqual(375 + 1);
    // The areas of the menu are folded; all open, then the controls are measured.
    const folded = sheet.locator(
        '[aria-expanded="false"][data-test^="nav-group-"]',
    );

    while ((await folded.count()) > 0) {
        await folded.first().click();
    }

    await fits(page, 'menu', '[data-mobile="true"]');

    const target = sheet.locator(`a[href$="${href}"]`).first();
    await expect(target).toBeVisible();
    await target.click();
    await expect(page).toHaveURL(new RegExp(`${href}$`));

    // Left open, the sheet would cover the page that was just chosen.
    const closed = await expect(sheet)
        .toBeHidden({ timeout: 5_000 })
        .then(() => true)
        .catch(() => false);

    if (!closed) {
        found.push('menu: the sheet stays open after a link was followed');
        await page.keyboard.press('Escape');
    }
}

/**
 * A create dialog opens within the screen with its close, cancel and save
 * buttons; a long form scrolls inside. Cancelled at the end, nothing is saved.
 */
async function dialog(
    page: Page,
    label: string,
    open: () => Promise<void>,
): Promise<void> {
    await open();
    const content = page.locator('[data-slot="dialog-content"]');
    await expect(content).toBeVisible();
    // The opening animation (zoom) has to be over before it is measured.
    await atRest(content);

    const view = page.viewportSize()!;

    for (const selector of [
        ':scope',
        '[data-slot="dialog-close"]',
        '[data-test="dialog-save"]',
    ]) {
        const e = content.locator(selector).first();
        await e.scrollIntoViewIfNeeded();
        const r = (await e.boundingBox())!;

        if (
            r.x < -1 ||
            r.y < -1 ||
            r.x + r.width > view.width + 1 ||
            r.y + r.height > view.height + 1
        ) {
            found.push(
                `${label}: ${selector} is outside the screen (${Math.round(r.x)}, ${Math.round(r.y)}, ${Math.round(r.width)} x ${Math.round(r.height)})`,
            );
        }
    }

    await fits(page, label, '[data-slot="dialog-content"]');

    await page.keyboard.press('Escape');
    await expect(content).toBeHidden();
}

let state: unknown;

// The user of this spec: an administrator whose code no other spec uses (phone375, E2eSeeder).
const WHO = 'phone375' as const;

test.describe.configure({ mode: 'serial' });

test.beforeAll(async ({ browser }) => {
    test.setTimeout(180_000);
    const context = await browser.newContext(PHONE);
    await signIn(await context.newPage(), WHO);
    state = await context.storageState();
    await context.close();
});

test.afterEach(() => {
    // Every page of a test is checked; all that did not fit is listed at once.
    expect(found.splice(0)).toEqual([]);
});

test('the sign-in page fits a phone and a finger can use it', async ({
    browser,
}) => {
    test.slow();
    const context = await browser.newContext(PHONE);
    const page = await context.newPage();
    await page.goto('/login');
    await expect(page.locator('#email')).toBeVisible();
    await page.waitForLoadState('networkidle');

    // The finger rules (pointer: coarse) apply in this window.
    expect(
        await page.evaluate(() => matchMedia('(pointer: coarse)').matches),
    ).toBe(true);
    await fits(page, 'login');
    await context.close();
});

test('the dashboard fits and the menu opens as a sheet with working links', async ({
    browser,
}) => {
    test.slow();
    const page = await phone(browser, state);
    await page.goto('/dashboard');
    await page.waitForLoadState('networkidle');
    await fits(page, 'dashboard');
    await menu(page, '/projects');
    await page.close();
});

test('the project list and a project page fit, and the project dialogs fit', async ({
    browser,
}) => {
    test.slow();
    const page = await phone(browser, state);
    await page.goto('/projects');
    await page.waitForLoadState('networkidle');
    await fits(page, 'projects');
    await dialog(page, 'new project', () =>
        page.getByTestId('new-project').click(),
    );

    await page
        .getByRole('link', { name: /Report project/ })
        .first()
        .click();
    await expect(page).toHaveURL(/\/projects\/[0-9a-z]{26}$/i);
    await page.waitForLoadState('networkidle');
    await fits(page, 'project');
    await dialog(page, 'new package', () =>
        page.getByTestId('new-package').click(),
    );
    await page.close();
});

test('the task list with the panel beside it fits, and the task dialog fits', async ({
    browser,
}) => {
    test.slow();
    const page = await phone(browser, state);
    await page.goto('/projects');
    await page
        .getByRole('link', { name: /Report project/ })
        .first()
        .click();
    await expect(page).toHaveURL(/\/projects\/[0-9a-z]{26}$/i);
    const project = page.url().split('/').pop();

    await page.goto(`/tasks?project=${project}`);
    await page.waitForLoadState('networkidle');
    await fits(page, 'tasks');

    // The one thing saved: a task to open the panel on.
    const title = `Phone task ${Date.now().toString(36)}`;
    await dialog(page, 'new task', () =>
        page.getByRole('button', { name: 'Novi zadatak' }).first().click(),
    );
    await page.getByRole('button', { name: 'Novi zadatak' }).first().click();
    const form = page.locator('[data-slot="dialog-content"]');
    await form.locator('[name="title"]').fill(title);
    await page.getByTestId('dialog-save').click();
    await expect(form).toBeHidden();

    await page.getByRole('link', { name: title }).click();
    await expect(page.getByTestId('task-panel')).toBeVisible();
    await page.waitForLoadState('networkidle');
    await fits(page, 'task panel');
    await fits(page, 'task panel itself', '[data-test="task-panel"]');
    await page.close();
});

test('the timesheet, the day and the calendar fit', async ({ browser }) => {
    test.slow();
    const page = await phone(browser, state);

    for (const path of [
        '/timesheets',
        '/timesheets/day',
        '/timesheets/calendar',
    ]) {
        await page.goto(path);
        await page.waitForLoadState('networkidle');
        await fits(page, path);
    }

    await page.close();
});

test('absences and the team calendar fit, and the absence dialog fits', async ({
    browser,
}) => {
    test.slow();
    const page = await phone(browser, state);
    await page.goto('/absences');
    await page.waitForLoadState('networkidle');
    await fits(page, 'absences');
    await dialog(page, 'new absence', () =>
        page.getByTestId('new-absence').click(),
    );

    // The absence of the seeded calendar is on a day of the month after the seeding; read from the database.
    const month = seededVacationDay().slice(0, 7);

    for (const view of ['', '&view=quarter']) {
        await page.goto(`/absences/team?month=${month}${view}`);
        await page.waitForLoadState('networkidle');
        await fits(page, `team calendar${view}`);
    }

    await page.close();
});

test('the invoice list fits, and the invoice dialog fits', async ({
    browser,
}) => {
    test.slow();
    const page = await phone(browser, state);
    await page.goto('/invoices');
    await page.waitForLoadState('networkidle');
    await fits(page, 'invoices');
    await dialog(page, 'new invoice', async () => {
        await page.getByTestId('new-invoice').click();
        await page.getByTestId('kind-free').click();
    });
    await page.close();
});

test('the profile settings fit', async ({ browser }) => {
    test.slow();
    const page = await phone(browser, state);
    await page.goto('/settings/profile');
    await page.waitForLoadState('networkidle');
    await fits(page, 'profile');
    await page.close();
});
