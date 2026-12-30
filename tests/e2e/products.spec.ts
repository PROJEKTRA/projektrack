/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mkdirSync } from 'node:fs';
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { business, lowControls, PASSWORD, sideways, signIn } from './support';

// Release 0.35: the way of a product owner from the product over goal, initiative, roadmap and release to the notes,
// an idea, and the roadmap a customer sees by a link; upright, sideways and from right to left.
test.use({
    viewport: { width: 768, height: 1024 },
    hasTouch: true,
    actionTimeout: 60_000,
});

const SHOTS = 'test-results/zz-035';
// Numbers are in the digits of the language.
const ONE = /[1١]/;
const NONE = /[0٠]/;

/** Nothing reaches past the screen, upright and held sideways, and an open window has controls for a finger. */
async function fits(page: Page, shot: string): Promise<void> {
    const dialog = page.getByRole('dialog');

    if ((await dialog.count()) > 0) {
        await page.screenshot({ path: `${SHOTS}/${shot}.png` });
        expect.soft(await lowControls(dialog), shot).toEqual([]);

        return;
    }

    await expect(page.locator('h1').first()).toBeVisible();

    for (const [width, height] of [
        [1024, 768],
        [768, 1024],
    ]) {
        await page.setViewportSize({ width, height });
        await page.screenshot({
            path: `${SHOTS}/${shot}-${width}.png`,
            fullPage: true,
        });
        expect
            .soft(await sideways(page), `${shot} ${width}`)
            .toBeLessThanOrEqual(0);
    }
}

/** Fills the open window by the names of its fields and saves it. */
async function save(
    page: Page,
    values: Record<string, string>,
    shot?: string,
): Promise<void> {
    const dialog = page.getByRole('dialog');

    for (const [name, value] of Object.entries(values)) {
        const field = dialog.locator(`[name="${name}"]`);
        await ((await field.evaluate((e) => e.tagName)) === 'SELECT'
            ? field.selectOption(value)
            : field.fill(value));
    }

    if (shot) {
        await fits(page, shot);
    }

    await page.getByTestId('dialog-save').click();
    await expect(dialog).toHaveCount(0);
}

const day = (more: number): string =>
    new Date(Date.now() + more * 86_400_000).toISOString().slice(0, 10);

/** The product takes ideas of customers: one is marked, a contact supports it and sends another one (S-2071). */
async function customer(
    page: Page,
    product: string,
    as: string,
): Promise<void> {
    await page.getByTestId('mark-outside').click();
    await save(page, { title: 'Tamni izgled' }, `mark-${as}`);
    await page.goto(`${product}/ideas`);
    await page.getByTestId('portal-ideas').click();
    await page.getByTestId('portal-open').click();
    await save(page, {}, `portal-open-${as}`);
    await fits(page, `ideas-open-${as}`);

    const own = await page
        .context()
        .browser()!
        .newContext({
            viewport: { width: 768, height: 1024 },
            hasTouch: true,
        });
    const portal = await own.newPage();
    await portal.goto('/login');
    await portal
        .locator('[name="email"]')
        .fill('e2e-contact@customer.example.test');
    await portal.locator('[name="password"]').fill(PASSWORD);
    await portal.locator('[name="password"]').press('Enter');
    await portal.waitForURL('**/portal');
    await portal.goto('/portal/settings');
    await portal.locator('[name="locale"]').selectOption(as);
    await portal.locator('form button[type="submit"]').first().click();
    await expect(portal.locator('html')).toHaveAttribute('lang', as);
    await portal.locator('nav a[href="/portal/ideas"]').click();
    await expect(portal.getByTestId('ideas')).toContainText('Tamni izgled');
    await expect(portal.locator('body')).not.toContainText('Tamni prikaz');
    await portal.getByTestId('vote').first().click();
    await expect(portal.getByTestId('unvote')).toBeVisible();
    await fits(portal, `portal-ideas-${as}`);
    await portal.getByTestId('write-idea').click();
    const products = portal.locator('[name="product_id"]');

    if ((await products.count()) > 0) {
        await products.selectOption({ label: `Aplikacija ${as}` });
    }

    await portal.locator('[name="title"]').fill(`Izvoz narudžbi ${as}`);
    await portal.locator('[name="description"]').fill('Prepisujemo ih.');
    await fits(portal, `portal-write-${as}`);
    await portal.getByTestId('send-idea').click();
    await portal.waitForURL(/\/portal\/ideas\/[0-9a-z]{26}$/i);
    await expect(portal.locator('h1')).toContainText('Izvoz narudžbi');
    await fits(portal, `portal-idea-${as}`);
    await own.close();

    await page.goto(`${product}/ideas`);
    await expect(page.getByTestId('from')).toContainText('E2E Customer GmbH');
    // Closed again, so that the other walk finds only its own product.
    await page.getByTestId('portal-ideas').click();
    await page.getByTestId('portal-open').click();
    await save(page, {});
}

async function walk(page: Page, as: string, newTask: string): Promise<void> {
    const name = `Aplikacija ${as}`;
    await page.goto('/projects');
    await page.getByTestId('new-project').click();
    await save(page, { name: `Projekat ${as}`, budget_minutes: '60' });
    await expect(page).toHaveURL(/\/projects\/[0-9a-z]{26}$/i);
    const project = page.url().split('/').pop();
    await page.goto(`/tasks?project=${project}`);

    for (const title of [`Prijava ${as}`, `Pretraga ${as}`]) {
        await page.getByRole('button', { name: newTask }).first().click();
        await save(page, { title });
    }

    // The product and the project it is built in.
    await page.goto('/products');
    await fits(page, `products-empty-${as}`);
    await page.getByTestId('create-product').first().click();
    await save(
        page,
        { name, key: `P${as.toUpperCase()}`, measure: 'count' },
        `product-${as}`,
    );
    await expect(page).toHaveURL(/\/products\/[0-9a-z]{26}$/i);
    // The key that was typed, not the proposal with the typed letters behind it.
    await expect(
        page.getByText(`P${as.toUpperCase()}`, { exact: true }),
    ).toBeVisible();
    const product = new URL(page.url()).pathname;
    await page.getByTestId('choose-projects').click();
    await page.getByRole('dialog').getByLabel(`Projekat ${as}`).check();
    await save(page, {});
    await fits(page, `overview-${as}`);

    // A goal, and an initiative for it with its tasks.
    await page.goto(`${product}/goals`);
    await page.getByTestId('create-goal').first().click();
    await save(
        page,
        { title: 'Lakša prijava', starts_on: day(-10), ends_on: day(80) },
        `goal-${as}`,
    );
    await fits(page, `goals-${as}`);
    await page.goto(`${product}/initiatives`);
    await page.getByTestId('create-initiative').first().click();
    await save(
        page,
        {
            title: 'Rad bez mreže',
            starts_on: day(-5),
            ends_on: day(60),
            horizon: 'now',
        },
        `initiative-new-${as}`,
    );
    await expect(page).toHaveURL(/\/initiatives\/[0-9a-z]{26}$/i);
    await page.getByTestId('add-items').click();
    await page
        .getByRole('dialog')
        .getByRole('checkbox', { name: new RegExp(`Prijava ${as}`) })
        .check();
    await save(page, {}, `picker-${as}`);
    await expect(page.getByText(`Prijava ${as}`)).toBeVisible();
    await fits(page, `initiative-${as}`);

    await page.goto(product);
    await expect(page.getByTestId('now-initiatives')).toContainText(
        'Rad bez mreže',
    );
    await fits(page, `overview-full-${as}`);

    // The roadmap: a card moves by the keyboard, without dragging, and by dragging.
    const own = `/products/roadmap?product=${product.split('/').pop()}`;
    await page.goto(own);
    await page.getByTestId('view-columns').click();
    const card = page
        .locator('[data-test^="card-"]')
        .filter({ hasText: 'Rad bez mreže' });
    const total = (horizon: string) =>
        page.locator(`[data-test="total-${horizon}"]`);
    await expect(total('now')).toContainText(ONE);
    await card.getByTestId('move').press('Enter');
    await page.keyboard.press('Enter');
    await expect(total('now')).not.toContainText(ONE);
    await fits(page, `horizons-${as}`);
    await card.dragTo(page.locator('[data-cell$="|now"]'));
    await expect(total('now')).toContainText(ONE);
    await fits(page, `horizons-dragged-${as}`);
    await page.getByTestId('view-time').click();
    await expect(page.getByTestId('gantt')).toBeVisible();
    await fits(page, `time-${as}`);

    // A release with both tasks goes out; what is open goes back to the backlog.
    await page.goto(`${product}/releases`);
    await page.getByTestId('create-release').first().click();
    await save(
        page,
        { name: 'Proljeće', version: '1.0', planned_on: day(20) },
        `release-new-${as}`,
    );
    await expect(page).toHaveURL(/\/releases\/[0-9a-z]{26}$/i);
    const release = new URL(page.url()).pathname;
    await page.getByTestId('add-tasks').click();

    for (const title of ['Prijava', 'Pretraga']) {
        await page
            .getByRole('dialog')
            .getByRole('checkbox', { name: new RegExp(`${title} ${as}`) })
            .check();
    }

    await save(page, {});
    await expect(page.getByText(`Pretraga ${as}`)).toBeVisible();
    await expect(page.getByTestId('burn-table')).toBeVisible();
    await expect(page.getByTestId('release-time')).toBeVisible();
    await expect(page.getByTestId('time-why')).toBeVisible();
    await fits(page, `release-${as}`);
    await page.goto(`${product}/releases`);
    await fits(page, `releases-${as}`);
    await page.goto(`${release}/notes`);
    await page.locator('textarea').fill('Prijava radi i bez mreže.');
    // The other languages have no text yet: the page asks before it goes out without them.
    await page.getByTestId('publish-notes').click();
    await page.getByTestId('publish-partly').click();
    await expect(page.getByTestId('published')).toContainText(
        'Prijava radi i bez mreže.',
    );
    await fits(page, `notes-${as}`);
    await page.goto(`${product}/backlog`);
    await fits(page, `backlog-${as}`);
    await page.getByRole('link', { name: `Projekat ${as}` }).click();
    await expect(page).toHaveURL(/\/backlog\/order\?/);
    await fits(page, `order-${as}`);

    // An idea: written, voted for and answered.
    await page.goto(`${product}/ideas`);
    await page.getByTestId('create-idea').first().click();
    await save(page, { title: 'Tamni prikaz' }, `idea-new-${as}`);
    // The idea comes with the vote of its author, who can take it back.
    const vote = page.locator('[data-test^="vote-"]').first();
    await expect(vote).toContainText(ONE);
    await vote.click();
    await expect(vote).toContainText(NONE);
    await fits(page, `ideas-${as}`);
    await page.getByRole('link', { name: 'Tamni prikaz' }).first().click();
    await page.getByTestId('decide').click();
    await save(
        page,
        { state: 'planned', answer: 'Dolazi u proljeće.' },
        `decide-${as}`,
    );
    await expect(page.getByTestId('answer')).toContainText('Dolazi u proljeće');
    await fits(page, `idea-${as}`);
    await customer(page, product, as);

    // The roadmap for a customer: nothing at first, then what is marked, and gone when it is withdrawn.
    await page.goto(own);
    await page.getByTestId('share').click();
    await expect(page.getByTestId('none-marked')).toBeVisible();
    await page
        .getByTestId('entries')
        .getByRole('checkbox', { name: 'Rad bez mreže' })
        .click();
    await expect(page.getByTestId('preview')).toContainText('Rad bez mreže');
    await page.getByTestId('make-link').click();
    const link = page.getByText(/\/s\/shl_/);
    await expect(link).toBeVisible();
    await fits(page, `shares-${as}`);
    const outside = await page.context().browser()!.newContext();
    const guest = await outside.newPage();
    await guest.goto((await link.innerText()).trim());
    await expect(guest.getByText('Rad bez mreže')).toBeVisible();
    await expect(guest.locator('body')).not.toContainText(name);
    await fits(guest, `shared-${as}`);
    page.once('dialog', (question) => question.accept());
    await page.getByTestId('withdraw').click();
    await expect(page.getByTestId('withdraw')).toHaveCount(0);
    await guest.reload();
    await expect(guest.getByText('Rad bez mreže')).toHaveCount(0);
    await outside.close();
}

test.beforeEach(() => {
    business(true, ['product', 'servicedesk']);
    mkdirSync(SHOTS, { recursive: true });
});
test.afterEach(() => business(false, ['product', 'servicedesk']));

test('a product from its goal to the roadmap of a customer', async ({
    page,
}) => {
    test.setTimeout(480_000);
    await signIn(page, 'p35');
    await walk(page, 'bs', 'Novi zadatak');
});

test('the same way from right to left', async ({ page }) => {
    test.setTimeout(480_000);
    await signIn(page, 'p35ar');
    await walk(page, 'ar', 'مهمة جديدة');
});
