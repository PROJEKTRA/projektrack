/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import { sideways, signIn } from './support';

test.use({ viewport: { width: 768, height: 1024 }, actionTimeout: 60_000 });

// S-1804 and S-1809: a project lead without rights over the company copies the own project,
// keeps a list as a view, puts it on the first page and takes it away again.
test('a project lead copies a project and keeps a view', async ({ page }) => {
    test.slow();
    const name = `Copy of a lead ${Date.now().toString(36)}`;
    await signIn(page, 'copylead');

    await page.goto('/projects');
    await page.getByRole('link', { name: 'Report project' }).first().click();
    await page.getByTestId('copy-project').click();
    const dialog = page.getByRole('dialog');
    await dialog.locator('[name="name"]').fill(name);
    // The window offers what this person may choose, so what it sends is taken.
    await expect(dialog.locator('[name="budget_minor"]')).toHaveCount(0);
    expect(await sideways(page)).toBe(0);
    await page.screenshot({ path: 'test-results/zz-look/copy.png' });
    await page.getByTestId('dialog-save').click();
    await expect(page.getByRole('heading', { name })).toBeVisible();

    await page.goto('/projects/portfolio?status=active');
    await expect(page.getByTestId('portfolio')).toContainText(name);
    await page.getByTestId('save-view').click();
    await dialog.locator('[name="name"]').fill('Moji aktivni');
    await page.screenshot({ path: 'test-results/zz-look/view-dialog.png' });
    await page.getByTestId('dialog-save').click();
    await expect(page).toHaveURL(/saved=/);
    await page.getByTestId('view-tile').click();
    await expect(page.getByTestId('view-tile')).toHaveText(
        'Skloni s početne strane',
    );
    expect(await sideways(page)).toBe(0);
    await page.screenshot({ path: 'test-results/zz-look/view.png' });

    await page.goto('/dashboard');
    const tile = page.getByRole('link', { name: /Moji aktivni/ });
    await expect(tile).toBeVisible();
    await page.screenshot({ path: 'test-results/zz-look/dashboard.png' });
    await tile.click();
    await expect(page).toHaveURL(/\/projects\/portfolio\?.*saved=/);
    page.once('dialog', (d) => void d.accept());
    await page.getByTestId('remove-view').click();
    await expect(page.getByTestId('remove-view')).toHaveCount(0);
    await page.goto('/dashboard');
    await expect(tile).toHaveCount(0);
});
