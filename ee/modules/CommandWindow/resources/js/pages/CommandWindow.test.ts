// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// Proprietary. Not part of the Community Edition.
// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import CommandWindow from './CommandWindow.vue';

const http = vi.hoisted(() => ({ requestJson: vi.fn(), decideAi: vi.fn() }));
const router = vi.hoisted(() => ({ post: vi.fn(), patch: vi.fn() }));
vi.mock('@/lib/requestJson', () => ({ requestJson: http.requestJson }));
vi.mock('@/lib/ai', () => ({ decideAi: http.decideAi }));
vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@inertiajs/vue3', () => ({
    router,
    Head: { template: '<i />' },
    Link: { template: '<a><slot /></a>' },
}));

const proposal = (over: Record<string, unknown>) => ({
    ok: true,
    data: {
        request: 'r1',
        outcome: 'proposal',
        message: null,
        action: 'create_task',
        title: null,
        from: null,
        to: null,
        options: [],
        ...over,
    },
});
const choice = (value: string, people: string[] = []) => ({
    value,
    text: value,
    type: 'type1',
    people: people.map((p) => ({ value: p, text: p })),
});

async function ask(command = 'do it') {
    const page = mount(CommandWindow, {
        // Focus is only taken by elements in the document.
        attachTo: document.body,
        global: {
            mocks: { $t: (key: string) => key },
            directives: { focus: {} },
        },
    });
    await page.find('input[name="command"]').setValue(command);
    await page.find('form').trigger('submit');
    await flushPromises();

    return page;
}

const confirmButton = (page: Awaited<ReturnType<typeof ask>>) =>
    page.find('[data-test="command-proposal"] button[type="submit"]');

describe('the command window', () => {
    beforeEach(() => vi.clearAllMocks());

    it('shows the filled form and creates the task only on Confirm', async () => {
        http.requestJson.mockResolvedValue(
            proposal({ title: 'Check', options: [choice('p1')] }),
        );
        const page = await ask();
        expect(
            (page.find('input[name="title"]').element as HTMLInputElement)
                .value,
        ).toBe('Check');
        expect(router.post).not.toHaveBeenCalled();

        await page.find('[data-test="command-proposal"]').trigger('submit');
        const [url, data, options] = router.post.mock.calls[0];
        expect(url).toContain('/tasks/projects/p1');
        expect(data).toEqual({
            title: 'Check',
            issue_type_id: 'type1',
            open: true,
        });
        options.onSuccess();
        options.onFinish();
        page.unmount();
        expect(http.decideAi.mock.calls).toEqual([['r1', true]]);
    });

    it('asks which one and keeps Confirm off until it is chosen', async () => {
        http.requestJson.mockResolvedValue(
            proposal({
                action: 'assign_task',
                options: [choice('t1', ['u1', 'u2'])],
            }),
        );
        const page = await ask();
        expect(page.text()).toContain('command_window:ambiguous');
        expect(confirmButton(page).attributes('disabled')).toBeDefined();

        await page.find('select[name="person"]').setValue('u2');
        await page.find('[data-test="command-proposal"]').trigger('submit');
        const [url, data] = router.patch.mock.calls[0];
        expect(url).toContain('/tasks/t1');
        expect(data).toEqual({ assignee_id: 'u2' });
    });

    it('drafts an invoice from time and from a quote with the existing actions', async () => {
        http.requestJson.mockResolvedValue(
            proposal({
                action: 'invoice_time',
                from: '2027-01-01',
                to: '2027-01-31',
                options: [choice('p1')],
            }),
        );
        const time = await ask();
        await time.find('[data-test="command-proposal"]').trigger('submit');
        expect(router.post.mock.calls[0][0]).toContain('/invoices/from-time');
        expect(router.post.mock.calls[0][1]).toEqual({
            project_id: 'p1',
            period_from: '2027-01-01',
            period_to: '2027-01-31',
        });

        http.requestJson.mockResolvedValue(
            proposal({ action: 'invoice_quote', options: [choice('q1')] }),
        );
        const quote = await ask();
        await quote.find('[data-test="command-proposal"]').trigger('submit');
        expect(router.post.mock.calls[1][0]).toContain('/quotes/q1/invoice');
    });

    it('records a proposal that is cancelled or left as not taken', async () => {
        http.requestJson.mockResolvedValue(
            proposal({ options: [choice('p1')], title: 'x' }),
        );
        const page = await ask();
        await page.find('button[type="button"]').trigger('click');
        expect(page.find('[data-test="command-proposal"]').exists()).toBe(
            false,
        );
        expect(http.decideAi.mock.calls).toEqual([['r1', false]]);

        const left = await ask();
        left.unmount();
        expect(http.decideAi.mock.calls).toHaveLength(2);
    });

    it('says what the server says when there is nothing to confirm', async () => {
        http.requestJson.mockResolvedValue(
            proposal({
                outcome: 'cannot',
                action: null,
                message: 'No.',
            }),
        );
        const page = await ask('delete all invoices');
        expect(page.find('[data-test="command-message"]').text()).toBe('No.');
        expect(page.find('[data-test="command-proposal"]').exists()).toBe(
            false,
        );
        expect(page.find('input[type="file"]').exists()).toBe(false);
    });

    it('moves focus to what appears, so it is read out', async () => {
        http.requestJson.mockResolvedValue(
            proposal({ options: [choice('p1')] }),
        );
        const page = await ask();
        expect(document.activeElement).toBe(page.find('h2').element);
        expect(page.find('h2').attributes('tabindex')).toBe('-1');

        http.requestJson.mockResolvedValue(
            proposal({ outcome: 'cannot', action: null, message: 'No.' }),
        );
        const refused = await ask();
        expect(document.activeElement).toBe(
            refused.find('[data-test="command-message"]').element,
        );
    });

    it('returns focus to the command after Confirm and after Cancel', async () => {
        http.requestJson.mockResolvedValue(
            proposal({ options: [choice('p1')], title: 'x' }),
        );
        const cancelled = await ask();
        await cancelled.find('button[type="button"]').trigger('click');
        expect(document.activeElement).toBe(
            cancelled.find('input[name="command"]').element,
        );

        const page = await ask();
        await page.find('[data-test="command-proposal"]').trigger('submit');
        router.post.mock.calls[0][2].onSuccess();
        await flushPromises();
        expect(document.activeElement).toBe(
            page.find('input[name="command"]').element,
        );
    });
});
