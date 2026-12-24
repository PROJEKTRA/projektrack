/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { signIn } from './support';

// Absences (S-0998), quotes (S-0995 to S-0997) and expenses (S-0999), from entering to the invoice.
// One test, because a code of the authenticator app is accepted only once.
test.setTimeout(180_000);

/** A Wednesday about two months ahead, as YYYY-MM-DD. */
function laterWednesday(): string {
    const day = new Date(Date.now() + 60 * 86_400_000);
    day.setUTCDate(day.getUTCDate() + ((3 - day.getUTCDay() + 7) % 7));

    return day.toISOString().slice(0, 10);
}

const inDialog = (page: Page) => (name: string) =>
    page.getByRole('dialog').locator(`[name="${name}"]`);

test('takes an absence, a quote and an expense to the end', async ({
    page,
    browser,
}) => {
    await signIn(page, 'flow');
    const field = inDialog(page);

    await page.goto('/absences');
    await page.getByTestId('new-absence').click();
    await field('start_date').fill(laterWednesday());
    await field('end_date').fill(laterWednesday());
    await page.getByTestId('dialog-save').click();
    await expect(page.getByRole('dialog')).toBeHidden();

    // A quote of 2 x 100.50 BAM that the customer accepts behind the link.
    await page.goto('/quotes');
    await page.getByTestId('new-quote').click();
    await field('company_id').selectOption({ index: 1 });
    await field('title').fill('Savjetovanje');
    await page.getByTestId('dialog-save').click();
    await page.getByTestId('edit-quote').click();
    if ((await page.getByTestId('line-0').count()) === 0) {
        await page.getByTestId('add-line').click();
    }
    await page.locator('[name="lines.0.description"]').fill('Analiza');
    await page.locator('[name="lines.0.quantity"]').fill('2');
    await page.locator('[name="lines.0.unit_price"]').fill('100,50');
    await page.getByTestId('save-quote').click();
    await expect(page.getByTestId('quote-totals')).toContainText(/201[.,]00/);
    await page.getByTestId('send-quote').click();
    await page.getByTestId('dialog-save').click();
    await page.getByRole('button', { name: 'Napravi link' }).click();
    const link = await page.getByTestId('quote-link').innerText();

    const guest = await (await browser.newContext()).newPage();
    await guest.goto(link.trim());
    await guest.locator('[name="name"]').fill('E2E Customer');
    await guest.getByTestId('accept-quote').click();
    await expect(guest.getByTestId('quote-state')).toBeVisible();
    await guest.context().close();
    await page.reload();
    await expect(page.getByTestId('quote-project')).toBeVisible();

    // 120 km at 0.30 BAM with a receipt: 36.00 BAM.
    await page.goto('/expenses/rates');
    await page.getByTestId('new-rate').click();
    await field('name').fill('Auto');
    await field('rate').fill('0,30');
    await field('valid_from').fill('2026-01-01');
    await page.getByTestId('dialog-save').click();
    await expect(
        page.getByRole('cell', { name: 'Auto', exact: true }),
    ).toBeVisible();
    await page.goto('/expenses');
    await page.getByTestId('new-expense').click();
    await field('description').fill('Posjeta klijentu');
    await field('quantity').fill('120');
    await field('receipt').setInputFiles({
        name: 'racun.png',
        mimeType: 'image/png',
        buffer: Buffer.from(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
            'base64',
        ),
    });
    await page.getByTestId('dialog-save').click();
    await expect(page.getByRole('dialog')).toBeHidden();
    await expect(page.getByText(/36[.,]00/).first()).toBeVisible();
    await page.getByTestId('select-all').check();
    await page.getByTestId('submit-expenses').click();
    await expect(page.getByText('Predano')).toBeVisible();

    // Somebody else approves both and bills the expense.
    const other = await (await browser.newContext()).newPage();
    await signIn(other, 'boss');
    const otherField = inDialog(other);
    await other.goto('/absences/approvals');
    await other.getByTestId('select-all').check();
    await other.getByTestId('approve').click();
    await expect(other.getByTestId('approve')).toBeHidden();
    await other.goto('/expenses/approvals');
    await other.getByTestId('select-all').first().check();
    await other.getByTestId('approve').click();
    await expect(other.getByTestId('give-back')).toBeVisible();

    await other.goto('/invoices');
    await other.getByTestId('new-invoice').click();
    await other.getByTestId('kind-free').click();
    await other
        .getByRole('dialog')
        .getByRole('button', { name: 'Dodaj stavku' })
        .click();
    await otherField('lines.0.description').fill('Savjetovanje');
    await otherField('lines.0.quantity').fill('1');
    await otherField('lines.0.unit_price').fill('100');
    await other.getByTestId('dialog-save').click();
    await other.getByTestId('add-expenses').click();
    await other.getByTestId('dialog-save').click();
    await expect(other.getByRole('cell', { name: /120 km/ })).toBeVisible();
    // 136.00 BAM and 17 % VAT.
    await expect(other.getByTestId('gross')).toContainText(/159[.,]12/);
    await expect(other.getByTestId('remove-expense')).toBeVisible();

    // S-1718: the accepted quote waits in the invoices window.
    await other.goto('/invoices');
    await other.getByTestId('new-invoice').click();
    await other.getByTestId('kind-quote').click();
    await expect(
        other.getByRole('dialog').locator('[name="quote_id"]'),
    ).toContainText('Savjetovanje');
    await other.getByTestId('dialog-save').click();
    await expect(other.getByTestId('gross')).toContainText(/235[.,]17/);
});
