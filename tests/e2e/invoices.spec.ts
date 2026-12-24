/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import { confirmWithCode, signIn } from './support';

// S-0961 to S-0966: draft, issue, pay. Seller and customer come from E2eSeeder.
test('issues an invoice and records its payment', async ({ page }) => {
    await signIn(page, 'invoices');
    await page.goto('/invoices');
    await page.getByTestId('new-invoice').click();
    await page.getByTestId('kind-free').click();
    const dialog = page.getByRole('dialog');
    const field = (name: string) => dialog.locator(`[name="${name}"]`);
    await dialog.getByRole('button', { name: 'Dodaj stavku' }).click();
    await field('lines.0.description').fill('Savjetovanje');
    await field('lines.0.quantity').fill('2');
    await field('lines.0.unit_price').fill('100,50');
    await page.getByTestId('dialog-save').click();

    await expect(page.getByTestId('gross')).toContainText(/235[.,]17/);
    // The editor of the draft saves text and reference in one go.
    await page.getByTestId('edit-invoice').click();
    const editor = page.getByTestId('draft-editor');
    await editor.locator('[name="intro"]').fill('Hvala na saradnji.');
    await editor.locator('[name="po_number"]').fill('NAR-77');
    await page.getByTestId('save-draft').click();
    await expect(editor).toHaveCount(0);
    await expect(page.getByText('NAR-77')).toBeVisible();
    await expect(page.getByTestId('gross')).toContainText(/235[.,]17/);
    // A seller in Bosnia and Herzegovina issues only with the fiscal receipt number, which a
    // draft takes without asking for anything. Issuing asks for a code first and comes back.
    await expect(page.getByTestId('finalize')).toBeDisabled();
    await page.getByTestId('draft-fiscal').click();
    await field('fiscal_reference').fill('BF-E2E-1');
    await page.getByTestId('dialog-save').click();
    await page.getByTestId('finalize').click();
    await confirmWithCode(page, 'invoices');
    await page.getByTestId('finalize').click();
    await page.getByTestId('dialog-save').click();
    await expect(
        page.getByRole('heading', { name: /INV-20\d\d-0001/ }),
    ).toBeVisible();

    const download = page.waitForEvent('download');
    await page.getByRole('link', { name: 'PDF' }).click();
    expect((await download).suggestedFilename()).toMatch(/^INV-.*\.pdf$/);

    // S-1702: the same document in a window over the page; Escape returns to the button.
    await page.getByTestId('preview').click();
    const preview = page.getByRole('dialog');
    await expect(
        preview.getByRole('heading', { name: /INV-20/ }),
    ).toBeVisible();
    await expect(preview.getByRole('link', { name: 'Preuzmi' })).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(preview).toHaveCount(0);
    await expect(page.getByTestId('preview')).toBeFocused();

    await page.getByTestId('pay').click();
    await field('amount').fill('235,17');
    await page.getByTestId('dialog-save').click();
    await expect(page.getByText('Plaćena')).toBeVisible();
});
