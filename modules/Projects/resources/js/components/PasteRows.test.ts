/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { router } from '@inertiajs/vue3';
import { requestJson } from '@/lib/requestJson';
import type { ProjectDetails } from '../types';
import PasteRows from './PasteRows.vue';

/*
 * BL-055: paste rows, say what the columns hold, see what is wrong, create
 * all or none, and take the paste back.
 */

vi.mock('@inertiajs/vue3', () => ({ router: { reload: vi.fn() } }));
vi.mock('@/i18n/strings', () => ({ t: (id: string) => id }));
vi.mock('@/lib/requestJson', () => ({ requestJson: vi.fn() }));

// The dialog is a portal of the UI library; a stand-in with the same slots and events.
const FormDialog = {
    props: ['open', 'processing'],
    template:
        '<div><slot /><button data-test="dialog-save" :disabled="processing" @click="$emit(\'submit\')" /></div>',
};
const project = {
    id: '01jd8qa2h6w4c8e0g2j4m6n8q0',
    work_packages: [{ wbs_code: '1' }, { wbs_code: '1.1' }],
} as ProjectDetails;
const post = vi.mocked(requestJson);

function open() {
    const wrapper = mount(PasteRows, {
        props: { project },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: { FormDialog },
        },
    });

    return wrapper;
}

async function paste(wrapper: ReturnType<typeof open>, text: string) {
    await wrapper.find('[data-test="paste-packages"]').trigger('click');
    await wrapper.find('textarea').setValue(text);
}

describe('pasting work packages from a spreadsheet', () => {
    beforeEach(() => {
        post.mockReset();
        vi.mocked(router.reload).mockReset();
    });

    it('shows what is wrong and creates nothing until every row is correct', async () => {
        const wrapper = open();
        await paste(wrapper, 'Design\t1:30\t1\n\t2\t\nBuild\tabc\t9');

        expect(
            wrapper.findAll('[data-test="paste-error"]').map((e) => e.text()),
        ).toEqual(['projects:paste.error.name', 'projects:paste.error.hours']);
        expect(wrapper.find('[data-test="paste-summary"]').text()).toBe(
            'projects:paste.summary_bad',
        );
        expect(
            wrapper.find('[data-test="dialog-save"]').attributes('disabled'),
        ).toBeDefined();

        await wrapper.find('[data-test="dialog-save"]').trigger('click');
        expect(post).not.toHaveBeenCalled();
    });

    it('sends the rows as names, whole minutes and parent codes, then offers the undo', async () => {
        post.mockResolvedValueOnce({
            ok: true,
            data: { paste_id: 'p1', packages: [{}, {}] },
        });
        const wrapper = open();
        await paste(wrapper, 'Design\t1:30\t1\nBuild\t\t');
        await wrapper.find('[data-test="dialog-save"]').trigger('click');
        await flushPromises();

        expect(post).toHaveBeenCalledWith(
            'POST',
            `/projects/${project.id}/work-packages/paste`,
            {
                rows: [
                    { name: 'Design', planned_minutes: 90, parent_code: '1' },
                    { name: 'Build', planned_minutes: null, parent_code: null },
                ],
            },
        );
        expect(router.reload).toHaveBeenCalledTimes(1);
        expect(wrapper.find('[data-test="paste-undo"]').exists()).toBe(true);
    });

    it('takes the paste back, or says why it cannot', async () => {
        post.mockResolvedValueOnce({
            ok: true,
            data: { paste_id: 'p1', packages: [{}] },
        });
        post.mockResolvedValueOnce({ ok: false, message: 'in use' });
        post.mockResolvedValueOnce({ ok: true, data: { removed: 1 } });
        const wrapper = open();
        await paste(wrapper, 'Design');
        await wrapper.find('[data-test="dialog-save"]').trigger('click');
        await flushPromises();

        await wrapper.find('[data-test="paste-undo"]').trigger('click');
        await flushPromises();
        expect(post).toHaveBeenLastCalledWith(
            'POST',
            `/projects/${project.id}/work-packages/paste/undo`,
            { paste_id: 'p1' },
        );
        expect(wrapper.find('[data-test="paste-notice"]').text()).toContain(
            'in use',
        );

        await wrapper.find('[data-test="paste-undo"]').trigger('click');
        await flushPromises();
        expect(wrapper.find('[data-test="paste-undo"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="paste-notice"]').text()).toBe(
            'projects:paste.undone',
        );
    });

    it('keeps the dialog and shows the refusal of the server', async () => {
        post.mockResolvedValueOnce({ ok: false, message: 'No parent' });
        const wrapper = open();
        await paste(wrapper, 'Design');
        await wrapper.find('[data-test="dialog-save"]').trigger('click');
        await flushPromises();

        expect(wrapper.text()).toContain('No parent');
        expect(wrapper.find('[data-test="paste-undo"]').exists()).toBe(false);
    });

    it('takes no more than 200 rows', async () => {
        const wrapper = open();
        await paste(wrapper, Array.from({ length: 201 }, () => 'x').join('\n'));

        expect(wrapper.text()).toContain('projects:paste.rows_max');
        expect(
            wrapper.find('[data-test="dialog-save"]').attributes('disabled'),
        ).toBeDefined();
    });
});
