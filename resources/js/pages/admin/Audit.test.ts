// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { shallowMount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vitest';
import SelectField from '@/components/SelectField.vue';
import { t, useBundle } from '@/i18n/strings';
import Audit from './Audit.vue';

vi.mock('@inertiajs/vue3', async () => ({
    ...(await vi.importActual<Record<string, unknown>>('@inertiajs/vue3')),
    usePage: () => ({ props: { errors: {} } }),
}));

beforeEach(() =>
    useBundle({
        locale: 'bs',
        dir: 'ltr',
        version: '1',
        messages: {
            'core:string_missing': 'Tekst nedostaje',
            'core:audit.page.all_actions': 'Sve radnje',
            'core:audit.page.words': '{area}: {did}',
            'core:audit.area.invoices': 'Faktura',
            'core:audit.area.invoices.text_block': 'Tekstualni blok',
            'core:audit.did.finalized': 'izdavanje',
            'core:audit.did.saved': 'čuvanje',
            'core:audit.did.sent': 'slanje',
            'core:audit.action.invoices.sent': 'Faktura: slanje klijentu',
            'core:audit.object.invoices': 'Faktura',
        },
        sources: {},
        reserved: {},
    }),
);

const page = (
    actions: string[],
    subject: { type: string; id: string | null } | null = null,
) =>
    shallowMount(Audit, {
        props: {
            entries: {
                data: actions.map((action, seq) => ({
                    seq,
                    occurred_at: '2026-12-01T10:00:00Z',
                    actor: { type: 'system', id: null, name: null },
                    action,
                    subject,
                })),
                current_page: 1,
                last_page: 1,
                prev_page_url: null,
                next_page_url: null,
            },
            filters: { from: null, to: null, actor: null, action: null },
            actions,
            actors: [],
            integrity: null,
            canExport: false,
        },
        global: { mocks: { $t: t } },
    });

const cells = (actions: string[]) =>
    page(actions)
        .findAll('tbody tr')
        .map((row) => {
            const cell = row.findAll('td')[2];

            return [
                cell.find('bdi').exists() ? cell.find('bdi').text() : null,
                cell.find('code[dir="ltr"]').text(),
            ];
        });

it('says what happened in words and keeps the key below', () => {
    expect(
        cells([
            'invoices.finalized',
            'invoices.text_block_saved',
            'invoices.sent',
        ]),
    ).toEqual([
        ['Faktura: izdavanje', 'invoices.finalized'],
        // The longest area that has words.
        ['Tekstualni blok: čuvanje', 'invoices.text_block_saved'],
        // The text of the whole key wins.
        ['Faktura: slanje klijentu', 'invoices.sent'],
    ]);
});

it('shows a key without words once, as it is', () => {
    expect(cells(['invoices.teleported', 'other.saved', 'saved'])).toEqual([
        [null, 'invoices.teleported'],
        [null, 'other.saved'],
        [null, 'saved'],
    ]);
});

it('filters by words, the values stay the keys', () => {
    const options = page(['other.saved', 'invoices.finalized'])
        .findAllComponents(SelectField)
        .find((field) => field.props('name') === 'action')!
        .props('options');

    expect(options).toEqual([
        { value: '', text: 'Sve radnje' },
        { value: 'invoices.finalized', text: 'Faktura: izdavanje' },
        { value: 'other.saved', text: 'other.saved' },
    ]);
});

it('names the kind of object, with the end of its id and all of it in the title', () => {
    const object = (type: string, id: string | null) => {
        const cell = page(['invoices.sent'], { type, id }).findAll(
            'tbody td',
        )[3];

        return [
            cell.text().replace(/\s+/g, ' '),
            cell.find('span').attributes('title'),
        ];
    };

    expect(object('invoices', '01jd0000000000000093ycgk6d')).toEqual([
        'Faktura …93ycgk6d',
        'invoices 01jd0000000000000093ycgk6d',
    ]);
    expect(object('modules', 'crm')).toEqual(['modules crm', 'modules crm']);
    expect(object('invoices', null)).toEqual(['Faktura', 'invoices']);
});
