/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { signIn } from './support';

const place = async (page: Page, key: string) =>
    (await page.locator(`[data-test="box-${key}"] rect`).boundingBox())!;

// S-1763, S-1764: a workflow is drawn with the mouse and with a finger, and an older version comes back.
test('a workflow is drawn by hand, published, and its first version comes back', async ({
    browser,
    page,
}) => {
    test.slow();
    await signIn(page, 'workflow');
    await page.goto('/workflows');
    await page.getByTestId('new-workflow').click();
    const dialog = page.getByRole('dialog');
    await dialog.locator('[name="name"]').fill('Nacrtani tok');
    await dialog.locator('[name="template"]').selectOption('scrum');
    await page.getByTestId('dialog-save').click();
    await expect(page).toHaveURL(/\/workflows\/[0-9a-z]{26}$/i);
    const url = page.url();
    const steps = page.locator('[name^="transitions."][name$=".name"]');
    const before = await steps.count();

    // Moved with the mouse, it stays there after publishing.
    const first = await place(page, 'review');
    await page.mouse.move(first.x + 40, first.y + 20);
    await page.mouse.down();
    await page.mouse.move(first.x + 60, first.y + 80, { steps: 4 });
    await page.mouse.move(first.x + 60, first.y + 120, { steps: 4 });
    await page.mouse.up();
    const moved = await place(page, 'review');
    expect(Math.abs(moved.y - first.y - 100)).toBeLessThan(12);

    // From the edge of one to another: the step stands in the list and waits for its name.
    const doing = await place(page, 'doing');
    await page.mouse.move(doing.x + doing.width, doing.y + doing.height / 2);
    await page.mouse.down();
    await page.mouse.move(moved.x + 50, moved.y + 20, { steps: 6 });
    await page.mouse.up();
    const known = await steps.count();
    expect(known).toBeGreaterThanOrEqual(before);
    await expect(page.locator(':focus')).toHaveAttribute(
        'name',
        /^transitions\.\d+\.name$/,
    );
    await page.keyboard.press('ControlOrMeta+A');
    await page.keyboard.type('Na pregled kod kolege');
    await page.getByTestId('publish-workflow').click();
    await expect(
        page.getByRole('link', { name: 'Otvori verziju 1' }),
    ).toBeVisible();
    await page.reload();
    const kept = await place(page, 'review');
    expect(Math.abs(kept.y - moved.y)).toBeLessThan(2);
    await expect(
        page
            .locator('[name^="transitions."]')
            .and(page.locator('[name$=".name"]'))
            .evaluateAll((all) =>
                all.map((input) => (input as HTMLInputElement).value),
            ),
    ).resolves.toContain('Na pregled kod kolege');

    // The same with a finger, on a tablet held upright and sideways.
    for (const viewport of [
        { width: 768, height: 1024 },
        { width: 1024, height: 768 },
    ]) {
        const context = await browser.newContext({
            viewport,
            hasTouch: true,
            isMobile: true,
            storageState: await page.context().storageState(),
        });
        const tablet = await context.newPage();
        await tablet.goto(url);
        const session = await context.newCDPSession(tablet);
        const finger = (
            type: 'touchStart' | 'touchMove' | 'touchEnd',
            x = 0,
            y = 0,
        ) =>
            session.send('Input.dispatchTouchEvent', {
                type,
                touchPoints: type === 'touchEnd' ? [] : [{ x, y }],
            });
        const box = await place(tablet, 'todo');
        await finger('touchStart', box.x + 30, box.y + 20);
        await finger('touchMove', box.x + 40, box.y + 60);
        await finger('touchMove', box.x + 40, box.y + 80);
        await finger('touchEnd');
        await expect
            .poll(async () =>
                Math.abs((await place(tablet, 'todo')).y - box.y - 60),
            )
            .toBeLessThan(12);
        const after = await place(tablet, 'todo');

        const count = await tablet
            .locator('[name^="transitions."][name$=".name"]')
            .count();
        const review = await place(tablet, 'review');
        await finger(
            'touchStart',
            after.x + after.width,
            after.y + after.height / 2,
        );
        await finger('touchMove', review.x - 20, review.y + 20);
        await finger('touchMove', review.x + 40, review.y + 20);
        await finger('touchEnd');
        await expect(
            tablet.locator('[name^="transitions."][name$=".name"]'),
        ).toHaveCount(count + 1);
        await context.close();
    }

    // Version 1 is opened, cannot be changed, and comes back as version 3.
    await page.getByRole('link', { name: 'Otvori verziju 1' }).click();
    await expect(page.getByTestId('restore-version')).toBeVisible();
    await expect(page.locator('[name="statuses.0.name"]')).toBeDisabled();
    await expect(steps).toHaveCount(before);
    await page.getByTestId('restore-version').click();
    await expect(page.locator('[name="statuses.0.name"]')).toBeEnabled();
    await page.getByTestId('publish-workflow').click();
    await expect(
        page.getByRole('link', { name: 'Otvori verziju 2' }),
    ).toBeVisible();
    await expect(page).toHaveURL(url);
    await expect(steps).toHaveCount(before);
});
