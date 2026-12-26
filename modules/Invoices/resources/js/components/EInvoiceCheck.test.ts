/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { requestJson } from '@/lib/requestJson';
import EInvoiceCheck from './EInvoiceCheck.vue';

vi.mock('@/lib/requestJson', () => ({ requestJson: vi.fn() }));
vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@/actions/Modules/Invoices/Http/InvoiceController', () => ({
    default: { check: { url: (id: string) => `/invoices/${id}/check` } },
}));

const open = (official: 'on' | 'off') =>
    mount(EInvoiceCheck, {
        props: { invoiceId: 'i1', official },
        global: { mocks: { $t: (key: string) => key } },
    });

describe('EInvoiceCheck', () => {
    beforeEach(() => vi.mocked(requestJson).mockReset());

    it('says that the official rules are not checked where no service is set', () => {
        const wrapper = open('off');
        expect(wrapper.text()).toContain('invoices:official.before_off');
        expect(wrapper.find('[data-test="einvoice-check-now"]').exists()).toBe(
            false,
        );
    });

    it('shows each step with its result, and what was found', async () => {
        vi.mocked(requestJson).mockResolvedValue({
            ok: true,
            data: {
                steps: [
                    { step: 'schema', state: 'passed' },
                    { step: 'official', state: 'failed' },
                ],
                problems: [
                    { code: 'BR-1', text: 'Wrong', stops: true },
                    { code: 'BR-2', text: 'A hint', stops: false },
                ],
            },
        } as never);
        const wrapper = open('on');
        await wrapper.get('[data-test="einvoice-check-now"]').trigger('click');
        await flushPromises();
        expect(requestJson).toHaveBeenCalledWith(
            'POST',
            '/invoices/i1/check',
            {},
        );
        expect(wrapper.get('[data-test="einvoice-step-official"]').text()).toBe(
            'invoices:official.state.failed',
        );
        const [error, hint] = wrapper.findAll('li');
        expect(error.classes()).toContain('text-destructive');
        expect(hint.classes()).not.toContain('text-destructive');
    });

    it('says when the check itself failed', async () => {
        vi.mocked(requestJson).mockResolvedValue({ ok: false } as never);
        const wrapper = open('on');
        await wrapper.get('[data-test="einvoice-check-now"]').trigger('click');
        await flushPromises();
        expect(wrapper.get('[role="alert"]').text()).toBe(
            'core:common.error_title',
        );
    });
});
