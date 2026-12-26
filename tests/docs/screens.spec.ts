/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { expect, test } from '@playwright/test';
import { confirmWithCode, PASSWORD, totp, USERS } from '../e2e/support';

// The page of the program, as the guides name it, and its address.
const PAGES: Record<string, string> = {
    dashboard: '/dashboard',
    'timesheets-day': '/timesheets/day',
    'timesheets-week': '/timesheets',
    'timesheets-calendar': '/timesheets/calendar',
    'timesheets-approvals': '/timesheets/approvals',
    'timesheets-periods': '/timesheets/periods',
    'absences-absences': '/absences',
    'expenses-expenses': '/expenses',
    'projects-projects': '/projects',
    'projects-templates': '/projects/templates',
    'servicereports-reports': '/service-reports',
    'quotes-quotes': '/quotes',
    'crm-companies': '/crm/companies',
    'rates-rates': '/rates',
    'invoices-invoices': '/invoices',
    'invoices-accounting': '/invoices/accounting',
    'admin-users': '/admin/users',
    'admin-settings': '/admin/settings',
    'admin-modules': '/admin/modules',
    'admin-integrations': '/admin/integrations',
};

// A person per language (database/seeders/DocsSeeder.php).
const PEOPLE = { bs: 'crawl', en: 'flow', de: 'boss', ar: 'ar' } as const;

for (const [locale, who] of Object.entries(PEOPLE)) {
    test(`pictures in ${locale}`, async ({ page }) => {
        await page.goto('/login');
        await page.locator('#email').fill(USERS[who].email);
        await page.locator('#password').fill(PASSWORD);
        await page.getByTestId('login-button').click();
        await page.waitForURL('**/two-factor-challenge');
        await page.locator('#otp').pressSequentially(totp(USERS[who].secret));
        await page.locator('form button[type="submit"]').first().click();
        await page.waitForURL('**/dashboard');

        for (const [name, address] of Object.entries(PAGES)) {
            await page.goto(address);

            // The pages of the administration ask who it is, once.
            if (page.url().includes('confirm-password')) {
                await confirmWithCode(page, who);
                await page.waitForURL(`**${address}`);
            }

            await page.waitForLoadState('networkidle');
            // A picture of another page would explain the wrong thing.
            expect(new URL(page.url()).pathname).toBe(address);
            await page.screenshot({
                path: `test-results/screens/${locale}/${name}.png`,
            });
        }
    });
}
