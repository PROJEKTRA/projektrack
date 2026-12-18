// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only
// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, expect, it } from 'vitest';
import { h } from 'vue';
import SelectField from './SelectField.vue';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { BreadcrumbLink } from '@/components/ui/breadcrumb';

afterEach(() => {
    document.body.innerHTML = '';
});

it('makes the shared select, the breadcrumb link and the dialog close button 40 px on touch (tablets)', async () => {
    const select = mount(SelectField, {
        props: {
            name: 'health',
            label: 'Health',
            errors: {},
            options: [],
            modelValue: '',
        },
    });
    expect(select.find('select').classes()).toContain('pointer-coarse:h-10');

    const link = mount(BreadcrumbLink, {
        slots: { default: () => 'Projekti' },
    });
    expect(link.classes()).toContain('pointer-coarse:min-h-10');

    mount(
        {
            render: () =>
                h(Dialog, { open: true }, () =>
                    h(DialogContent, null, () =>
                        h(DialogTitle, null, () => 'T'),
                    ),
                ),
        },
        {
            attachTo: document.body,
            global: { mocks: { $t: (key: string) => key } },
        },
    );
    await flushPromises();
    const close = document.body.querySelector('[data-slot="dialog-close"]');
    expect(close?.className).toContain('pointer-coarse:p-3');
});
