/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, test } from '@playwright/test';
import { lowControls, lowestLink, sideways, signIn } from './support';

// S-1753: a list of clients is checked, shown and only then imported, on a tablet. Synthetic data only.
test.use({
    viewport: { width: 1024, height: 768 },
    hasTouch: true,
    isMobile: true,
});

const SHOTS = 'test-results/zz-0-18';

test('the import of clients shows new, double and faulty rows and creates only the new one (S-1753)', async ({
    page,
}) => {
    test.slow();
    await signIn(page, 'clientimport');
    // Behind the seeded client in every list: other specs take the first one.
    const fresh = `Uvezeni klijent ${Date.now().toString(36)}`;
    const faulty = `${fresh} bez grada`;
    const list = page.locator('main table');
    const search = async (text: string) => {
        await page.goto('/crm/companies');
        await page.getByRole('searchbox').fill(text);
        await page.getByRole('searchbox').press('Enter');
        await page.waitForURL(/search=/);
    };

    await page.goto('/crm/companies');
    await page.getByTestId('import-companies').tap();
    const dialog = page.getByRole('dialog');
    const save = page.getByTestId('dialog-save');
    await dialog.locator('[name="file"]').setInputFiles({
        name: 'klijenti.csv',
        mimeType: 'text/csv',
        buffer: Buffer.from(
            [
                'name;line1;postal_code;city;country_code;vat_id',
                `${fresh};Testna 5;72000;Zenica;BA;`,
                'E2E Customer GmbH;Testna 9;72270;Travnik;BA;',
                `${faulty};Testna 7;72000;;BA;`,
                '',
            ].join('\n'),
        ),
    });
    await expect(page.getByTestId('file-name')).toHaveText('klijenti.csv');
    await save.tap();

    const result = page.getByTestId('import-result');
    await expect(result).toContainText(
        'Pročitano redova: 3 · Novi: 1 · Već postoje: 1 · S greškom: 1',
    );
    const row = (text: string) =>
        result.locator('tbody tr').filter({ hasText: text });
    await expect(row(`${fresh}Zenica`)).toContainText('Novi');
    await expect(row('E2E Customer GmbH').first()).toContainText('Već postoji');
    await expect(row('E2E Customer GmbH').first()).toContainText(/C-\d{5}/);
    await expect(row(faulty)).toContainText('S greškom');
    await expect(save).toHaveText('Uvezi nove klijente: 1');
    await page.screenshot({ path: `${SHOTS}/client-import-1024.png` });
    await page.setViewportSize({ width: 768, height: 1024 });
    expect.soft(await sideways(page), 'preview').toBeLessThanOrEqual(0);
    expect.soft(await lowControls(dialog), 'preview').toEqual([]);
    await page.screenshot({ path: `${SHOTS}/client-import-768.png` });

    // Nothing is saved by looking at it.
    const other = await page.context().newPage();
    await other.goto('/crm/companies');
    await expect(other.getByText(fresh)).toHaveCount(0);
    await other.close();

    await page.setViewportSize({ width: 1024, height: 768 });
    await save.tap();
    await expect(dialog).toBeHidden();
    await expect(
        page.getByText('Uvezeno klijenata: 1. Već postoje: 1.'),
    ).toBeVisible();
    await page.screenshot({
        path: `${SHOTS}/client-import-done-1024.png`,
        fullPage: true,
    });

    // The search of the server finds the new one once, the faulty one never and no second seeded one.
    await search(fresh);
    await expect(list.getByRole('link', { name: fresh })).toHaveCount(1);
    await expect(list).not.toContainText(faulty);
    await search('E2E Customer GmbH');
    await expect(
        list.getByRole('link', { name: 'E2E Customer GmbH', exact: true }),
    ).toHaveCount(1);

    await page.setViewportSize({ width: 768, height: 1024 });
    expect.soft(await sideways(page), 'list').toBeLessThanOrEqual(0);
    expect.soft(await lowestLink(page), 'client').toBeGreaterThanOrEqual(39.5);
    expect
        .soft(
            await lowControls(
                page.locator('div.space-y-6').filter({
                    has: page.getByTestId('import-companies'),
                }),
            ),
            'list',
        )
        .toEqual([]);
    await page.screenshot({
        path: `${SHOTS}/client-list-768.png`,
        fullPage: true,
    });
});
