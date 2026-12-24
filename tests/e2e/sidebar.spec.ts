/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import { signIn } from './support';

// S-1716: the icons of the collapsed sidebar are large enough to hit.
// Each user signs in with a code that is accepted once.
for (const [width, height, who] of [
    [820, 1180, 'boss'],
    [1024, 768, 'panel'],
] as const) {
    test(`the collapsed sidebar has large targets at ${width} by ${height}`, async ({
        page,
    }) => {
        await page.setViewportSize({ width, height });
        await signIn(page, who);
        await page.goto('/dashboard');
        const sidebar = page.locator('[data-slot="sidebar"]').first();
        if ((await sidebar.getAttribute('data-state')) !== 'collapsed') {
            await page.locator('[data-sidebar="trigger"]').first().click();
        }
        await expect(sidebar).toHaveAttribute('data-state', 'collapsed');

        // Only the links that are on screen: the bar changes size with a short transition,
        // so every measure waits until it holds instead of reading once.
        const links = page.locator('[data-sidebar="content"] a[href]:visible');
        const count = await links.count();
        expect(count).toBeGreaterThan(3);
        for (let i = 0; i < count; i++) {
            const link = links.nth(i);
            await expect
                .poll(async () => (await link.boundingBox())?.width ?? 0)
                .toBeGreaterThanOrEqual(40);
            await expect
                .poll(async () => (await link.boundingBox())?.height ?? 0)
                .toBeGreaterThanOrEqual(40);
            await expect
                .poll(
                    async () =>
                        (await link.locator('svg').first().boundingBox())
                            ?.width ?? 0,
                )
                .toBeGreaterThanOrEqual(20);
        }
        // A divider stands between the areas.
        const dividers = page.locator('[data-test="nav-divider"]');
        await expect(dividers.first()).toBeVisible();
        expect(await dividers.count()).toBeGreaterThanOrEqual(2);
        // The name shows when the pointer rests on an item, and is that item's name.
        const first = links.first();
        const name = ((await first.textContent()) ?? '').trim();
        await first.hover();
        const tip = page.getByRole('tooltip');
        await expect(tip).toBeVisible();
        if (name !== '') {
            await expect(tip).toContainText(name);
        }
    });
}
