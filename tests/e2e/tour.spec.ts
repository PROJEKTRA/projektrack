// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only
import { expect, test } from '@playwright/test';
import { signIn } from './support';

// S-1770: every step of the tour through the tasks points at something, on a tablet and on a wide screen.
test('the tour through the tasks shows every step', async ({ page }) => {
    test.slow();
    await signIn(page, 'guide');

    for (const width of [768, 1280]) {
        await page.setViewportSize({ width, height: 1024 });
        await page.goto('/tasks');
        await page.getByTestId('help').click();
        await page.getByTestId('tour-tasks').click();

        for (const step of [1, 2, 3, 4]) {
            await expect(page.getByTestId('tour-step')).toContainText(
                `${step} od 4`,
                { timeout: 2_000 },
            );
            await page.getByTestId('tour-next').click();
        }
        await expect(page.getByTestId('tour-step')).toHaveCount(0);
    }
});

// S-1714: the short tour on a tablet held upright, from the first sign-in to the restart from the help.
test('the product tour starts once, leaves the page usable and can be started again', async ({
    browser,
}) => {
    test.slow();
    const context = await browser.newContext({
        viewport: { width: 768, height: 1024 },
        hasTouch: true,
    });
    const page = await context.newPage();
    await signIn(page, 'tour');
    const card = page.getByTestId('product-tour');
    await expect(card).toBeVisible();

    // Nothing sticks out, and every control of the card takes a finger.
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth - window.innerWidth,
        ),
    ).toBeLessThanOrEqual(0);
    for (const control of await card.locator('button, a').all()) {
        expect((await control.boundingBox())!.height).toBeGreaterThanOrEqual(
            40,
        );
    }
    await page.screenshot({ path: 'test-results/zz-preview/tour-768.png' });

    // Held sideways too, the end of the page can be scrolled clear of the card (S-1714).
    await page.setViewportSize({ width: 1024, height: 768 });
    const room = page.getByTestId('tour-room');
    await room.scrollIntoViewIfNeeded();
    expect((await room.boundingBox())!.height).toBeGreaterThanOrEqual(
        (await card.boundingBox())!.height,
    );
    await page.setViewportSize({ width: 768, height: 1024 });

    // The next step, with the page behind it still usable.
    await page.getByTestId('product-tour-next').click();
    await expect(page.getByTestId('product-tour-back')).toBeVisible();
    await page.getByTestId('help').click();
    await expect(page.getByTestId('help-panel')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('help-panel')).toBeHidden();
    await expect(card).toBeVisible();

    // Skipped once, it stays away.
    const remembered = page.waitForResponse(
        (response) => new URL(response.url()).pathname === '/me/tour',
    );
    await page.getByTestId('product-tour-skip').click();
    await remembered;
    await expect(card).toBeHidden();
    await page.reload();
    await page.waitForLoadState('networkidle');
    await expect(card).toHaveCount(0);

    await page.getByTestId('help').click();
    await page.getByTestId('tour-welcome').click();
    await expect(card).toBeVisible();
    await context.close();
});
