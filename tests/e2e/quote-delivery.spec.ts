/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { lowestLink, signIn } from './support';

// What follows an accepted quote: order confirmation, delivery notes that move the stock, and the invoice draft in
// one step with the acceptance (S-1720, S-1731, S-1741). Synthetic data only.
test.use({
    viewport: { width: 1024, height: 768 },
    hasTouch: true,
    isMobile: true,
});

const inDialog = (page: Page) => (name: string) =>
    page.getByRole('dialog').locator(`[name="${name}"]`);

/** Writes a quote with the lines that `fill` enters and sends it; ends on its page. */
async function sent(
    page: Page,
    title: string,
    fill: () => Promise<void>,
): Promise<void> {
    await page.goto('/quotes');
    await page.getByTestId('new-quote').tap();
    await inDialog(page)('company_id').selectOption({
        label: 'E2E Customer GmbH',
    });
    await inDialog(page)('title').fill(title);
    await page.getByTestId('dialog-save').tap();
    await page.getByTestId('edit-quote').tap();
    await expect(page.getByTestId('quote-editor')).toBeVisible();
    await fill();
    await page.getByTestId('save-quote').tap();
    await expect(page.getByTestId('quote-editor')).toHaveCount(0);
    await page.getByTestId('send-quote').tap();
    await page.getByTestId('dialog-save').tap();
    await expect(page.getByTestId('decide-quote')).toBeVisible();
}

/** What the catalogue says is in stock of an item. */
async function stock(page: Page, item: string): Promise<string> {
    const other = await page.context().newPage();
    await other.goto('/invoices/catalog');
    const shown = await other
        .getByRole('row')
        .filter({ hasText: item })
        .locator('[data-test^="stock-"]')
        .innerText();
    await other.close();

    return shown.trim();
}

test('an accepted quote is confirmed, delivered in parts from the stock and invoiced in one step (S-1720, S-1731, S-1741)', async ({
    page,
}) => {
    test.setTimeout(300_000);
    await signIn(page, 'delivery');
    const field = inDialog(page);
    const save = page.getByTestId('dialog-save');
    const dialog = page.getByRole('dialog');
    const item = 'E2E Senzor';

    // Ten pieces of an item that keeps a stock.
    await page.goto('/invoices/catalog');
    await page.getByTestId('new-item').tap();
    await field('name').fill(item);
    await field('description').fill('Senzor temperature');
    await field('unit').selectOption('piece');
    await field('unit_price').fill('20');
    await field('currency').fill('BAM');
    await field('locale').fill('en');
    await field('stock_kept').check();
    await save.tap();
    await expect(dialog).toBeHidden();
    await page
        .getByRole('row')
        .filter({ hasText: item })
        .locator('[data-test^="stock-"]')
        .tap();
    await field('quantity').fill('10');
    await save.tap();
    await expect.poll(() => stock(page, item)).toBe('10');

    await sent(page, 'Isporuka senzora', async () => {
        while (await page.getByTestId('remove-line').count()) {
            await page.getByTestId('remove-line').first().tap();
        }
        await page
            .locator('[name="catalog_item"]')
            .selectOption({ label: item });
        await page.locator('[name="lines.0.quantity"]').fill('5');
    });
    await expect(page.getByTestId('quote-totals')).toContainText('100,00');
    await page.getByTestId('decide-quote').tap();
    await field('name').fill('Kupac Test');
    await page.getByTestId('also-invoice').uncheck();
    await save.tap();
    await expect(page.getByTestId('quote-status')).toHaveText('Prihvaćena');

    // One order confirmation with a number of its own.
    await page.getByTestId('quote-confirm').tap();
    await save.tap();
    await expect(page.getByTestId('confirmation-pdf')).toBeVisible();
    await expect(page.getByTestId('quote-confirm')).toHaveCount(0);

    // More than was ordered is refused; three of five go out and leave the stock.
    await page.getByTestId('make-delivery').tap();
    await expect(field('quantities.1')).toHaveValue('5');
    await field('quantities.1').fill('6');
    await save.tap();
    await expect(field('quantities.1')).toHaveAttribute('aria-invalid', 'true');
    await field('quantities.1').fill('3');
    await save.tap();
    await expect(dialog).toBeHidden();
    const taken = page.locator('[data-test^="delivery-cancel-"]');
    await expect(taken).toHaveCount(1);
    expect(await stock(page, item)).toBe('7');

    // The rest is offered next; a note taken back gives the goods back.
    await page.getByTestId('make-delivery').tap();
    await expect(field('quantities.1')).toHaveValue('2');
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await taken.tap();
    await field('reason').fill('Pogresna kolicina');
    await save.tap();
    await expect(dialog).toBeHidden();
    await expect(page.getByTestId('deliveries')).toContainText('Poništena');
    await expect(taken).toHaveCount(0);
    expect(await stock(page, item)).toBe('10');

    // S-1720: who accepted is needed, then acceptance and invoice draft come in one step.
    await sent(page, 'Obuka', async () => {
        if (!(await page.getByTestId('line-0').count())) {
            await page.getByTestId('add-line').tap();
        }
        await page.locator('[name="lines.0.description"]').fill('Obuka');
        await page.locator('[name="lines.0.quantity"]').fill('2');
        await page.locator('[name="lines.0.unit_price"]').fill('100,50');
    });
    const quote = page.url();
    await page.getByTestId('decide-quote').tap();
    await page.getByTestId('also-invoice').check();
    await save.tap();
    await expect(dialog).toBeVisible();
    await expect(page).toHaveURL(quote);
    await field('name').fill('Kupac Test');
    await save.tap();
    await page.waitForURL(/\/invoices\/[0-9a-z]{26}/i);
    await expect(page.getByTestId('gross')).toContainText('235,17');
    // The draft has no number yet; its link in the list is still easy to hit.
    await page.goto('/invoices');
    await expect(
        page.locator('tbody').getByText('Nacrt', { exact: true }).first(),
    ).toBeVisible();
    expect(await lowestLink(page)).toBeGreaterThanOrEqual(39.5);
    await page.goto(quote);
    await expect(page.getByTestId('quote-status')).toHaveText('Prihvaćena');
    await expect(page.getByTestId('quote-invoice-link')).toBeVisible();
});
