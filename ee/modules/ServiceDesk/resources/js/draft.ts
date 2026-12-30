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
    /** The last one, while it stands below the reply or is part of it. */
    draft: Draft | null;
    /** The requests of the drafts whose words are part of the reply. */
    used: string[];
    ask: () => Promise<void>;
    take: () => void;
    /** The draft below is not wanted; those in the reply stay. */
    drop: () => void;
    /** Tells the log what became of the drafts, and forgets them. */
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
        used: [],
        async ask() {
            state.drop();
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
                state.used.push(state.draft.request);
            }
        },
        drop() {
            if (state.draft && !state.used.includes(state.draft.request)) {
                decideAi(state.draft.request, false);
            }

            state.draft = null;
        },
        settle(sent) {
            for (const used of state.used) {
                decideAi(used, sent);
            }

            state.drop();
            state.used = [];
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
            if (state.used.length > 0 && body.trim() === '') {
                state.settle(false);
            }
        },
        { flush: 'sync' },
    );

    return state;
}
