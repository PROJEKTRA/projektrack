/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { sideways, signIn } from './support';

// New of 0.27 on the way of one customer: rounding (S-1836), files on a quote (S-1835) and the history (S-1834).
test.use({ viewport: { width: 1024, height: 768 }, actionTimeout: 60_000 });

const look = (page: Page, name: string) =>
    page.screenshot({
        path: `test-results/zz-0-27/${name}.png`,
        fullPage: true,
    });

test('rounding, files of a quote and the history of a customer', async ({
    page,
}) => {
    test.slow();
    await signIn(page, 'customerpage');
    const dialog = page.getByRole('dialog');

    await page.goto('/crm/companies');
    await page.getByRole('link', { name: 'Rounding customer' }).click();
    const rounding = page.getByTestId('client-rounding');
    await rounding.locator('[name="rounding_minutes"]').selectOption('30');
    await rounding.locator('[type="submit"]').click();
    await expect(rounding.locator('[type="submit"]')).toBeDisabled();
    await rounding.scrollIntoViewIfNeeded();
    expect(await sideways(page)).toBeLessThanOrEqual(0);
    await look(page, 'customer');

    // A new contract says what it takes from the customer.
    await page.goto('/projects');
    await page.getByRole('link', { name: 'Rounding project' }).first().click();
    await page.getByRole('button', { name: 'Novi ugovor' }).click();
    await expect(
        dialog.locator('[name="rounding_minutes"] option').first(),
    ).toHaveText('Kao klijent (30)');
    await look(page, 'contract');
    await page.keyboard.press('Escape');

    await page.goto('/quotes');
    await page.getByTestId('new-quote').click();
    await dialog
        .locator('[name="company_id"]')
        .selectOption({ label: 'Rounding customer' });
    await dialog.locator('[name="title"]').fill('Ponuda s prilogom');
    await page.getByTestId('dialog-save').click();
    const files = page.getByTestId('quote-files');
    for (const [i, name] of ['Opis.txt', 'Plan.txt'].entries()) {
        await page.getByTestId('add-file').setInputFiles({
            name,
            mimeType: 'text/plain',
            buffer: Buffer.from(`Sadržaj ${i}`),
        });
        await expect(files.getByRole('listitem')).toHaveCount(i + 1);
    }
    await page.getByTestId('file-up-1').click();
    await expect(files.getByRole('listitem').first()).toContainText('Plan.txt');
    await page.setViewportSize({ width: 768, height: 1024 });
    expect(await sideways(page)).toBeLessThanOrEqual(0);
    await look(page, 'quote-files');

    await page.goto('/crm/companies');
    await page.getByRole('link', { name: 'Rounding customer' }).click();
    await page.getByTestId('history').click();
    const list = page.getByTestId('client-history');
    await expect(list).toContainText('Rounding project');
    await page.getByTestId('history-kind').selectOption('projects');
    await expect(page).toHaveURL(/kind=projects/);
    await expect(list).toContainText('Rounding project');
    expect(await sideways(page)).toBeLessThanOrEqual(0);
    await look(page, 'history');
});
