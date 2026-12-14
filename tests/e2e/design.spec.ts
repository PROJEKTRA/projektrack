/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import { confirmWithCode, signIn } from './support';

// BL-067, BL-068: an administrator changes the look of the invoice and adds a field.
test('saves the invoice design with an own field and shows a sample', async ({
    page,
}) => {
    await signIn(page, 'design');
    await page.goto('/invoices/design');
    // The design asks for a code first and comes back.
    await confirmWithCode(page, 'design');
    await page.waitForURL('**/invoices/design');

    await page.locator('[name="layout"]').selectOption('custom');
    await page.locator('[name="font"]').selectOption('serif');
    await page.locator('[name="logo_position"]').selectOption('end');
    await page.getByTestId('column-up-net').click();
    await page.getByTestId('add-field').click();
    await page.locator('[name="fields.0.label"]').fill('Broj ugovora');

    const sample = await page.request.get(
        (await page.getByTestId('preview-design').getAttribute('href')) ?? '',
    );
    expect(sample.headers()['content-type']).toContain('application/pdf');

    // Reload only after the save came back, or it is cut off.
    const saved = page.waitForResponse(
        (r) => r.request().redirectedFrom()?.method() === 'PUT',
    );
    await page.getByTestId('save-design').click();
    expect((await saved).ok()).toBe(true);
    await page.reload();
    await expect(page.locator('[name="font"]')).toHaveValue('serif');
    await expect(page.locator('[name="fields.0.label"]')).toHaveValue(
        'Broj ugovora',
    );
});
