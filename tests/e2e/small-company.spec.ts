/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { BASE_URL } from '../../playwright.config';
import { RECOVERY_CODES, sideways, signIn } from './support';

// A company of one person outside the VAT system, a tenant of its own (E2eSeeder): the month handed in is approved at
// once (S-1822, S-1825), then a down payment and the final invoice (S-1823).
test.use({
    baseURL: `http://small.localhost:${new URL(BASE_URL).port}`,
    viewport: { width: 768, height: 1024 },
    actionTimeout: 60_000,
});

const look = (page: Page, name: string) =>
    page.screenshot({
        path: `test-results/zz-0-27/${name}.png`,
        fullPage: true,
    });

/** Enters the number of the fiscal receipt and issues the draft on the screen. */
async function issue(
    page: Page,
    receipt: string,
    code?: string,
): Promise<void> {
    await page.getByTestId('draft-fiscal').click();
    await page
        .getByRole('dialog')
        .locator('[name="fiscal_reference"]')
        .fill(receipt);
    await page.getByTestId('dialog-save').click();
    await expect(page.getByTestId('finalize')).toBeEnabled();
    await page.getByTestId('finalize').click();
    // The first invoice asks for a code, the next ones within 5 minutes do not (S-2150).
    if (code !== undefined) {
        await page.locator('#confirm-code').fill(code);
        await page.getByTestId('confirm-password-button').click();
        await page.getByTestId('finalize').click();
    }
    await page.getByTestId('dialog-save').click();
    await expect(page.getByTestId('finalize')).toHaveCount(0);
}

test('one person hands in a month, asks a down payment and takes it off the final invoice', async ({
    page,
}) => {
    test.slow();
    await signIn(page, 'small');

    await page.goto('/timesheets/calendar');
    await page.getByTestId('month-before').click();
    await expect(page.getByTestId('submit-ready')).toContainText('1:30');
    await expect(page.getByTestId('submit-missing')).toBeVisible();
    expect(await sideways(page)).toBeLessThanOrEqual(0);
    await look(page, 'month');
    await page.getByTestId('submit-month').click();
    await expect(page.getByTestId('submit-month')).toHaveCount(0);

    // Approved without a second person: nothing waits, and the project counts it.
    await page.goto('/projects');
    await page.getByRole('link', { name: 'Small project' }).first().click();
    await expect(page.getByRole('main')).toContainText('1:30');

    await page.goto('/invoices');
    await page.getByTestId('new-invoice').click();
    await page.getByTestId('kind-advance').click();
    const field = (name: string) =>
        page.getByRole('dialog').locator(`[name="${name}"]`);
    await field('base').fill('1000');
    await field('percent').fill('30');
    await look(page, 'down-payment');
    await page.getByTestId('dialog-save').click();
    await expect(page.getByTestId('gross')).toContainText(/300[.,]00/);
    await issue(page, 'BF-SMALL-1', RECOVERY_CODES[0]);
    await page.getByTestId('pay').click();
    await field('amount').fill('300');
    await page.getByTestId('dialog-save').click();
    await expect(page.getByText('Plaćena')).toBeVisible();

    await page.goto('/invoices');
    await page.getByTestId('new-invoice').click();
    await page.getByTestId('kind-free').click();
    await page
        .getByRole('dialog')
        .getByRole('button', { name: 'Dodaj stavku' })
        .click();
    await field('lines.0.description').fill('Izrada web stranice');
    await field('lines.0.quantity').fill('1');
    await field('lines.0.unit_price').fill('1000');
    await page.getByTestId('dialog-save').click();
    await expect(page.getByTestId('gross')).toBeVisible();
    await page.getByTestId('edit-invoice').click();
    const take = page
        .getByTestId('down-payments')
        .locator('input[type="checkbox"]');
    if (!(await take.isChecked())) {
        await take.check();
    }
    await page.getByTestId('save-draft').click();
    await expect(page.getByTestId('whole')).toContainText(/1\D?000[.,]00/);
    await expect(page.getByTestId('less-down-payment')).toContainText(
        /300[.,]00/,
    );
    await expect(page.getByTestId('gross')).toContainText(/700[.,]00/);
    expect(await sideways(page)).toBeLessThanOrEqual(0);
    await look(page, 'final-invoice');
    await issue(page, 'BF-SMALL-2');
    await expect(page.getByTestId('gross')).toContainText(/700[.,]00/);
});
