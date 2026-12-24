/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { business, lowControls, lowestLink, sideways, signIn } from './support';

// S-1748, S-1749 and S-1754: supplier invoices on a tablet. Synthetic data only, with a public example IBAN.
// The module is commercial: license and module are on for these tests only.
test.use({
    viewport: { width: 1024, height: 768 },
    hasTouch: true,
    isMobile: true,
});
test.beforeEach(() => business(true));
test.afterEach(() => business(false));

const SHOTS = 'test-results/zz-0-18';
const PDF = Buffer.from(
    '%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n',
);

/** YYYY-MM-DD, so many days ago. */
const ago = (days: number): string =>
    new Date(Date.now() - days * 86_400_000).toISOString().slice(0, 10);

/** The same day as a person in Bosnia and Herzegovina reads it. */
function read(day: string): RegExp {
    const [year, month, date] = day.split('-').map(Number);

    return new RegExp(`\\b0?${date}\\.\\s*0?${month}\\.\\s*${year}`);
}

/** The day as the statement of the bank writes it. */
const written = (day: string): string => day.split('-').reverse().join('.');

/** Types an invoice of 100.00 and 17.00 tax and ends on its page. */
async function enter(
    page: Page,
    supplier: string,
    number: string,
    file?: Buffer,
): Promise<void> {
    await page.goto('/incoming-invoices');
    await page.getByTestId('manual-open').tap();
    const dialog = page.getByRole('dialog');
    const field = (name: string) => dialog.locator(`[name="${name}"]`);
    await field('supplier').fill(supplier);
    await field('number').fill(number);
    await field('issue_date').fill(ago(9));
    await field('due_date').fill(ago(-5));
    await field('net_minor').fill('100,00');
    await field('tax_minor').fill('17,00');
    await field('gross_minor').fill('117,00');
    if (file) {
        await field('file').setInputFiles({
            name: 'racun.pdf',
            mimeType: 'application/pdf',
            buffer: file,
        });
        await expect(page.getByTestId('file-name')).toHaveText('racun.pdf');
        await page.screenshot({ path: `${SHOTS}/supplier-form-1024.png` });
        await page.setViewportSize({ width: 768, height: 1024 });
        expect.soft(await sideways(page), 'form').toBeLessThanOrEqual(0);
        expect.soft(await lowControls(dialog), 'form').toEqual([]);
        await page.screenshot({ path: `${SHOTS}/supplier-form-768.png` });
        await page.setViewportSize({ width: 1024, height: 768 });
    }
    await page.getByTestId('dialog-save').tap();
    await page.waitForURL(/\/incoming-invoices\/[0-9a-z]{26}$/i);
    await expect(
        page.getByRole('heading', { level: 1, name: new RegExp(number) }),
    ).toBeVisible();
}

/** The page as held upright: nothing sticks out sideways and a finger hits every control. */
async function upright(page: Page, name: string): Promise<void> {
    await page.setViewportSize({ width: 768, height: 1024 });
    expect.soft(await sideways(page), name).toBeLessThanOrEqual(0);
    expect
        .soft(
            await lowControls(
                page.locator('div.space-y-6').filter({
                    has: page.getByRole('heading', { level: 1 }),
                }),
            ),
            name,
        )
        .toEqual([]);
    await page.screenshot({
        path: `${SHOTS}/${name}-768.png`,
        fullPage: true,
    });
    await page.setViewportSize({ width: 1024, height: 768 });
}

test('a supplier invoice typed by hand is paid by the bank payment that names it (S-1748, S-1749)', async ({
    page,
}) => {
    test.slow();
    await signIn(page, 'supplier');
    const stamp = Date.now().toString(36).toUpperCase();
    const number = `DOB-${stamp}`;
    const supplier = `E2E Dobavljač ${stamp}`;
    const paidOn = ago(2);

    // Amounts that do not fit are refused at the field, nothing is saved.
    await page.goto('/incoming-invoices');
    await page.getByTestId('manual-open').tap();
    const dialog = page.getByRole('dialog');
    const field = (name: string) => dialog.locator(`[name="${name}"]`);
    await field('supplier').fill(supplier);
    await field('number').fill(number);
    await field('issue_date').fill(ago(9));
    await field('net_minor').fill('100,00');
    await field('tax_minor').fill('17,00');
    await field('gross_minor').fill('118,00');
    await page.getByTestId('dialog-save').tap();
    await expect(field('gross_minor')).toHaveAttribute('aria-invalid', 'true');
    await expect(dialog).toBeVisible();

    await enter(page, supplier, number, PDF);
    const invoice = page.url();
    await expect(page.getByTestId('by-hand')).toBeVisible();
    await expect(page.getByTestId('payment')).toHaveText('Plaćanje otvoreno');
    // The amount is written the Bosnian way, although the browser has no numbers for Bosnian.
    await expect(page.getByText(/117,00\sBAM/).first()).toBeVisible();
    // The file of the invoice is the one that was chosen.
    const original = page.locator(`a[href$="/original"]`);
    await expect(original).toBeVisible();
    const file = await page.request.get((await original.getAttribute('href'))!);
    expect(file.status()).toBe(200);
    expect((await file.body()).equals(PDF)).toBe(true);
    await page.screenshot({
        path: `${SHOTS}/supplier-invoice-open-1024.png`,
        fullPage: true,
    });
    await upright(page, 'supplier-invoice-open');

    // An account of its own: the other specs count the rows of the seeded one.
    await page.goto('/bank');
    await page.getByTestId('new-account').tap();
    await field('name').fill(`E2E isplate ${stamp}`);
    await field('currency').fill('BAM');
    await field('iban').fill('AT61 1904 3002 3457 3201');
    await page.getByTestId('dialog-save').tap();
    await expect(dialog).toBeHidden();
    const account = page.getByRole('link', { name: `E2E isplate ${stamp}` });
    if (await account.isVisible()) {
        await account.tap();
    }
    await expect(
        page.getByRole('heading', { level: 1, name: `E2E isplate ${stamp}` }),
    ).toBeVisible();

    // Two payments of the amount: only the one that names the number is proposed.
    await page.getByTestId('statement-input').setInputFiles({
        name: 'izvod.csv',
        mimeType: 'text/csv',
        buffer: Buffer.from(
            `Datum;Betrag;Zweck;Name\n${written(paidOn)};-117,00;Racun ${number};${supplier}\n${written(ago(3))};-117,00;Bez broja;Neko drugi\n`,
        ),
    });
    const panel = page.getByTestId('csv-panel');
    await panel.locator('[name="reference"]').selectOption('3: Zweck');
    await panel.locator('[name="counterparty"]').selectOption('4: Name');
    await page.getByTestId('csv-go').tap();
    const rows = page.getByTestId('transactions').locator('tbody tr');
    await expect(rows).toHaveCount(2);
    const bill = page.getByTestId('bill');
    await expect(bill).toHaveCount(1);
    await expect(bill).toContainText(number);
    await expect(bill).toContainText(supplier);
    await expect(bill).toContainText(/117[.,]00/);
    await expect(rows.filter({ has: bill })).toContainText(`Racun ${number}`);
    await page.screenshot({
        path: `${SHOTS}/bank-supplier-proposal-1024.png`,
        fullPage: true,
    });
    await upright(page, 'bank-supplier-proposal');

    // Proposed is not paid.
    const other = await page.context().newPage();
    await other.goto(invoice);
    await expect(other.getByTestId('payment')).toHaveText('Plaćanje otvoreno');

    await page.getByTestId('confirm-bill').tap();
    await expect(page.getByTestId('undo-bill')).toBeVisible();
    await expect(bill).toHaveCount(0);
    await page.screenshot({
        path: `${SHOTS}/bank-supplier-paid-1024.png`,
        fullPage: true,
    });

    // Paid on the day of the payment, and the bank alone takes it back.
    await other.reload();
    await expect(other.getByTestId('payment')).toHaveText(
        new RegExp(`Plaćeno ${read(paidOn).source}`),
    );
    await expect(other.getByTestId('mark-paid')).toHaveCount(0);
    await expect(other.getByTestId('undo-paid')).toHaveCount(0);
    await other.screenshot({
        path: `${SHOTS}/supplier-invoice-paid-1024.png`,
        fullPage: true,
    });
    await page.getByTestId('undo-bill').tap();
    await expect(bill).toHaveCount(1);
    await other.reload();
    await expect(other.getByTestId('payment')).toHaveText('Plaćanje otvoreno');
});

test('two open supplier invoices are marked as paid at once from the list (S-1754)', async ({
    page,
}) => {
    test.slow();
    await signIn(page, 'supplierpaid');
    const stamp = Date.now().toString(36).toUpperCase();
    const numbers = ['A', 'B', 'C'].map((letter) => `GOT-${stamp}-${letter}`);
    for (const number of numbers) {
        await enter(page, `E2E Najam ${stamp}`, number);
    }
    const [first, second, third] = numbers;

    await page.goto('/incoming-invoices');
    const row = (number: string) =>
        page.getByRole('row').filter({ hasText: number });
    await expect(page.getByTestId('mark-paid')).toBeDisabled();
    for (const number of [first, second]) {
        await row(number).getByTestId('choose').check();
    }
    await page.screenshot({
        path: `${SHOTS}/supplier-list-chosen-1024.png`,
        fullPage: true,
    });
    await upright(page, 'supplier-list-chosen');
    expect
        .soft(await lowestLink(page), 'supplier invoice')
        .toBeGreaterThanOrEqual(39.5);

    await page.getByTestId('mark-paid').tap();
    const dialog = page.getByRole('dialog');
    const day = ago(1);
    await dialog.locator('[name="paid_on"]').fill(day);
    await dialog.locator('[name="note"]').fill('gotovina');
    const save = page.getByTestId('dialog-save');
    await expect(save).toHaveText('Označi 2 fakture kao plaćene');
    await page.setViewportSize({ width: 768, height: 1024 });
    expect.soft(await sideways(page), 'dialog').toBeLessThanOrEqual(0);
    expect.soft(await lowControls(dialog), 'dialog').toEqual([]);
    await page.screenshot({ path: `${SHOTS}/supplier-pay-768.png` });
    await page.setViewportSize({ width: 1024, height: 768 });
    await page.screenshot({ path: `${SHOTS}/supplier-pay-1024.png` });
    await save.tap();
    await expect(dialog).toBeHidden();

    for (const number of [first, second]) {
        await expect(row(number)).toContainText(
            new RegExp(`Plaćeno ${read(day).source}`),
        );
        await expect(row(number).getByTestId('choose')).toHaveCount(0);
    }
    // The one that was not chosen stays open, and what is chosen next starts empty.
    await expect(row(third)).toContainText('Plaćanje otvoreno');
    await expect(page.getByTestId('mark-paid')).toBeDisabled();
    await page.screenshot({
        path: `${SHOTS}/supplier-list-paid-1024.png`,
        fullPage: true,
    });

    // The server lists only what is open.
    await page.getByTestId('only-open').check();
    await page.waitForURL(/open=1/);
    await expect(row(third)).toBeVisible();
    await expect(row(first)).toHaveCount(0);
    await expect(row(second)).toHaveCount(0);

    // Day and note stay on the invoice; taken back it is open again.
    await page.goto('/incoming-invoices');
    await row(first).getByRole('link', { name: first }).tap();
    await expect(page.getByTestId('payment-note')).toHaveText('gotovina');
    await page.getByTestId('undo-paid').tap();
    await expect(page.getByTestId('payment')).toHaveText('Plaćanje otvoreno');
});
