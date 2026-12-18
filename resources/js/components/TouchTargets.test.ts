// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only
// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { readFileSync } from 'node:fs';
import { afterEach, expect, it } from 'vitest';
import { h } from 'vue';
import SelectField from './SelectField.vue';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { BreadcrumbLink } from '@/components/ui/breadcrumb';
import { Input } from '@/components/ui/input';
import { Checkbox } from '@/components/ui/checkbox';
import { Select, SelectTrigger } from '@/components/ui/select';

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

it('makes the text input, the select trigger and the checkbox big enough for a finger (tablets)', () => {
    const input = mount(Input);
    expect(input.classes()).toContain('pointer-coarse:h-10');

    const checkbox = mount(Checkbox).find('[data-slot="checkbox"]');
    expect(checkbox.classes()).toContain('pointer-coarse:size-6');

    const select = mount({
        render: () => h(Select, null, () => h(SelectTrigger)),
    });
    expect(select.find('[data-slot="select-trigger"]').classes()).toContain(
        'pointer-coarse:min-h-10',
    );
});

it('makes the native checkboxes and radio buttons 24 px on touch screens (WCAG 2.2 target size)', () => {
    const css = readFileSync('resources/css/app.css', 'utf8');
    const rule = css.match(
        /@media \(pointer: coarse\) \{\s*input\[type='checkbox'\],\s*input\[type='radio'\] \{([^}]*)\}/,
    );

    expect(rule?.[1]).toContain('width: 1.5rem');
    expect(rule?.[1]).toContain('height: 1.5rem');

    // Outside the layers: inside, the size-4 of a component (16 px) would win.
    expect(css).toMatch(/^@media \(pointer: coarse\)/m);
});
