/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import type { Locator } from '@playwright/test';
import { signIn } from './support';

// S-1733: the cash book on a tablet. Synthetic data only; no other spec writes into the book, and no month is sealed.
test.use({
    viewport: { width: 1024, height: 768 },
    hasTouch: true,
    isMobile: true,
});

/** The visible controls lower than 40 px; the checkbox counts through its label. */
async function low(area: Locator): Promise<string[]> {
    // A dialog that still grows into place measures too small.
    await area.evaluate((e) =>
        Promise.all(e.getAnimations().map((animation) => animation.finished)),
    );

    return area
        .locator(
            'button, a[href], select, textarea, input:not([type="hidden"]):not([type="checkbox"]), label:has(input[type="checkbox"])',
        )
        .evaluateAll((controls) =>
            controls.flatMap((e) => {
                const { height } = e.getBoundingClientRect();

                return height && height < 39.5
                    ? [
                          `${e.tagName.toLowerCase()} ${e.getAttribute('name') ?? e.textContent?.trim()} is ${Math.round(height)} px`,
                      ]
                    : [];
            }),
        );
}

test('cash goes in and out, never below zero, and a wrong entry is reversed (S-1733)', async ({
    page,
}) => {
    test.slow();
    await signIn(page, 'cash');
    await page.goto('/bank/cash');

    const dialog = page.getByRole('dialog');
    const field = (name: string) => dialog.locator(`[name="${name}"]`);
    const save = page.getByTestId('dialog-save');
    // In minor units: the currency of the company shows two decimals.
    const balance = async () =>
        Number(
            (await page.getByTestId('cash-balance').innerText()).replace(
                /\D/g,
                '',
            ),
        );
    const typed = (minor: number) => (minor / 100).toFixed(2).replace('.', ',');
    const rows = (text: string) =>
        page
            .locator('tr[data-test^="entry-"]')
            .filter({ hasText: new RegExp(text) });
    const sequence = async (row: Locator) =>
        Number(/\d+$/.exec((await row.getAttribute('data-test'))!)![0]);

    // A server that is reused keeps earlier entries: everything is counted from here.
    const start = await balance();
    const tag = `E2E ${Date.now()}`;
    const received = `${tag} uplata`;
    const paid = `${tag} isplata`;

    await page.getByTestId('new-entry').tap();
    await field('amount').fill('100,00');
    await field('description').fill(received);
    await save.tap();
    await expect(dialog).toBeHidden();
    await expect(rows(received)).toHaveCount(1);
    await expect.poll(balance).toBe(start + 10_000);

    // One minor unit more than there is: refused, nothing is written.
    await page.getByTestId('new-entry').tap();
    await field('flow').selectOption('out');
    await field('amount').fill(typed(start + 10_001));
    await field('description').fill(paid);
    await save.tap();
    await expect(dialog).toContainText('ispod nule');
    await expect(rows(paid)).toHaveCount(0);
    expect(await balance()).toBe(start + 10_000);

    await field('amount').fill('30,00');
    await save.tap();
    await expect(dialog).toBeHidden();
    await expect(rows(paid)).toHaveCount(1);
    await expect.poll(balance).toBe(start + 7_000);
    // The refused attempt took no number.
    const number = await sequence(rows(paid));
    expect(number).toBe((await sequence(rows(received))) + 1);

    await rows(paid).getByRole('button', { name: 'Ispravi' }).tap();
    await expect(field('amount')).toHaveValue('30.00');
    await field('reason').fill('Pogresan iznos');
    // A right entry that would overdraw takes the reversal back with it.
    await field('amount').fill(typed(start + 10_001));
    await save.tap();
    await expect(dialog).toContainText('ispod nule');
    await expect(rows(paid)).toHaveCount(1);
    expect(await balance()).toBe(start + 7_000);

    await field('amount').fill('45,00');
    await field('description').fill(`${paid} ispravno`);
    await save.tap();
    await expect(dialog).toBeHidden();

    // The wrong entry stays, the reversing entry and the right one follow it.
    await expect(rows(paid)).toHaveCount(3);
    await expect.poll(balance).toBe(start + 5_500);
    const [original, reversal, replacement] = [0, 1, 2].map((i) =>
        rows(paid).nth(i),
    );
    await expect(original).toContainText('Stornirano');
    await expect(reversal).toContainText('Pogresan iznos');
    await expect(replacement).toContainText(`${paid} ispravno`);
    expect(await sequence(reversal)).toBe(number + 1);
    expect(await sequence(replacement)).toBe(number + 2);
    for (const row of [original, reversal]) {
        await expect(row.getByRole('button')).toHaveCount(0);
    }

    // Held upright.
    await page.setViewportSize({ width: 768, height: 1024 });
    expect(
        await page.evaluate(() => matchMedia('(pointer: coarse)').matches),
    ).toBe(true);
    expect(
        await page.evaluate(() => document.documentElement.scrollWidth),
    ).toBeLessThanOrEqual(768);
    // The table fits too: no action hides behind its edge.
    expect(
        await page
            .getByTestId('cash-entries')
            .evaluate(
                (table) =>
                    table.parentElement!.scrollWidth -
                    table.parentElement!.clientWidth,
            ),
    ).toBeLessThanOrEqual(0);
    const content = page.locator('div.space-y-6', {
        has: page.getByTestId('cash-balance'),
    });
    expect(await low(content)).toEqual([]);
    await page.screenshot({
        path: 'test-results/zz-preview/cash-book.png',
        fullPage: true,
    });

    await page.getByTestId('new-entry').tap();
    await expect(field('amount')).toBeVisible();
    expect(await low(dialog)).toEqual([]);
    await dialog.getByRole('button', { name: 'Otkaži' }).tap();
    await expect(dialog).toBeHidden();

    await replacement.getByRole('button', { name: 'Ispravi' }).tap();
    await expect(field('reason')).toBeVisible();
    expect(await low(dialog)).toEqual([]);
});
