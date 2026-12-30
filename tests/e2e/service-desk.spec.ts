/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { createHmac } from 'node:crypto';
import { mkdirSync, readFileSync } from 'node:fs';
import { DatabaseSync } from 'node:sqlite';
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { E2E_ENV } from '../../playwright.config';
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

/** The question that otherwise goes out a day after the closing (S-1906), and the address of its link. */
function ask(number: number): string {
    const id = '01E2ERATNG0000000000000000';
    const database = new DatabaseSync(E2E_ENV.DB_DATABASE, { timeout: 5_000 });
    const now = new Date().toISOString().slice(0, 19).replace('T', ' ');

    try {
        database
            .prepare(
                `insert into service_ratings (id, tenant_id, service_request_id, user_id, email, closed_at, asked_at, created_at, updated_at)
                 select ?, r.tenant_id, r.id, u.id, u.email, ?, ?, ?, ? from service_requests r join users u on u.email = ? where r.number = ?`,
            )
            .run(id, now, now, now, now, CONTACT, number);
    } finally {
        database.close();
    }

    const secret =
        process.env.APP_KEY ??
        /^APP_KEY=(.*)$/m.exec(readFileSync('.env', 'utf8'))?.[1].trim() ??
        '';
    const key = createHmac('sha256', secret)
        .update(`service-rating|${id}|${CONTACT}`)
        .digest('hex')
        .slice(0, 40);

    return `/service-desk/ratings/${id}/${key}`;
}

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
    test.slow();
    const portal = await (await browser.newContext()).newPage();
    await portal.goto('/login');
    await portal.locator('[name="email"]').fill(CONTACT);
    await portal.locator('[name="password"]').fill(PASSWORD);
    await portal.locator('[name="password"]').press('Enter');
    await portal.waitForURL('**/portal');
    await fits(portal, 'portal-home');
    await portal.goto('/portal/help');
    await fits(portal, 'portal-help');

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
        ['/service-desk/reports/targets', 'desk-report-empty'],
        ['/service-desk/settings', 'desk-settings'],
        ['/service-desk/settings/kinds', 'desk-kinds'],
    ]) {
        await staff.goto(path);
        await fits(staff, shot);
    }

    await staff.getByTestId('new-kind').click();
    await staff.getByTestId('add-question').click();
    await fits(staff, 'desk-kind');

    // A mail of somebody nobody knows waits, and becomes a request by the keyboard (S-1977).
    await staff.goto('/service-desk/mails');
    await fits(staff, 'desk-mails');
    await staff
        .getByRole('link', { name: 'A question about the scanner' })
        .click();
    await expect(staff.getByTestId('mail-text')).toContainText(
        'the scanner is slow since Monday.',
    );
    await fits(staff, 'desk-mail');
    await staff
        .locator('[name="company_id"]')
        .selectOption({ label: 'E2E Customer GmbH' });
    await staff
        .getByTestId('make-request')
        .locator('button[type="submit"]')
        .focus();
    await staff.keyboard.press('Enter');
    await staff.waitForURL('**/service-desk/requests/*');
    await expect(
        staff.getByText('the scanner is slow since Monday.'),
    ).toBeVisible();
    await fits(staff, 'desk-by-mail');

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

    // Mailboxes, right after the confirmation; without one yet, the form is open (S-1976).
    await staff.goto('/service-desk/settings/mailboxes');
    await expect(
        staff.getByTestId('mailbox').locator('[name="host"]'),
    ).toBeVisible();
    await fits(staff, 'desk-mailbox');

    // Hours of service and targets, a request entered during a call, and the way through the queue by keyboard
    // (S-1897, S-1899, S-1900, S-1972).
    await staff.goto('/service-desk/settings/targets');
    await fits(staff, 'desk-targets');
    await staff.getByTestId('new-hours').click();
    await staff.locator('[name="name"]').fill('E2E week');
    await fits(staff, 'desk-hours');
    await staff.getByRole('dialog').locator('button[type="submit"]').click();
    await staff.getByTestId('new-targets').click();
    await staff.locator('[name="targets.normal.reply"]').fill('4:00');
    await staff.locator('[name="targets.normal.solve"]').fill('8:00');
    await fits(staff, 'desk-target');
    await staff.getByRole('dialog').locator('button[type="submit"]').click();
    await expect(staff.getByRole('dialog')).toHaveCount(0);

    await staff.goto('/service-desk/requests/new');
    await staff
        .locator('[name="company_id"]')
        .selectOption({ label: 'E2E Customer GmbH' });
    await staff.locator('[name="requester_name"]').fill('Lena');
    await staff.locator('[name="subject"]').fill('Scanner is slow');
    await staff.locator('[name="body"]').fill('Since noon.');
    await fits(staff, 'desk-enter');
    await staff.getByTestId('enter').click();
    await expect(staff.getByText('Since noon.')).toBeVisible();
    await fits(staff, 'desk-clock');
    // Answered within its hours, so it counts as met (S-1907).
    await staff.getByTestId('reply').click();
    await staff.locator('[name="reply"]').fill('We clean the glass.');
    await staff.getByTestId('send-reply').click();
    await expect(staff.getByText('We clean the glass.')).toBeVisible();
    await staff.goto('/service-desk/reports/targets');
    await expect(staff.getByTestId('report')).toContainText(
        'E2E Customer GmbH',
    );
    await fits(staff, 'desk-report');

    await staff.goto('/service-desk?queue=open');
    await expect(staff.getByTestId('request-row')).toHaveCount(3);
    await fits(staff, 'desk-queue');
    await staff.keyboard.press('j');
    await staff.keyboard.press('Enter');
    await expect(staff.getByTestId('queue-position')).toContainText('1');
    const first = await staff.locator('h1').first().textContent();
    await staff.keyboard.press('j');
    await expect(staff.locator('h1').first()).not.toHaveText(first ?? '');
    await fits(staff, 'desk-next');

    // The customer says that it is solved, and that it is not (S-1996).
    await portal.goto('/portal/requests/1001');
    await portal.getByTestId('solved').click();
    await expect(portal.getByTestId('again-form')).toBeVisible();
    await fits(portal, 'portal-solved');

    // The satisfaction page before anybody was asked, the switches, the question in the portal and behind the link of
    // the mail, and the figures (S-2003, S-1906, S-2005).
    await staff.goto('/service-desk/reports/satisfaction');
    await expect(
        staff.getByText('Još niko nije pitan', { exact: true }),
    ).toBeVisible();
    await fits(staff, 'desk-satisfaction-none');
    await staff.goto('/service-desk/settings');
    await staff.locator('[name="ratings"]').check();
    await staff.locator('[name="rules_close"]').check();
    await fits(staff, 'desk-settings-ratings');
    const saved = staff.waitForResponse((r) => r.request().method() !== 'GET');
    await staff
        .locator('form')
        .filter({ has: staff.getByTestId('ratings') })
        .locator('button[type="submit"]')
        .click();
    await saved;
    await staff.reload();
    await expect(staff.locator('[name="ratings"]')).toBeChecked();
    await expect(staff.locator('[name="rules_close"]')).toBeChecked();

    const link = ask(1001);
    await portal.goto('/portal/requests/1001');
    await fits(portal, 'portal-rate');
    // By its value: the test of the products leaves this contact with another language.
    await portal.locator('[name="score"][value="2"]').check();
    await portal.getByTestId('rate-form').locator('button').click();
    await expect(
        portal.getByTestId('rating').getByRole('status'),
    ).toContainText('2');
    await fits(portal, 'portal-rated');
    const guest = await (await browser.newContext()).newPage();
    await guest.goto(link);
    await fits(guest, 'link-rate');
    await guest.locator('[name="score"][value="4"]').check();
    await guest.locator('[name="comment"]').fill('Fast, once you came');
    await guest.getByTestId('rate-form').locator('button').focus();
    await guest.keyboard.press('Enter');
    await expect(guest.getByTestId('said')).toBeVisible();
    await fits(guest, 'link-rated');
    await staff.goto('/service-desk/reports/satisfaction');
    await expect(staff.getByTestId('answers')).toContainText(
        'Fast, once you came',
    );
    await expect(staff.getByTestId('satisfaction-total')).toContainText(
        'Odgovorilo 1 od 1',
    );
    await fits(staff, 'desk-satisfaction');
    await portal.goto('/portal/requests/1001');
    await portal.locator('[name="again"]').fill('Since this morning again');
    await portal.getByTestId('again-form').locator('button').click();
    await expect(portal.getByText('Since this morning again')).toBeVisible();
    await expect(portal.getByTestId('solved')).toBeVisible();

    // From right to left, for staff and for the customer.
    await staff.goto('/settings/profile');
    await staff.locator('select[name="locale"]').selectOption('ar');
    await staff.getByTestId('update-profile-button').click();
    await expect(staff.locator('html')).toHaveAttribute('dir', 'rtl');
    for (const [path, shot] of [
        ['/service-desk?queue=open', 'rtl-queue'],
        ['/service-desk/settings/targets', 'rtl-targets'],
        ['/service-desk/reports/targets', 'rtl-report'],
        ['/service-desk/requests/new', 'rtl-enter'],
        ['/service-desk/reports/satisfaction', 'rtl-satisfaction'],
    ]) {
        await staff.goto(path);
        await fits(staff, shot);
    }
    await staff.goto('/service-desk?queue=open');
    await staff.getByTestId('request-row').first().locator('a').first().click();
    await expect(staff.getByTestId('history')).toBeVisible();
    await fits(staff, 'rtl-staff-request');

    await portal.goto('/portal/settings');
    await portal.locator('[name="locale"]').selectOption('ar');
    await portal.locator('form button[type="submit"]').click();
    await expect(portal.locator('html')).toHaveAttribute('dir', 'rtl');
    for (const [path, shot] of [
        ['/portal', 'rtl-home'],
        ['/portal/new', 'rtl-new'],
        ['/portal/help', 'rtl-help'],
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
