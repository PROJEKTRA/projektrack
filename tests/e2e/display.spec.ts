/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { confirmWithCode, RECOVERY_CODES, sideways, signIn } from './support';

// Release 0.26 on a tablet: hints, the compact display, people and their skills, keys. Synthetic data only.
test.use({
    viewport: { width: 768, height: 1024 },
    hasTouch: true,
    isMobile: true,
    actionTimeout: 60_000,
});

const SIZES = [
    { width: 768, height: 1024 },
    { width: 1024, height: 768 },
];

async function fits(page: Page, name: string): Promise<void> {
    for (const size of SIZES) {
        await page.setViewportSize(size);
        await page.screenshot({
            path: `test-results/zz-0-26/${name}-${size.width}.png`,
        });
        expect(await sideways(page), name).toBeLessThanOrEqual(0);
    }
}

test('hints, compact display, people and keys on a tablet (S-1812 to S-1816)', async ({
    page,
}) => {
    test.slow();
    await signIn(page, 'display');

    // A hint opens by touch, covers neither the field nor the edge, and Escape closes only the hint.
    await page.goto('/crm/companies');
    await page.getByTestId('new-company').click();
    const client = page.getByRole('dialog').first();
    const format = client.locator('[name="einvoice_format"]');
    for (const size of SIZES) {
        await page.setViewportSize(size);
        await format.scrollIntoViewIfNeeded();
        await client
            .locator('div')
            .filter({ has: page.locator('[name="einvoice_format"]') })
            .filter({ has: page.getByTestId('hint') })
            .last()
            .getByTestId('hint')
            .tap();
        const text = page.getByTestId('hint-text');
        await expect(text).toBeInViewport({ ratio: 1 });
        const [a, b] = [await text.boundingBox(), await format.boundingBox()];
        expect(a!.y + a!.height <= b!.y || a!.y >= b!.y + b!.height).toBe(true);
        await page.screenshot({
            path: `test-results/zz-0-26/hint-${size.width}.png`,
        });
        await page.keyboard.press('Escape');
        await expect(text).toHaveCount(0);
        await expect(client).toBeVisible();
    }
    await page.keyboard.press('Escape');

    // The compact display: closer rows, text as before, nothing a finger touches below 24 px, also after a reload.
    await page.goto('/projects');
    const row = page.locator('tbody tr').first();
    const wide = (await row.boundingBox())!.height;
    const size = () =>
        row
            .locator('td')
            .first()
            .evaluate((e) => getComputedStyle(e).fontSize);
    const text = await size();
    await fits(page, 'projects-usual');
    await page.goto('/settings/appearance');
    const saved = page.waitForResponse(
        (r) => r.request().method() === 'PUT' && r.status() < 400,
    );
    await page.getByTestId('compact').check();
    await saved;
    await expect(page.locator('html')).toHaveClass(/compact/);
    await fits(page, 'appearance');
    await page.goto('/projects');
    await expect(page.locator('html')).toHaveClass(/compact/);
    expect((await row.boundingBox())!.height).toBeLessThan(wide);
    expect(await size()).toBe(text);
    await fits(page, 'projects-compact');
    for (const path of ['/projects', '/tasks', '/timesheets', '/dashboard']) {
        await page.goto(path);
        expect(
            await page
                .locator('main')
                .locator('button, a[data-slot="button"], select, input')
                .evaluateAll(
                    (all) =>
                        all
                            .map((e) => e.getBoundingClientRect())
                            .filter(
                                (box) => box.height > 1 && box.height < 23.5,
                            ).length,
                ),
            path,
        ).toBe(0);
    }

    // People: found by a skill that was noted a moment ago.
    await page.goto('/admin/users');
    await confirmWithCode(page, 'display');
    await page.waitForURL('**/admin/users');
    const person = page.getByRole('row').filter({ hasText: 'E2E Leaver' });
    await person.getByTestId('more').tap();
    await page.getByTestId('describe').tap();
    const words = page.getByRole('dialog');
    await words.locator('input').first().fill('Zavarivanje');
    await page.keyboard.press('Enter');
    await page.screenshot({ path: 'test-results/zz-0-26/skills.png' });
    await page.getByTestId('dialog-save').click();
    const asked = page.locator('#confirm-again');

    if (await asked.isVisible({ timeout: 5_000 }).catch(() => false)) {
        await asked.fill(RECOVERY_CODES[0]);
        await page.getByTestId('confirm-again-submit').click();
        await page.getByTestId('dialog-save').click();
    }
    await expect(words).toHaveCount(0);
    await page.getByTestId('people-search').fill('zavariv');
    await page.getByTestId('people-search').press('Enter');
    await expect(page.locator('tbody tr')).toHaveCount(1);
    await expect(person).toContainText('Zavarivanje');
    await fits(page, 'people');

    // An Arabic word on a Bosnian page: in the font of the program, loaded for it alone; the rest as before (S-1821).
    await page.goto('/projects');
    await page.waitForLoadState('networkidle');
    // The built files have names without words, so the page itself says which font it has.
    const loaded = () =>
        page.evaluate(
            () =>
                [...document.fonts].filter(
                    (f) =>
                        /arabic words/i.test(f.family) && f.status === 'loaded',
                ).length,
        );
    expect(await loaded()).toBe(0);
    await page.locator('h1').evaluate((e) => {
        e.textContent = 'Projekti → شركة النور پارس';
    });
    await expect.poll(loaded).toBe(1);
    await page.evaluate(() => document.fonts.ready);
    const cdp = await page.context().newCDPSession(page);
    await cdp.send('DOM.enable');
    await cdp.send('CSS.enable');
    const { root } = await cdp.send('DOM.getDocument');
    const { nodeId } = await cdp.send('DOM.querySelector', {
        nodeId: root.nodeId,
        selector: 'h1',
    });
    const { fonts } = await cdp.send('CSS.getPlatformFontsForNode', { nodeId });
    const own = fonts.filter((f) => f.isCustomFont);
    expect(
        own.find((f) => /naskh/i.test(f.familyName))?.glyphCount,
        JSON.stringify(fonts),
    ).toBeGreaterThan(10);
    expect(own.some((f) => /mona/i.test(f.familyName))).toBe(true);
    await fits(page, 'arabic-word');

    // The logo: the preview shows the light area before saving, afterwards the sidebar does (S-1820).
    await page.goto('/admin/brand');
    await page.locator('#logo').setInputFiles({
        name: 'logo.png',
        mimeType: 'image/png',
        buffer: Buffer.from(
            'iVBORw0KGgoAAAANSUhEUgAAAAoAAAAKCAIAAAACUFjqAAAAEklEQVR4nGPg04jBgxhGpbEhAGyUOQn9C8nYAAAAAElFTkSuQmCC',
            'base64',
        ),
    });
    await page.getByTestId('logo-light').check();
    await page.getByTestId('logo-preview').scrollIntoViewIfNeeded();
    await fits(page, 'logo-preview');

    // A wide, dark logo gets the light area by itself, and the whole name stands below it (S-2125).
    await page.getByTestId('logo-light').uncheck();
    const drawn = await page.evaluate(() => {
        const canvas = document.createElement('canvas');
        canvas.width = 800;
        canvas.height = 110;
        canvas.getContext('2d')!.fillRect(20, 20, 760, 40);

        return canvas.toDataURL('image/png').split(',')[1];
    });
    await page.locator('#logo').setInputFiles({
        name: 'wide.png',
        mimeType: 'image/png',
        buffer: Buffer.from(drawn, 'base64'),
    });
    await expect(page.getByTestId('logo-light')).toBeChecked();
    const name = page.getByTestId('logo-preview').locator('span');
    const logo = page.getByTestId('logo-preview').locator('img');
    await expect
        .poll(async () => {
            const [n, l] = [await name.boundingBox(), await logo.boundingBox()];

            return n!.y - l!.y - l!.height;
        })
        .toBeGreaterThanOrEqual(0);
    expect(await name.evaluate((e) => e.scrollWidth - e.clientWidth)).toBe(0);

    // The keys of the page.
    await page.goto('/projects');
    // The key only does something once the page has started.
    await expect(page.locator('h1')).toBeVisible();
    await page.keyboard.press('?');
    await expect(page.getByTestId('keys')).toBeVisible();
    await fits(page, 'keys');
});
