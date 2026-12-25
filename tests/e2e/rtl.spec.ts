/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { confirmWithCode, signIn } from './support';
import type { TestLocale } from './support';

/*
 * S-0920: the interface is mirrored in right to left languages (ar) and not
 * in left to right ones (bs). Layout checks run everywhere; screenshots are
 * compared on Linux only, where the baselines are rendered (CI).
 */

const MIRRORED = 'matrix(-1, 0, 0, 1, 0, 0)';
const screenshots = process.platform === 'linux';

async function transformOf(page: Page, selector: string): Promise<string> {
    return page
        .locator(selector)
        .first()
        .evaluate((element) => getComputedStyle(element).transform);
}

async function snapshot(page: Page, name: string): Promise<void> {
    if (screenshots) {
        await expect(page).toHaveScreenshot(`${name}.png`, { fullPage: true });
    }
}

test('sign-in page before sign-in (bs)', async ({ page }) => {
    await page.goto('/login');

    await expect(page.locator('html')).toHaveAttribute('dir', 'ltr');
    await snapshot(page, 'login-bs');
});

for (const locale of ['bs', 'ar'] as TestLocale[]) {
    const dir = locale === 'ar' ? 'rtl' : 'ltr';

    test(`app shell and admin screens (${locale}, ${dir})`, async ({
        page,
    }) => {
        await signIn(page, locale);

        // dir and lang of the user's language
        const html = page.locator('html');
        await expect(html).toHaveAttribute('dir', dir);
        await expect(html).toHaveAttribute('lang', locale);

        // The sidebar sits at the start of the reading direction.
        await expect(
            page.locator('[data-slot="sidebar"][data-side]'),
        ).toHaveAttribute('data-side', dir === 'rtl' ? 'right' : 'left');
        const sidebar = await page
            .locator(
                '[data-slot="sidebar"][data-side] [data-sidebar="sidebar"]',
            )
            .boundingBox();
        expect(sidebar).not.toBeNull();
        const viewport = page.viewportSize()!;
        if (dir === 'rtl') {
            expect(sidebar!.x).toBeGreaterThan(viewport.width / 2);
        } else {
            expect(sidebar!.x + sidebar!.width).toBeLessThan(
                viewport.width / 2,
            );
        }

        // Directional icons mirror, icons without a direction never do.
        expect(await transformOf(page, '[data-sidebar="trigger"] svg')).toBe(
            dir === 'rtl' ? MIRRORED : 'none',
        );
        expect(await transformOf(page, '.lucide-chevrons-up-down')).toBe(
            'none',
        );

        await snapshot(page, `dashboard-${locale}`);

        // An arrow is mirrored once, by rtl.css: no class turns it back (S-1773).
        for (const path of ['/timesheets', '/absences']) {
            await page.goto(path);
            const arrow = page.locator('main .lucide-chevron-left').first();
            await expect(arrow).toBeVisible();
            expect(
                await arrow.evaluate((icon) => {
                    const style = getComputedStyle(icon);

                    return [style.transform, style.rotate, style.scale];
                }),
            ).toEqual([dir === 'rtl' ? MIRRORED : 'none', 'none', 'none']);
        }

        await page.goto('/settings/profile');
        await expect(page.locator('#email')).toHaveAttribute('dir', 'ltr');
        // BL-026: the gap of the settings sits between navigation and content.
        const nav = (await page.getByTestId('settings-nav').boundingBox())!;
        const content = (await page
            .getByTestId('settings-content')
            .boundingBox())!;
        const gap =
            dir === 'rtl'
                ? nav.x - (content.x + content.width)
                : content.x - (nav.x + nav.width);
        expect(Math.round(gap)).toBe(48);
        await snapshot(page, `profile-${locale}`);

        await page.goto('/admin/languages');
        await expect(page.getByTestId('language-ar')).toBeVisible();
        await snapshot(page, `languages-${locale}`);

        // Menus follow the direction (Reka UI ConfigProvider).
        await page
            .getByTestId('language-ar')
            .getByRole('button')
            .last()
            .click();
        await expect(page.getByRole('menu')).toHaveAttribute('dir', dir);
        await page.keyboard.press('Escape');

        // Keys and amounts keep their order inside right to left text.
        await page.goto('/admin/languages/ar/strings?q=common.save');
        await expect(
            page.locator('[data-test="string-core:common.save"] bdi').first(),
        ).toHaveText('core:common.save');

        // Admin > Settings (S-0912): the core form renders and saves.
        // Behind a fresh confirmation: they hold the bank account on invoices.
        await page.goto('/admin/settings');
        await confirmWithCode(page, locale);
        const core = page.getByTestId('settings-core');
        await expect(core.locator('select')).toHaveCount(4);
        await core.getByTestId('save-settings-core').click();
        await expect(page.getByTestId('save-settings-core')).toBeEnabled();
        await expect(
            core.locator('p.text-destructive, [role="alert"]'),
        ).toHaveCount(0);

        // The bell leads to the notification list.
        await page.getByTestId('notification-bell').click();
        await page.waitForURL('**/notifications');
    });
}
