/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import { sideways, signIn } from './support';

// The browser asks for 02/05/2027; the person reads 05.02.2027 (S-1807).
test.use({ locale: 'en-US', viewport: { width: 768, height: 1024 } });

test('days are entered in the format and calendar of the person', async ({
    page,
}) => {
    await signIn(page, 'dates');
    await page.goto('/projects');
    await page.getByTestId('new-project').click();
    const dialog = page.getByRole('dialog').first();
    const start = dialog.locator('[name="start_date"]');
    const end = dialog.locator('[name="end_date"]');
    const month = page.getByTestId('calendar');
    const opener = (name: string) =>
        dialog
            .locator('div', { has: page.locator(`> [name="${name}"]`) })
            .last()
            .getByTestId('open-calendar');

    // Typed, also short; what does not exist is said and not moved.
    await start.fill('5.2.27');
    await end.fill('31.02.2027');
    await expect(start).toHaveValue('05.02.2027');
    await start.focus();
    await expect(dialog.getByRole('alert')).toContainText('dd.mm.gggg');
    await page.screenshot({ path: 'test-results/zz-0-26/dates-wrong.png' });

    // By keyboard, upright and held sideways: opened, a week further, chosen.
    for (const [size, day] of [
        [{ width: 768, height: 1024 }, '12.02.2027'],
        [{ width: 1024, height: 768 }, '19.02.2027'],
    ] as const) {
        await page.setViewportSize(size);
        await opener('start_date').focus();
        await page.keyboard.press('Enter');
        await expect(month).toBeVisible();
        await expect(
            month.locator('[data-reka-calendar-cell-trigger][data-selected]'),
        ).toBeFocused();
        await expect(month).toBeInViewport({ ratio: 1 });
        await page.screenshot({
            path: `test-results/zz-0-26/dates-${size.width}.png`,
        });
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('Enter');
        await expect(month).toHaveCount(0);
        await expect(start).toHaveValue(day);
        await expect(start).toBeFocused();
        expect(await sideways(page)).toBeLessThanOrEqual(0);
    }

    // Escape closes the calendar, not the window behind it.
    await opener('end_date').click();
    await expect(month).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(month).toHaveCount(0);
    await expect(end).toHaveValue('31.02.2027');

    // The same day in the Persian calendar.
    await page.goto('/settings/profile');
    await page.locator('#format_locale').selectOption('fa-IR-u-ca-persian');
    const saved = page.waitForResponse(
        (r) => r.request().method() !== 'GET' && r.url().includes('/settings/'),
    );
    await page.getByTestId('update-profile-button').click();
    await saved;
    await page.goto('/projects');
    await page.getByTestId('new-project').click();
    await start.fill('1405/11/16');
    await opener('start_date').click();
    const chosen = month.locator(
        '[data-reka-calendar-cell-trigger][data-selected]',
    );
    await expect(chosen).toHaveText('۱۶');
    await page.screenshot({ path: 'test-results/zz-0-26/dates-persian.png' });
    await month.locator('[data-reka-calendar-cell-trigger]').nth(20).click();
    await expect(start).toHaveValue(/^۱۴۰۵\/۱۱\//);
});
