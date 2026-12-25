/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import {
    confirmWithCode,
    lowControls,
    RECOVERY_CODES,
    sideways,
    signIn,
} from './support';

// Release 0.25 on a tablet held upright: the setup, new people, and a client with its tax. Synthetic data only.
test.use({
    viewport: { width: 768, height: 1024 },
    hasTouch: true,
    isMobile: true,
});

const SHOTS = 'test-results/zz-0-25';

async function fits(page: Page, name: string): Promise<void> {
    await page.screenshot({ path: `${SHOTS}/${name}.png`, fullPage: true });
    expect(await sideways(page), name).toBeLessThanOrEqual(0);
    expect(await lowControls(page.locator('main')), name).toEqual([]);
}

test('the basics, the usual week and a list of people (S-1787, S-1788, S-1801)', async ({
    page,
}) => {
    test.slow();
    await signIn(page, 'setup');
    await page.goto('/setup/basics');

    if (page.url().includes('confirm-password')) {
        await confirmWithCode(page, 'setup');
    }
    await expect(page.getByTestId('basics')).toBeVisible();
    // Documents exist, so country and currency only show.
    await expect(page.getByTestId('fixed').first()).toBeVisible();
    await fits(page, 'basics');

    await page.goto('/absences/usual');
    await expect(page.getByTestId('usual-week')).toBeVisible();
    await fits(page, 'usual');
    // A step of the setup leads back to it.
    await expect(page.locator('nav a[href$="/setup"]').first()).toBeVisible();

    await page.goto('/admin/users');

    if (page.url().includes('confirm-password')) {
        await confirmWithCode(page, 'setup');
        await page.waitForURL('**/admin/users');
    }
    await page.getByTestId('invite').click();
    await expect(page.getByRole('dialog')).toBeVisible();
    await page.screenshot({ path: `${SHOTS}/invite.png` });
    await page.keyboard.press('Escape');

    await page.getByTestId('invite-list').click();
    const dialog = page.getByRole('dialog');
    await dialog.locator('input[type="file"]').setInputFiles({
        name: 'ljudi.csv',
        mimeType: 'text/csv',
        buffer: Buffer.from(
            'Ime;E-mail;Uloge\nPrva Osoba;lista-1@example.test;Zaposlenik\nDruga Osoba;nije-adresa;Zaposlenik\n',
        ),
    });
    await dialog.locator('[type="submit"]').click();
    const result = page.getByTestId('people-list-result');
    await expect(result.locator('tbody tr')).toHaveCount(2);
    await page.screenshot({ path: `${SHOTS}/people-list.png` });
    expect(await sideways(page)).toBeLessThanOrEqual(0);
    await dialog.locator('[type="submit"]').click();
    await page.locator('#confirm-again').fill(RECOVERY_CODES[0]);
    await page.getByTestId('confirm-again-submit').click();
    await expect(page.getByTestId('confirm-again')).toHaveCount(0);
    await dialog.locator('[type="submit"]').click();
    await expect(dialog).toHaveCount(0);
    await expect(
        page.getByRole('row').filter({ hasText: 'lista-1@example.test' }),
    ).toBeVisible();
    await expect(page.getByText('nije-adresa')).toHaveCount(0);
});

test('an invited person is asked for name and language once (S-1790)', async ({
    page,
}) => {
    await signIn(page, 'newcomer', '**/start');
    await expect(page.locator('[name="name"]')).toHaveValue('E2E newcomer');
    // Not the one of the page before.
    await expect(page.locator('h1')).toHaveText('Dobro došli');
    await page.screenshot({ path: `${SHOTS}/start.png` });
    expect(await sideways(page)).toBeLessThanOrEqual(0);
    await page.locator('[name="name"]').fill('E2E Nova Osoba');
    await page.getByTestId('start-save').click();
    await page.waitForURL('**/dashboard');
    await page.goto('/projects');
    await expect(page).toHaveURL(/\/projects$/);
});

test('a client shows its tax, a draft adds up, and a deleted task comes back (S-1791, S-1800, S-1794)', async ({
    page,
}) => {
    test.slow();
    await signIn(page, 'taxcase');
    await page.goto('/crm/companies');
    await page.getByTestId('new-company').click();
    const dialog = page.getByRole('dialog');
    const field = (name: string) => dialog.locator(`[name="${name}"]`);
    // Behind the seeded client in every list: other specs take the first one.
    const client = `Porez GmbH ${Date.now().toString(36)}`;
    await field('name').fill(client);
    await field('address.line1').fill('Teststr. 1');
    await field('address.city').fill('Stuttgart');
    await field('address.country_code').selectOption('DE');
    await page.getByTestId('take-tax-country').click();
    await expect(field('tax.country_code')).toHaveValue('DE');
    await field('tax.tax_status').selectOption('eu_business');
    await field('tax.vat_id').fill('DE123456789');
    await expect(page.getByTestId('tax-case')).toContainText('bez poreza');
    await page.getByTestId('tax-case').scrollIntoViewIfNeeded();
    await page.screenshot({ path: `${SHOTS}/tax-case.png` });
    await page.getByTestId('save-company').click();
    await page.waitForURL(/\/crm\/companies\/[0-9a-z]{26}$/i);
    await fits(page, 'client');

    await page.goto('/invoices');
    await page.getByTestId('new-invoice').click();
    await page.getByTestId('kind-free').click();
    await field('company_id').selectOption({ label: 'E2E Customer GmbH' });
    await dialog.getByRole('button', { name: 'Dodaj stavku' }).click();
    await field('lines.0.description').fill('Pregled');
    await field('lines.0.quantity').fill('1');
    await field('lines.0.unit_price').fill('100');
    await page.getByTestId('dialog-save').click();
    await page.waitForURL(/\/invoices\/[0-9a-z]{26}$/i);
    await page.getByTestId('edit-invoice').click();
    const editor = page.getByTestId('draft-editor');
    await editor.locator('[name="lines.0.quantity"]').fill('3');
    // 3 x 100 and 17 % tax, before anything is saved.
    await expect(page.getByTestId('live-gross')).toContainText(/351[.,]00/);
    await page.getByTestId('live-totals').scrollIntoViewIfNeeded();
    await page.screenshot({ path: `${SHOTS}/live-totals.png` });
    expect(await sideways(page)).toBeLessThanOrEqual(0);
    page.on('dialog', (question) => void question.accept());
    await editor.getByTestId('editor-back').click();
    await expect(page.getByTestId('gross')).toContainText(/117[.,]00/);
    await page.getByTestId('draft-more').click();
    await page.getByTestId('discard-invoice').click();
    await page.getByTestId('dialog-save').click();
    await page.waitForURL(/\/invoices$/);

    await page.goto('/projects');
    await page.getByTestId('new-project').click();
    await field('name').fill('Obrisani zadaci');
    await field('budget_minutes').fill('60');
    await page.getByTestId('dialog-save').click();
    await expect(page).toHaveURL(/\/projects\/[0-9a-z]{26}$/i);
    const project = page.url().split('/').pop();
    await page.goto(`/tasks/projects/${project}/board`);
    await page.getByRole('button', { name: 'Novi zadatak' }).first().click();
    await field('title').fill('Vrati me');
    await page.getByTestId('dialog-save').click();
    await page.getByTestId('card').getByRole('link').first().click();
    await page.waitForURL(/\/tasks\/[0-9a-z]{26}/i);
    await page.getByTestId('delete-task').click();
    await page.waitForURL(/\/tasks\?project=/);
    await page.goto(`/tasks/projects/${project}/deleted`);
    await expect(page.getByText('Vrati me')).toBeVisible();
    await fits(page, 'deleted');
    await page.getByTestId('restore-task').click();
    await expect(page.getByTestId('restore-task')).toHaveCount(0);
    await page.goto(`/tasks/projects/${project}/board`);
    await expect(page.getByTestId('card')).toContainText('Vrati me');
});
