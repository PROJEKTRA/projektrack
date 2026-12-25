// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { router } from '@inertiajs/vue3';
import { mount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vitest';
import FormDialog from '@/components/FormDialog.vue';
import Addresses from './Addresses.vue';

const errors: Record<string, string> = {};

vi.mock('@inertiajs/vue3', async () => ({
    ...(await vi.importActual<Record<string, unknown>>('@inertiajs/vue3')),
    Head: { render: () => null },
    router: { visit: vi.fn() },
    usePage: () => ({ props: { errors } }),
}));
vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));

const mountPage = () =>
    mount(Addresses, {
        props: {
            addresses: [
                {
                    id: 'a1',
                    host: 'main.example.test',
                    primary: true,
                    current: false,
                },
                {
                    id: 'a2',
                    host: 'here.example.test',
                    primary: false,
                    current: true,
                },
                {
                    id: 'a3',
                    host: 'old.example.test',
                    primary: false,
                    current: false,
                },
            ],
            claims: [
                {
                    id: 'c1',
                    host: 'new.example.test',
                    entry: '_verify.new.example.test',
                    value: 'verify=abc',
                },
            ],
            target: 'main.example.test',
        },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: { FormDialog: true },
        },
    });

const press = async (
    page: ReturnType<typeof mountPage>,
    row: string,
    label: string,
) => {
    await page
        .findAll('li, section')
        .filter((e) => e.text().includes(row))
        .at(-1)!
        .findAll('button')
        .find((b) => b.text() === label)!
        .trigger('click');
};

beforeEach(() => {
    vi.mocked(router.visit).mockClear();
    delete errors.address;
});

it('offers to remove only what may be removed, and asks first', async () => {
    const page = mountPage();
    const rows = page.findAll('[data-test=addresses] li');

    expect(rows[0].findAll('button')).toHaveLength(0);
    expect(rows[1].text()).not.toContain('core:addresses.remove');

    await press(page, 'old.example.test', 'core:addresses.remove');
    expect(router.visit).not.toHaveBeenCalled();
    const dialog = page.findComponent(FormDialog);
    expect(dialog.props('open')).toBe(true);

    dialog.vm.$emit('submit');
    expect(router.visit).toHaveBeenCalledWith(
        expect.stringContaining('/admin/addresses/a3'),
        expect.objectContaining({ method: 'delete' }),
    );
});

it('shows what to enter at the domain provider, and a message where it was asked', async () => {
    errors.address = 'not visible yet';
    const page = mountPage();
    const claim = page.find('[data-test="claim-new.example.test"]');

    expect(claim.text()).toContain('_verify.new.example.test');
    expect(claim.text()).toContain('verify=abc');
    expect(page.text()).not.toContain('not visible yet');

    await claim
        .findAll('button')
        .find((b) => b.text() === 'core:addresses.check')!
        .trigger('click');
    expect(claim.text()).toContain('not visible yet');
    expect(page.find('[data-test=addresses]').text()).not.toContain(
        'not visible yet',
    );
});
