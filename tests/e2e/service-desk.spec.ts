/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mkdirSync } from 'node:fs';
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import {
    business,
    confirmWithCode,
    PASSWORD,
    sideways,
    signIn,
} from './support';

// A contact of a customer sends a request in the portal, staff answer it in the task, and the contact reads the
// answer (S-1895, S-1896, S-1973). On a tablet both ways, and from right to left (S-1975).
test.use({ viewport: { width: 768, height: 1024 }, actionTimeout: 60_000 });

const SHOTS = 'test-results/zz-desk';
const CONTACT = 'e2e-contact@customer.example.test';

test.beforeAll(() => {
    mkdirSync(SHOTS, { recursive: true });
    business(true, ['servicedesk']);
});
test.afterAll(() => business(false, ['servicedesk']));

/** Nothing reaches past the screen, upright and across. */
async function fits(page: Page, shot: string): Promise<void> {
    await expect(page.locator('h1').first()).toBeVisible();

    for (const [width, height] of [
        [768, 1024],
        [1024, 768],
    ]) {
        await page.setViewportSize({ width, height });
        await page.screenshot({
            path: `${SHOTS}/${shot}-${width}.png`,
            fullPage: true,
        });
        expect.soft(await sideways(page), shot).toBeLessThanOrEqual(0);
    }

    await page.setViewportSize({ width: 768, height: 1024 });
}

test('a request goes from the portal to the task and its answer back', async ({
    browser,
}) => {
    const portal = await (await browser.newContext()).newPage();
    await portal.goto('/login');
    await portal.locator('[name="email"]').fill(CONTACT);
    await portal.locator('[name="password"]').fill(PASSWORD);
    await portal.locator('[name="password"]').press('Enter');
    await portal.waitForURL('**/portal');
    await fits(portal, 'portal-home');

    await portal.goto('/portal/new');
    await portal.locator('[name="subject"]').fill('Printer does not print');
    await portal.locator('[name="body"]').fill('It hums and stops.');
    await fits(portal, 'portal-new');
    // The keyboard alone sends it.
    await portal.locator('form button[type="submit"]').focus();
    await portal.keyboard.press('Enter');
    await portal.waitForURL('**/portal/requests/1001');
    await fits(portal, 'portal-request');

    const staff = await (await browser.newContext()).newPage();
    await signIn(staff, 'desk');
    await staff.goto('/service-desk');
    await fits(staff, 'desk-list');
    await staff
        .getByRole('link', { name: 'Printer does not print' })
        .first()
        .click();
    await expect(staff.getByText('It hums and stops.')).toBeVisible();
    await fits(staff, 'desk-request');
    await staff.getByTestId('reply').click();
    await staff.locator('[name="reply"]').fill('We come at 10:00');
    await fits(staff, 'desk-reply');
    await staff.getByTestId('send-reply').click();
    await expect(staff.getByText('We come at 10:00')).toBeVisible();

    await portal.goto('/portal/requests/1001');
    await expect(portal.getByText('We come at 10:00')).toBeVisible();
    await expect(portal.getByText('E2E desk')).toHaveCount(0);
    expect((await portal.goto('/dashboard'))?.status()).toBe(404);
    await fits(portal, 'portal-closed');

    for (const [path, shot] of [
        ['/service-desk/settings', 'desk-settings'],
        ['/service-desk/settings/kinds', 'desk-kinds'],
    ]) {
        await staff.goto(path);
        await fits(staff, shot);
    }

    await staff.getByTestId('new-kind').click();
    await staff.getByTestId('add-question').click();
    await fits(staff, 'desk-kind');

    await staff.goto('/crm/companies');
    await staff.getByRole('link', { name: 'E2E Customer GmbH' }).click();
    await expect(staff.getByTestId('portal-card')).toBeVisible();
    await fits(staff, 'customer');

    // The list of people names the role of the contact.
    await staff.goto('/admin/users');
    await confirmWithCode(staff, 'desk');
    await staff.waitForURL('**/admin/users');
    await expect(
        staff.getByRole('row').filter({ hasText: CONTACT }),
    ).toContainText('Klijent');

    // From right to left.
    await portal.goto('/portal/settings');
    await portal.locator('[name="locale"]').selectOption('ar');
    await portal.locator('form button[type="submit"]').click();
    await expect(portal.locator('html')).toHaveAttribute('dir', 'rtl');
    for (const [path, shot] of [
        ['/portal', 'rtl-home'],
        ['/portal/new', 'rtl-new'],
        ['/portal/requests/1001', 'rtl-request'],
    ]) {
        await portal.goto(path);
        await fits(portal, shot);
    }

    // The second step to sign in is offered until the person says "not now" (S-1893).
    await portal.goto('/portal');
    await portal.getByTestId('second-step').getByRole('button').focus();
    await portal.keyboard.press('Enter');
    await expect(portal.getByTestId('second-step')).toHaveCount(0);
    await portal.reload();
    await expect(portal.locator('h1').first()).toBeVisible();
    await expect(portal.getByTestId('second-step')).toHaveCount(0);

    // The access ends: before the next reply, staff read that nobody at the customer reads it.
    await staff.goto('/crm/companies');
    await staff.getByRole('link', { name: 'E2E Customer GmbH' }).click();
    await staff.getByTestId('close-account').first().click();
    await staff.getByRole('dialog').locator('button[type="submit"]').click();
    await expect(staff.getByRole('dialog')).toHaveCount(0);
    await staff.goto('/service-desk');
    await staff
        .getByRole('link', { name: 'Printer does not print' })
        .first()
        .click();
    await expect(staff.getByTestId('nobody-reads')).toBeVisible();
    await fits(staff, 'desk-nobody-reads');
});
