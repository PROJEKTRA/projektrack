/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

import { beforeEach, expect, it, vi } from 'vitest';
import { reactive } from 'vue';

const decideAi = vi.hoisted(() => vi.fn());
const requestJson = vi.hoisted(() => vi.fn());
vi.mock('@/lib/ai', () => ({ decideAi }));
vi.mock('@/lib/requestJson', () => ({ requestJson }));
vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@/actions/Modules/ServiceDesk/Http/DeskController', () => ({
    default: { draft: { url: (id: string) => `/${id}/draft` } },
}));

import { useReplyDraft } from './draft';

const answer = {
    ok: true,
    data: { request: 'a1', text: 'Tomorrow.', sent: '', provider: 'A' },
};

beforeEach(() => {
    decideAi.mockReset();
    requestJson.mockReset().mockResolvedValue(answer);
});

it('fills an empty field, and an emptied field was not wanted', async () => {
    const form = reactive({ body: ' ' });
    const draft = useReplyDraft('r1', form);
    draft.say = 'comes tomorrow';
    await draft.ask();
    expect(requestJson).toHaveBeenCalledWith('POST', '/r1/draft', {
        say: 'comes tomorrow',
    });
    expect(form.body).toBe('Tomorrow.');
    form.body = '';
    expect(decideAi).toHaveBeenCalledExactlyOnceWith('a1', false);
    expect(draft.draft).toBeNull();
});

it('leaves the words of the person alone until they take the draft', async () => {
    const form = reactive({ body: 'My words' });
    const draft = useReplyDraft('r1', form);
    await draft.ask();
    expect(form.body).toBe('My words');
    draft.settle(true);
    expect(decideAi).toHaveBeenLastCalledWith('a1', false);
    await draft.ask();
    draft.take();
    expect(form.body).toBe('My words\n\nTomorrow.');
    draft.settle(true);
    expect(decideAi).toHaveBeenLastCalledWith('a1', true);
});

it('counts a draft whose words stay in the reply as used, also after another one', async () => {
    const form = reactive({ body: '' });
    const draft = useReplyDraft('r1', form);
    await draft.ask();
    requestJson.mockResolvedValueOnce({
        ok: true,
        data: { ...answer.data, request: 'a2' },
    });
    await draft.ask();
    expect(decideAi).not.toHaveBeenCalled();
    draft.settle(true);
    expect(decideAi.mock.calls).toEqual([
        ['a1', true],
        ['a2', false],
    ]);
    // Without its words nothing is left to decide.
    decideAi.mockReset();
    form.body = '';
    expect(decideAi).not.toHaveBeenCalled();
});

it('says why there is none, and forgets an answer that comes too late', async () => {
    const form = reactive({ body: '' });
    const draft = useReplyDraft('r1', form);
    requestJson.mockResolvedValueOnce({ ok: false, message: 'Limit' });
    await draft.ask();
    expect([draft.error, form.body]).toEqual(['Limit', '']);
    const late = draft.ask();
    draft.leave();
    await late;
    expect(form.body).toBe('');
    expect(decideAi).toHaveBeenCalledExactlyOnceWith('a1', false);
});
