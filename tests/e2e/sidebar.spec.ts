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

        const links = page.locator('[data-sidebar="content"] a[href]');
        // The bar changes size with a short transition: measure when it is done.
        await expect
            .poll(async () => (await links.first().boundingBox())?.height ?? 0)
            .toBeGreaterThanOrEqual(40);
        const count = await links.count();
        expect(count).toBeGreaterThan(3);
        let withIcon = 0;
        for (let i = 0; i < count; i++) {
            const link = links.nth(i);
            if (!(await link.isVisible())) {
                continue;
            }
            const box = await link.boundingBox();
            expect(box!.width).toBeGreaterThanOrEqual(40);
            expect(box!.height).toBeGreaterThanOrEqual(40);
            const icon = await link.locator('svg').first().boundingBox();
            if (icon === null) {
                continue;
            }
            expect(icon.width).toBeGreaterThanOrEqual(20);
            withIcon++;
        }
        expect(withIcon).toBeGreaterThan(3);
        // A divider stands between the areas.
        await expect(
            page.locator('[data-test="nav-divider"]').first(),
        ).toBeVisible();
        // The name shows on keyboard focus.
        await links.first().focus();
        await expect(page.getByRole('tooltip')).toBeVisible();
    });
}
