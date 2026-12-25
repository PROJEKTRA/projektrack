/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import { BASE_URL } from '../../playwright.config';
import { PASSWORD, sideways } from './support';

const START = `http://start.localhost:${new URL(BASE_URL).port}/signup`;

test('a company asks for a workspace, in the language it chooses (S-1776)', async ({
    page,
}) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(START);
    await page.locator('input[name=company]').fill('Beispiel GmbH');
    await page.locator('select[name=locale]').selectOption('de');
    await expect(
        page.getByRole('heading', { name: 'Arbeitsbereich für Ihre Firma' }),
    ).toBeVisible();
    // What was typed is still there.
    await expect(page.locator('input[name=company]')).toHaveValue(
        'Beispiel GmbH',
    );
    await page.locator('select[name=country]').selectOption('DE');
    await page.locator('input[name=name]').fill('Bea Beispiel');
    await page.getByRole('button', { name: 'Link senden' }).click();
    await expect(page.locator('input[name=email]')).toHaveAttribute(
        'aria-invalid',
        'true',
    );
    await page.locator('input[name=email]').fill('bea@example.test');
    expect(await sideways(page)).toBe(0);
    await page.getByRole('button', { name: 'Link senden' }).click();
    await expect(
        page.getByRole('heading', { name: 'Sehen Sie in Ihr Postfach' }),
    ).toBeVisible();
});

test('the link of the mail opens the workspace at an address of its own, and the guide begins (S-1776)', async ({
    page,
}) => {
    const link = `${START}/01kdaaaaaaaaaaaaaaaaaaaaaa/${'e2e'.repeat(20)}?language=bs`;
    await page.goto(link);
    await expect(page.getByText('Primjer d.o.o.')).toBeVisible();
    await page.getByRole('button', { name: 'Otvori sada' }).click();
    await page.waitForURL(/\/\/[a-z0-9]{12}\.start\.localhost:\d+\/reset-/);
    await page.locator('#password').fill(PASSWORD);
    await page.locator('#password_confirmation').fill(PASSWORD);
    await page.getByTestId('reset-password-button').click();
    await page.waitForURL(/\.start\.localhost:\d+\/login/);

    await page.goto(link);
    await expect(page.getByText('Ovaj link više ne važi')).toBeVisible();
});
