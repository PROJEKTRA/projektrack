/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import type { Kept } from '../types';
import FilterBar from './FilterBar.vue';

vi.mock('@inertiajs/vue3', () => ({
    router: { put: vi.fn(), delete: vi.fn() },
    useForm: (values: object) => ({ ...values, errors: {}, clearErrors() {} }),
}));
vi.mock('@/i18n/strings', () => ({ t: (id: string) => id }));
vi.mock('vue-sonner', () => ({ toast: { error: vi.fn() } }));

const LOOK = { columns: 'title,status', sort: 'due' };
const kept = (more: Partial<Kept> = {}): Kept => ({
    id: 'a',
    name: 'Monday',
    pql: '',
    look: LOOK,
    shared: true,
    own: true,
    tile: false,
    ...more,
});

function bar(filter: Kept, look: Record<string, string>, query = '') {
    const w = mount(FilterBar, {
        props: { filters: [filter], query, look, plain: false, opened: 'a' },
        global: {
            mocks: { $t: (id: string) => id },
            stubs: { FormDialog: true },
        },
    });

    return {
        edit: w.find('[data-test="edit-filter"]'),
        keep: w.find('[data-test="keep-filter"]'),
    };
}

describe('a kept filter', () => {
    it('offers to save changes or a new one only when the list shows something else', () => {
        const same = bar(kept(), { sort: 'due', columns: 'title,status' });
        expect(same.edit.text()).toBe('work:edit_short');
        expect(same.keep.exists()).toBe(false);

        const other = bar(kept(), { ...LOOK, sort: 'title' });
        expect(other.edit.text()).toBe('work:kept.save_changes');
        expect(other.keep.text()).toBe('work:kept.keep_new');
    });

    it('lets others keep their change as a new one only', () => {
        const other = bar(kept({ own: false }), { ...LOOK, priority: 'high' });
        expect(other.edit.exists()).toBe(false);
        expect(other.keep.text()).toBe('work:kept.keep_new');
    });

    it('sees no change in the look of one kept before looks were', () => {
        const old = kept({ pql: 'priority = high', look: null });
        expect(bar(old, LOOK, 'priority = high').keep.exists()).toBe(false);
        expect(bar(old, LOOK, 'priority = low').keep.exists()).toBe(true);
    });
});
