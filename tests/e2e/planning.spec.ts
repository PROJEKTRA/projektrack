/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mkdirSync } from 'node:fs';
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { business, lowControls, sideways, signIn } from './support';

// Release 0.34: hours of people on a work package (S-1926) and the capacity by week (S-1925), upright, sideways and
// from right to left.
test.use({
    viewport: { width: 768, height: 1024 },
    hasTouch: true,
    actionTimeout: 60_000,
});

const SHOTS = 'test-results/zz-034';

async function fits(page: Page, shot: string): Promise<void> {
    await expect(page.locator('h1').first()).toBeVisible();

    for (const [width, height] of [
        [1024, 768],
        [768, 1024],
    ]) {
        await page.setViewportSize({ width, height });
        await page.screenshot({
            path: `${SHOTS}/${shot}-${width}.png`,
            fullPage: true,
        });
        expect
            .soft(await sideways(page), `${shot} ${width}`)
            .toBeLessThanOrEqual(0);
    }
}

/** The Monday of next week and the Friday of the week after it. */
const day = (more: number): string => {
    const now = new Date();

    return new Date(
        now.getTime() + (8 - (now.getUTCDay() || 7) + more) * 86_400_000,
    )
        .toISOString()
        .slice(0, 10);
};

async function plan(
    page: Page,
    who: string,
    hours: string,
    tentative: boolean,
    expected: string,
    shot: string,
): Promise<void> {
    await page.getByTestId('new-allocation').first().click();
    const dialog = page.getByRole('dialog');
    await dialog
        .locator('[name="work_package_id"]')
        .selectOption({ label: '1 Consulting' });
    await dialog.locator('[name="user_id"]').selectOption({ label: who });
    await dialog.locator('[name="start_date"]').fill(day(0));
    await dialog.locator('[name="end_date"]').fill(day(11));
    await dialog.locator('[name="hours"]').fill(hours);

    if (tentative) {
        await dialog.locator('[name="tentative"]').check();
    }

    // Before anything is saved the window says whether it fits, or that this may not be shown.
    await expect(dialog.getByTestId(expected).first()).toBeVisible();
    await page.screenshot({ path: `${SHOTS}/${shot}.png` });
    expect.soft(await lowControls(dialog), shot).toEqual([]);
    await page.getByTestId('dialog-save').click();
    await expect(dialog).toHaveCount(0);
}

async function walk(
    page: Page,
    as: string,
    me: RegExp,
    name: string,
): Promise<void> {
    await page.goto('/planning');
    await fits(page, `capacity-before-${as}`);
    await page.goto('/projects');
    await page.getByText('Report project').first().click();
    await page.getByTestId('planned-hours').click();
    await expect(page.getByTestId('new-allocation').first()).toBeVisible();
    await fits(page, `plan-before-${as}`);
    // More than two weeks have, for the own person; for somebody else the figures are not shown.
    await plan(page, name, '120', false, 'too-much', `dialog-own-${as}`);
    await plan(page, 'E2E copylead', '20', true, 'not-shown', `dialog-${as}`);
    await expect(
        page.getByTestId('allocation').filter({ hasText: me }),
    ).toHaveCount(1);
    await fits(page, `plan-${as}`);

    await page.getByTestId('to-capacity').click();
    // The page opens with the people of this project.
    await expect(page).toHaveURL(/project=/);
    const mine = page.getByTestId('person').filter({ hasText: me });
    await expect(mine.getByTestId('over').first()).toBeVisible();
    await expect(page.getByTestId('hidden-people')).toBeVisible();
    await fits(page, `capacity-${as}`);
    await page.locator('[name="scale"]').selectOption('months');
    await expect(page).toHaveURL(/scale=months/);
    await expect(mine).toBeVisible();
    await fits(page, `months-${as}`);
}

test.beforeEach(() => {
    business(true, ['planning']);
    mkdirSync(SHOTS, { recursive: true });
});
test.afterEach(() => business(false, ['planning']));

test('hours of a person from the plan to the capacity', async ({ page }) => {
    test.setTimeout(900_000);
    await signIn(page, 'p34');
    await walk(page, 'bs', /E2E p34(?!ar)/, 'E2E p34');
});

test('the same way from right to left', async ({ page }) => {
    test.setTimeout(900_000);
    await signIn(page, 'p34ar');
    await walk(page, 'ar', /E2E p34ar/, 'E2E p34ar');
});
