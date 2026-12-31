/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import type { Locator } from '@playwright/test';
import { signIn } from './support';

/** The line before a menu entry as the browser draws it: its width in pixels, "none" without one. */
const line = (entry: Locator): Promise<string> =>
    entry.evaluate((e) => {
        const { content, width, backgroundColor } = getComputedStyle(
            e,
            '::before',
        );

        return content === 'none' || /, 0\)$/.test(backgroundColor)
            ? 'none'
            : width;
    });

// The search field in the top bar (S-2126), the action to book time and the line of the current page.
test.use({
    viewport: { width: 1024, height: 768 },
    hasTouch: true,
    isMobile: true,
});

test('the search field of the top bar opens the search, leads to booking time, and a line marks the current page', async ({
    page,
}) => {
    await signIn(page, 'menu');
    const palette = page.getByTestId('command-palette');

    // A phone has the magnifier; from a small tablet on there is one field, in the middle of the bar.
    const search = page.getByTestId('header-search');
    const magnifier = page.getByTestId('command-palette-trigger');
    await page.setViewportSize({ width: 390, height: 768 });
    await expect(magnifier).toBeVisible();
    await expect(search).toBeHidden();
    for (const width of [768, 1024]) {
        await page.setViewportSize({ width, height: 768 });
        await expect(search).toBeVisible();
        await expect(magnifier).toBeHidden();
        const bar = (await page.locator('main header').first().boundingBox())!;
        const box = (await search.boundingBox())!;
        expect(
            Math.abs(box.x + box.width / 2 - bar.x - bar.width / 2),
        ).toBeLessThanOrEqual(24);
        const bell = (await page
            .getByTestId('notification-bell')
            .boundingBox())!;
        expect(bell.x + bell.width).toBeLessThanOrEqual(bar.x + bar.width);
        expect(box.x + box.width).toBeLessThanOrEqual(bell.x);
    }

    // A finger hits the field, and typing goes to the search at once.
    expect((await search.boundingBox())!.height).toBeGreaterThanOrEqual(40);
    await search.tap();
    await expect(palette).toBeVisible();
    await expect(page.getByTestId('command-palette-field')).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(palette).toHaveCount(0);

    // The same with the keyboard, up to the page where time is booked.
    await page.keyboard.press('Control+k');
    await page.getByTestId('command-palette-field').fill('knjiži vrijeme');
    await page
        .getByTestId('command-palette-option')
        .filter({ hasText: 'Knjiži vrijeme na projektu' })
        .tap();
    await page.waitForURL('**/timesheets');
    await expect(palette).toHaveCount(0);

    // Exactly one entry is the current page, and only it has the line.
    const menu = page.locator('[data-sidebar="content"]');
    const current = menu.locator('a[aria-current="page"]');
    await expect(current).toHaveCount(1);
    await expect(current).toHaveAttribute('href', /\/timesheets$/);
    expect(await line(current)).toBe('2px');
    const others = menu.locator('a[href]:not([aria-current]):visible');
    expect(await others.count()).toBeGreaterThan(0);
    for (const other of await others.all()) {
        expect(await line(other)).toBe('none');
    }
});
