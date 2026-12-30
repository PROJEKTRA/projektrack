/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

import { reactive, watch } from 'vue';
import DeskController from '@/actions/Modules/ServiceDesk/Http/DeskController';
import { t } from '@/i18n/strings';
import { decideAi } from '@/lib/ai';
import { requestJson } from '@/lib/requestJson';

type Draft = { request: string; text: string; sent: string; provider: string };

export type ReplyDraft = {
    say: string;
    busy: boolean;
    error: string | null;
    draft: Draft | null;
    /** Its words are part of the reply. */
    taken: boolean;
    ask: () => Promise<void>;
    take: () => void;
    /** Tells the log what became of the draft, and forgets it. */
    settle: (sent: boolean) => void;
    /** The page is gone: an answer that comes later was not used. */
    leave: () => void;
};

/**
 * A draft of the reply by AI (S-2004). It fills an empty field; beside words of the person it only stands below, until
 * they take it. The log hears whether it went out.
 */
export function useReplyDraft(
    request: string,
    form: { body: string },
): ReplyDraft {
    let gone = false;

    const state: ReplyDraft = reactive({
        say: '',
        busy: false,
        error: null,
        draft: null,
        taken: false,
        async ask() {
            state.settle(false);
            state.busy = true;
            state.error = null;
            const result = await requestJson<Draft>(
                'POST',
                DeskController.draft.url(request),
                { say: state.say },
            );
            state.busy = false;

            if (!result.ok) {
                state.error = result.message ?? t('servicedesk:draft.failed');

                return;
            }

            if (gone) {
                decideAi(result.data.request, false);

                return;
            }

            state.draft = result.data;

            if (form.body.trim() === '') {
                state.take();
            }
        },
        take() {
            if (state.draft) {
                form.body = [form.body.trimEnd(), state.draft.text]
                    .filter((part) => part !== '')
                    .join('\n\n');
                state.taken = true;
            }
        },
        settle(sent) {
            if (state.draft) {
                decideAi(state.draft.request, sent && state.taken);
            }

            state.draft = null;
            state.taken = false;
        },
        leave() {
            gone = true;
            state.settle(false);
        },
    });

    // An emptied field: the draft was not wanted, and nothing keeps it.
    watch(
        () => form.body,
        (body) => {
            if (state.taken && body.trim() === '') {
                state.settle(false);
            }
        },
        { flush: 'sync' },
    );

    return state;
}
