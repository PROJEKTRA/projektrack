/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import type { Locator, Page } from '@playwright/test';
import { signIn } from './support';

// S-1746: the overview of the work roles on a tablet. Synthetic data only. The seed has no
// work roles, so the role with history gets its history here (a rate), and is retired at the end.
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

const sideways = (page: Page) =>
    page.evaluate(() => document.documentElement.scrollWidth);

/** Creates a role through the dialog and returns its card, found again by id after a rename. */
async function createRole(page: Page, name: string): Promise<Locator> {
    const dialog = page.getByRole('dialog');

    await page.getByTestId('new-role').tap();
    await dialog.locator('[name="name"]').fill(name);
    await page.getByTestId('dialog-save').tap();
    await expect(dialog).toBeHidden();

    const card = page
        .locator('li[data-test^="role-"]')
        .filter({ has: page.getByRole('heading', { name }) });
    await expect(card).toHaveCount(1);

    return page.getByTestId((await card.getAttribute('data-test'))!);
}

test('work roles are created, assigned, renamed and deleted on a tablet; a role with history stays (S-1746)', async ({
    page,
}) => {
    test.slow();
    await signIn(page, 'workroles');

    const dialog = page.getByRole('dialog');
    const field = (name: string) => dialog.locator(`[name="${name}"]`);
    const save = page.getByTestId('dialog-save');
    // A server that is reused keeps earlier roles: every run takes names of its own.
    const tag = `E2E ${Date.now()}`;
    const first = `${tag} arhitekta`;
    const renamed = `${tag} konsultant`;
    const kept = `${tag} sa cijenom`;
    const person = 'E2E workroles';

    // The menu leads to the page; its area may be folded.
    const link = page
        .locator('[data-sidebar="content"]')
        .getByRole('link', { name: 'Radne uloge', exact: true });
    const group = page.getByTestId('nav-group-money');
    await expect(group).toBeVisible();
    if ((await group.getAttribute('aria-expanded')) !== 'true') {
        await group.tap();
    }
    await link.tap();
    await page.waitForURL('**/rates/job-roles');
    await expect(
        page.getByRole('heading', { level: 1, name: 'Radne uloge' }),
    ).toBeVisible();

    const card = await createRole(page, first);

    await card.getByTestId(/^assign-/).tap();
    await field('user_id').selectOption({ label: person });
    await save.tap();
    await expect(dialog).toBeHidden();
    await expect(card).toContainText(person);

    await card.getByTestId(/^add-project-/).tap();
    await field('project_id').selectOption({ label: 'Report project' });
    await field('user_id').selectOption({ label: person });
    await save.tap();
    await expect(dialog).toBeHidden();
    await expect(card).toContainText('Report project');

    await card.getByTestId(/^rename-role-/).tap();
    await expect(field('name')).toHaveValue(first);
    await field('name').fill(renamed);
    await save.tap();
    await expect(dialog).toBeHidden();
    await expect(card.getByRole('heading', { level: 2 })).toContainText(
        renamed,
    );
    await expect(card).toContainText(person);

    await page.screenshot({
        path: 'test-results/zz-preview/work-roles-1024.png',
        fullPage: true,
    });

    // Held upright.
    await page.setViewportSize({ width: 768, height: 1024 });
    expect(
        await page.evaluate(() => matchMedia('(pointer: coarse)').matches),
    ).toBe(true);
    expect(await sideways(page)).toBeLessThanOrEqual(768);
    const content = page.locator('div.space-y-6', {
        has: page.getByTestId('new-role'),
    });
    expect(await low(content)).toEqual([]);
    await page.screenshot({
        path: 'test-results/zz-preview/work-roles-768.png',
        fullPage: true,
    });

    for (const opener of [/^assign-/, /^add-project-/, /^rename-role-/]) {
        await card.getByTestId(opener).tap();
        await expect(dialog).toBeVisible();
        expect(await low(dialog)).toEqual([]);
        await dialog.getByRole('button', { name: 'Otkaži' }).tap();
        await expect(dialog).toBeHidden();
    }

    // The dialog lists what goes with the role.
    await card.getByTestId(/^delete-role-/).tap();
    const what = page.getByTestId('delete-dialog');
    await expect(what).toContainText('uklanjaju ove dodjele');
    await expect(what.getByRole('listitem')).toHaveCount(2);
    await expect(what).toContainText(person);
    await expect(what).toContainText('Report project');
    expect(await low(dialog)).toEqual([]);
    expect(await sideways(page)).toBeLessThanOrEqual(768);
    await save.tap();
    await expect(dialog).toBeHidden();
    await expect(card).toHaveCount(0);
    // Gone on the server too, not only from the page in hand.
    await page.reload();
    await expect(page.getByTestId('new-role')).toBeVisible();
    await expect(page.getByText(renamed)).toHaveCount(0);

    // A role that a rate names.
    await page.setViewportSize({ width: 1024, height: 768 });
    const history = await createRole(page, kept);

    await page.goto('/rates');
    await page.getByTestId('new-rate').tap();
    await field('scope').selectOption('job_role');
    await field('scope_id').selectOption({ label: kept });
    await field('rate').fill('50');
    await save.tap();
    await expect(dialog).toBeHidden();

    await page.goto('/rates/job-roles');
    await expect(history).toContainText('1 cijena');
    await history.getByTestId(/^delete-role-/).tap();
    await expect(what).toContainText('ne može obrisati');
    await expect(what.getByRole('listitem')).toHaveText(['1 cijena']);
    // Nothing to delete with: the one action left is to retire it.
    await expect(save).toHaveText('Povuci');
    await save.tap();
    await expect(dialog).toBeHidden();
    await expect(history).toContainText('Povučena');

    // Retired, it is still there and offers no action but to close.
    await history.getByTestId(/^delete-role-/).tap();
    await expect(what).toContainText('1 cijena');
    await expect(save).toHaveCount(0);
});
