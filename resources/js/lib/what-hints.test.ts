// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only
// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { existsSync, readFileSync } from 'node:fs';
import { expect, it } from 'vitest';
import FileDrop from '@/components/FileDrop.vue';

/** Where two things are mixed up, and the module that must be on for it (S-2117). */
const HINTS: [file: string, key: string, module?: string][] = [
    ['modules/Quotes/resources/js/pages/Quotes.vue', 'hint.client'],
    ['modules/Invoices/resources/js/pages/Invoice.vue', 'hint.cancel'],
    [
        'modules/Projects/resources/js/components/PackageDialog.vue',
        'vs.package_task',
        'work',
    ],
    ['modules/Work/resources/js/components/TaskDialog.vue', 'vs.package_task'],
    [
        'modules/Projects/resources/js/components/ContractDialog.vue',
        'hint.contract_type',
    ],
    [
        'modules/Expenses/resources/js/pages/Expenses.vue',
        'vs.expense_incoming',
        'einvoice_inbound',
    ],
    [
        'ee/modules/EinvoiceInbound/resources/js/pages/IncomingInvoices.vue',
        'vs.expense_incoming',
        'expenses',
    ],
    ['ee/modules/ServiceDesk/resources/js/pages/Enter.vue', 'vs.task_request'],
];

it('stands at the places where a person decides between two things, and only with both of them', () => {
    const texts = JSON.parse(
        readFileSync('lang/bs/core.json', 'utf8'),
    ) as Record<string, string>;

    // The source of the Community edition has no commercial modules.
    for (const [file, key, module] of HINTS.filter(
        ([file]) => !file.startsWith('ee/') || existsSync('ee/modules'),
    )) {
        const source = readFileSync(file, 'utf8');
        expect(source, file).toContain(`core:what.${key}`);
        expect(texts[`what.${key}`]).toBeTruthy();

        if (module) {
            expect(source, file).toContain(`modules?.includes('${module}')`);
        }
    }
});

it('explains a place for a file beside it, not inside, so a click on it chooses no file', () => {
    const props = {
        name: 'receipt',
        label: 'Receipt',
        accept: '',
        help: '',
        modelValue: null,
    };
    const global = { mocks: { $t: (key: string) => key } };
    const drop = mount(FileDrop, {
        props: { ...props, hint: 'Two things.' },
        global,
    });
    expect(drop.find('label [data-test="hint"]').exists()).toBe(false);
    expect(drop.find('[data-test="hint"]').exists()).toBe(true);
    const id = drop.get('input').attributes('aria-describedby') as string;
    expect(drop.get(`[id="${id}"]`).text()).toBe('Two things.');

    const plain = mount(FileDrop, { props, global });
    expect(plain.find('[data-test="hint"]').exists()).toBe(false);
    expect(plain.get('input').attributes('aria-describedby')).toBeUndefined();
});
