/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import { signIn } from './support';

// S-0945: book a week with the keyboard, undo, submit.
test('books a week with the keyboard', async ({ page }) => {
    await signIn(page, 'time');
    await page.goto('/projects');
    await page.getByTestId('new-project').click();
    await page
        .getByRole('dialog')
        .locator('[name="name"]')
        .fill('Time project');
    await page.getByTestId('dialog-save').click();
    await page.getByTestId('new-package').click();
    await page.getByRole('dialog').locator('[name="name"]').fill('Consulting');
    await page.getByTestId('dialog-save').click();
    await expect(
        page
            .locator('[data-test^="package-row-"]')
            .filter({ hasText: 'Consulting' }),
    ).toBeVisible();

    await page.goto('/timesheets?date=2026-11-04');
    const cell = (date: string) => page.getByTestId(`cell-1-${date}`);
    await cell('2026-11-02').fill('1,5');
    await cell('2026-11-02').press('ArrowRight');
    await expect(cell('2026-11-03')).toBeFocused();
    await cell('2026-11-03').fill('2:15');
    await cell('2026-11-03').press('Tab');
    await expect(page.getByTestId('week-total')).toHaveText('3:45');

    await page.reload();
    await expect(cell('2026-11-02')).toHaveValue('1:30');
    await cell('2026-11-02').fill('8');
    await cell('2026-11-02').press('Tab');
    await expect(page.getByTestId('week-total')).toHaveText('10:15');
    await page.getByTestId('undo').click();
    await expect(page.getByTestId('week-total')).toHaveText('3:45');

    await cell('2026-11-04').fill('abc');
    await cell('2026-11-04').press('Tab');
    await expect(cell('2026-11-04')).toHaveAttribute('aria-invalid', 'true');
    await cell('2026-11-04').fill('');

    await page.getByTestId('submit-week').click();
    await expect(page.getByText('2 unosa poslana')).toBeVisible();
    await expect(cell('2026-11-02')).toHaveValue('');

    // The week shows in the hours chart of the dashboard, with a tooltip and a table.
    await page.goto('/dashboard');
    const chart = page.getByTestId('chart-timesheets.weeks');
    await expect(chart).toBeVisible();
    await chart.getByRole('img').getByLabel(/3:45/).hover();
    await expect(chart.getByTestId('chart-tooltip')).toContainText('3:45');
    await page.screenshot({ path: 'test-results/dashboard-chart.png' });
    await chart.getByTestId('chart-table-toggle').click();
    await expect(chart.getByTestId('chart-table')).toContainText('3:45');

    // BL-126: the tabs stay at one height between the four views, on a tablet in both orientations.
    for (const [width, height] of [
        [768, 1024],
        [1024, 768],
    ]) {
        await page.setViewportSize({ width, height });
        const tops = new Set<number>();
        for (const view of ['', '/day', '/calendar', '/recurring']) {
            await page.goto(`/timesheets${view}`);
            const tabs = page.locator('nav:has([data-test="week-view"])');
            await expect(tabs).toBeVisible();
            tops.add(Math.round((await tabs.boundingBox())!.y));
        }
        expect([...tops]).toHaveLength(1);
    }
});
