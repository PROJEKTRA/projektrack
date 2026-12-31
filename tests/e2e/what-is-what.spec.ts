/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mkdirSync } from 'node:fs';
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import {
    business,
    confirmWithCode,
    lowControls,
    sideways,
    signIn,
} from './support';

// What is what (S-2115 to S-2117): the question mark beside the title of the main pages, the guide behind it and the
// hints, on a tablet upright and sideways, from left to right and from right to left.
test.use({
    viewport: { width: 768, height: 1024 },
    hasTouch: true,
    actionTimeout: 60_000,
});

const SHOTS = 'test-results/zz-what';
const MODULES = [
    'einvoice_inbound',
    'product',
    'servicedesk',
    'signoff',
    'dunning',
];
const LISTS = [
    'crm/companies',
    'quotes',
    'projects',
    'tasks',
    'service-desk',
    'products',
    'timesheets',
    'expenses',
    'service-reports',
    'signoffs',
    'invoices',
    'incoming-invoices',
    'dunning',
    'rates',
];

test.beforeEach(() => {
    business(true, MODULES);
    mkdirSync(SHOTS, { recursive: true });
});
test.afterEach(() => business(false, MODULES));

/** The box of this page: opened, inside the screen, on the side where the title begins, and closed again. */
async function look(page: Page, shot: string, rtl: boolean): Promise<void> {
    const mark = page.locator('header').getByTestId('what');
    const box = page.getByTestId('what-box');

    for (const [width, height] of [
        [1024, 768],
        [768, 1024],
    ]) {
        await page.setViewportSize({ width, height });
        await expect(mark).toBeVisible();
        // Both at the same moment: the menu beside them may still be moving.
        const [title, at] = await page.evaluate(() =>
            ['h1', 'header [data-test="what"]'].map((selector) => {
                const { x, y, width, height } = document
                    .querySelector(selector)!
                    .getBoundingClientRect();

                return { x, y, width, height };
            }),
        );
        // In the line of the title, behind its end.
        expect.soft(at.y, shot).toBeGreaterThanOrEqual(title.y - 8);
        expect
            .soft(at.y + at.height, shot)
            .toBeLessThanOrEqual(title.y + title.height + 8);
        expect.soft(at.x > title.x, shot).toBe(!rtl);
        await mark.click();
        await expect(box).toBeVisible();
        const shown = (await box.boundingBox())!;
        expect.soft(shown.x, shot).toBeGreaterThanOrEqual(0);
        expect.soft(shown.x + shown.width, shot).toBeLessThanOrEqual(width);
        expect.soft(shown.y + shown.height, shot).toBeLessThanOrEqual(height);
        expect.soft(await lowControls(box), shot).toEqual([]);
        await page.screenshot({ path: `${SHOTS}/${shot}-${width}.png` });
        await page.keyboard.press('Escape');
        await expect(box).toHaveCount(0);
        expect.soft(await sideways(page), shot).toBeLessThanOrEqual(0);
    }
}

/** A hint inside an open window. */
async function hint(page: Page, field: string, shot: string): Promise<void> {
    await page
        .getByRole('dialog')
        .locator('div')
        .filter({ has: page.locator(`[name="${field}"]`) })
        .last()
        .getByTestId('hint')
        .click();
    await expect(page.getByTestId('hint-text')).toBeVisible();
    await page.screenshot({ path: `${SHOTS}/${shot}.png` });
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('hint-text')).toHaveCount(0);
    // The window it stands in stays open.
    await expect(page.getByRole('dialog')).toBeVisible();
}

async function lists(
    page: Page,
    locale: 'bs' | 'ar',
    names = LISTS,
): Promise<void> {
    for (const list of names) {
        await page.goto(`/${list}`);
        await look(
            page,
            `${locale}-${list.replace('/', '-')}`,
            locale === 'ar',
        );
    }

    // A client, a project with its contracts, and a quote.
    for (const list of ['crm/companies', 'projects', 'quotes']) {
        await page.goto(`/${list}`);
        await page.locator('main tbody a').first().click();
        await page.waitForURL(new RegExp(`/${list}/\\w+`));
        await look(
            page,
            `${locale}-${list.replace('/', '-')}-one`,
            locale === 'ar',
        );

        if (list === 'projects') {
            const contract = page.getByTestId('what').last();
            await contract.scrollIntoViewIfNeeded();
            await contract.click();
            await page.screenshot({
                path: `${SHOTS}/${locale}-contract-768.png`,
            });
            await page.keyboard.press('Escape');
        }
    }
}

test('what a thing is, beside its title, in the guide and where two are mixed up', async ({
    page,
}) => {
    test.setTimeout(900_000);
    await signIn(page, 'what');

    // By keyboard: open, close with Escape and stand where one was, then on to the chapter of the guide.
    await page.goto('/quotes');
    const mark = page.locator('header').getByTestId('what');
    await expect(mark).toHaveAccessibleName('Objašnjenje: Ponuda');
    await mark.focus();
    await page.keyboard.press('Enter');
    await expect(page.getByTestId('what-box')).toContainText(
        'Ponuda kaže šta biste uradili',
    );
    await expect(page.getByTestId('what-more')).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(mark).toBeFocused();
    await page.keyboard.press('Enter');
    await page.keyboard.press('Enter');
    const topics = page.getByTestId('help-topic');
    await expect(topics.first()).toContainText('Šta je ponuda?');
    await page.screenshot({ path: `${SHOTS}/bs-help-768.png` });
    await page.getByTestId('help-search').fill('storno');
    await expect(
        page.getByTestId('help-panel').locator('summary', {
            hasText: 'Šta je djelimični storno?',
        }),
    ).toBeVisible();
    await page.keyboard.press('Escape');

    // The other way in: the question mark of the program begins with the same chapter.
    await page.getByTestId('help').click();
    await expect(topics.first()).toContainText('Šta je ponuda?');
    await page.keyboard.press('Escape');

    await lists(page, 'bs');

    await page.goto('/quotes');
    await page.getByTestId('new-quote').click();
    await hint(page, 'company_id', 'bs-hint-client-768');
    await page.goto('/expenses');
    await page.getByTestId('new-expense').click();
    await hint(page, 'receipt', 'bs-hint-receipt-768');
    await page.goto('/projects');
    await page.locator('main tbody a').first().click();
    await page.getByTestId('new-contract').click();
    await hint(page, 'contract_type', 'bs-hint-contract-768');

    // An issued invoice, where a cancellation and a credit note are told apart.
    await page.goto('/invoices');
    await page.getByTestId('new-invoice').first().click();
    await page.getByTestId('kind-free').click();
    const field = (name: string) =>
        page.getByRole('dialog').locator(`[name="${name}"]`);
    await page
        .getByRole('dialog')
        .getByRole('button', { name: 'Dodaj stavku' })
        .click();
    await field('lines.0.description').fill('Postavljanje mreže');
    await field('lines.0.quantity').fill('20');
    await field('lines.0.unit_price').fill('80');
    await page.getByTestId('dialog-save').click();
    await expect(page.getByTestId('gross')).toContainText(/1[.,]?872[.,]00/);
    await page.getByTestId('draft-fiscal').click();
    await field('fiscal_reference').fill('BF-E2E-WHAT');
    await page.getByTestId('dialog-save').click();
    await page.getByTestId('finalize').click();
    await confirmWithCode(page, 'what');
    await page.getByTestId('finalize').click();
    await page.getByTestId('dialog-save').click();
    await expect(page.getByTestId('cancel-invoice')).toBeVisible();
    await look(page, 'bs-invoices-one', false);
    await page.getByTestId('hint').last().click();
    await expect(page.getByTestId('hint-text')).toContainText(
        'Storno je za fakturu koju nije trebalo izdati',
    );
    await page.screenshot({ path: `${SHOTS}/bs-hint-cancel-768.png` });
});

test('the same from right to left', async ({ page }) => {
    test.setTimeout(900_000);
    await signIn(page, 'whatar');
    await lists(page, 'ar', ['quotes', 'tasks']);
    await page.goto('/quotes');
    await page.getByTestId('new-quote').click();
    await hint(page, 'company_id', 'ar-hint-client-768');
    await page.goto('/expenses');
    await page.getByTestId('new-expense').click();
    await hint(page, 'receipt', 'ar-hint-receipt-768');
});
