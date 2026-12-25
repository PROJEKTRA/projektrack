// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { confirmWithCode, RECOVERY_CODES, signIn } from './support';

const sideways = (page: Page): Promise<number> =>
    page.evaluate(
        () => document.documentElement.scrollWidth - window.innerWidth,
    );

// S-1785: a role of the company made from another one, and its rights changed, on a tablet held upright.
test('makes a role and changes what it may do', async ({ page }) => {
    test.slow();
    await page.setViewportSize({ width: 768, height: 1024 });
    await signIn(page, 'roles');
    await page.goto('/admin/roles');
    await confirmWithCode(page, 'roles');
    await page.waitForURL('**/admin/roles');
    expect(await sideways(page)).toBeLessThanOrEqual(0);
    await page.screenshot({
        path: 'test-results/roles-list.png',
        fullPage: true,
    });

    await page.getByTestId('matrix').click();
    await expect(page.getByTestId('roles-matrix')).toBeVisible();
    // The table scrolls in its own box.
    expect(await sideways(page)).toBeLessThanOrEqual(0);
    await page.screenshot({ path: 'test-results/roles-matrix.png' });
    await page.getByRole('button', { name: 'Uloge', exact: true }).click();

    await page.getByTestId('role').filter({ hasText: 'Zaposlenik' }).click();
    await page.getByTestId('copy-role').click();
    const dialog = page.getByRole('dialog');
    await dialog.locator('[name="name"]').fill('E2E Praktikant');
    await dialog.getByRole('button', { name: 'Kopiraj' }).click();
    // A sensitive step asks every time; what was typed stays.
    await page.locator('#confirm-again').fill(RECOVERY_CODES[0]);
    await page.getByTestId('confirm-again-submit').click();
    await expect(page.getByTestId('confirm-again')).toHaveCount(0);
    await dialog.getByRole('button', { name: 'Kopiraj' }).click();
    // The window that closes names the role as well.
    await expect(
        page.getByRole('heading', { name: 'E2E Praktikant', exact: true }),
    ).toBeVisible();

    // A right brings the one it does nothing without, and the bar in sight says what changes.
    await page.getByLabel('Slanje ponuda', { exact: true }).click();
    const bar = page.getByTestId('role-changes');
    await expect(bar).toContainText('Pregled ponuda');
    await expect(bar).toContainText('Slanje ponuda');
    await expect(bar).toBeInViewport();
    expect(await sideways(page)).toBeLessThanOrEqual(0);
    await page.screenshot({ path: 'test-results/roles-edit.png' });
    await page.getByTestId('save-role').click();
    await page.locator('#confirm-again').fill(RECOVERY_CODES[1]);
    await page.getByTestId('confirm-again-submit').click();
    await expect(page.getByTestId('confirm-again')).toHaveCount(0);
    await page.getByTestId('save-role').click();
    await expect(bar).not.toContainText('Slanje ponuda');
    await expect(
        page.getByLabel('Slanje ponuda', { exact: true }),
    ).toBeChecked();

    // Look at the program as this role: a bar says so, the administration is gone, and one click ends it.
    await page.getByTestId('preview-role').click();
    const preview = page.getByTestId('preview-bar');
    await expect(preview).toContainText('E2E Praktikant');
    await expect(page.locator('a[href$="/admin/roles"]')).toHaveCount(0);
    expect(await sideways(page)).toBeLessThanOrEqual(0);
    await page.screenshot({ path: 'test-results/roles-preview.png' });
    await page.getByTestId('preview-end').click();
    await expect(preview).toHaveCount(0);
    await expect(
        page.getByRole('heading', { name: 'E2E Praktikant' }),
    ).toBeVisible();
});
