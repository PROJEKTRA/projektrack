<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Link, router, useForm } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import DeskController from '@/actions/Modules/ServiceDesk/Http/DeskController';
import MailsController from '@/actions/Modules/ServiceDesk/Http/MailsController';
import InputError from '@/components/InputError.vue';
import TextareaField from '@/components/TextareaField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { useShortcuts } from '@/lib/shortcuts';
import { useReplyDraft } from '../draft';
import type { RequestDetails } from '../types';
import DraftReply from './DraftReply.vue';
import FilesField from './FilesField.vue';
import HeldBack from './HeldBack.vue';
import PublicBadge from './PublicBadge.vue';
import QuotedText from './QuotedText.vue';

/**
 * What the customer sees of a task (S-1896): who asked, the answers of the form and the messages. Notes of staff are
 * the comments of the task and never appear here.
 */
const props = defineProps<{
    request: RequestDetails;
    /** On the page of the request itself: no link to where one is. */
    here?: boolean;
}>();

const last = computed(() => props.request.messages.at(-1)?.id ?? null);
const writing = ref(false);
const form = useForm({
    body: '',
    wait: false,
    files: [] as File[],
    seen: null as string | null,
});

const drafting = useReplyDraft(props.request.id, form);
onBeforeUnmount(() => drafting.leave());

function start(): void {
    writing.value = true;
    form.seen = last.value;
}

useShortcuts({
    r: {
        text: 'servicedesk:keys.reply',
        on: () => props.request.may.reply,
        run: () => {
            start();
            void nextTick(() =>
                document
                    .querySelector<HTMLElement>('textarea[name=reply]')
                    ?.focus(),
            );
        },
    },
});

// Somebody wrote meanwhile: the new message stands above, and sending again confirms that it was read.
watch(
    () => form.errors.seen,
    (error) => {
        if (error) {
            router.reload({ onSuccess: () => (form.seen = last.value) });
        }
    },
);

function send(): void {
    form.post(DeskController.reply.url(props.request.id), {
        preserveScroll: true,
        forceFormData: form.files.length > 0,
        onSuccess: () => {
            drafting.settle(true);
            form.reset();
            writing.value = false;
        },
    });
}

function remove(id: string): void {
    if (window.confirm(t('servicedesk:remove_confirm'))) {
        router.delete(
            DeskController.removeText.url({
                item: props.request.id,
                message: id,
            }),
            { preserveScroll: true },
        );
    }
}
</script>

<template>
    <section
        class="space-y-4 rounded-lg border border-primary/40 p-4"
        :aria-label="$t('servicedesk:customer_part')"
        data-test="customer-part"
    >
        <div class="space-y-1">
            <div class="flex flex-wrap items-center gap-2">
                <h2 class="font-medium">
                    {{ $t('servicedesk:customer_part') }}
                </h2>
                <bdi class="text-sm text-muted-foreground">{{
                    request.number
                }}</bdi>
                <PublicBadge :status="request.public_status" />
                <Badge v-if="request.only_requester" variant="outline">{{
                    $t('servicedesk:only_requester')
                }}</Badge>
                <Link
                    v-if="!here"
                    class="ms-auto text-sm text-link underline-offset-4 hover:underline"
                    :href="DeskController.show.url(request.id)"
                    >{{ $t('servicedesk:history') }}</Link
                >
            </div>
            <p class="font-medium break-words" data-test="customer-subject">
                <bdi>{{ request.subject }}</bdi>
            </p>
            <p class="text-sm text-muted-foreground">
                <bdi>{{ request.requester }}</bdi>,
                <bdi>{{ request.company }}</bdi>
                <template v-if="request.type">
                    · <bdi>{{ request.type }}</bdi></template
                >
                · <bdi>{{ formatDateTime(request.arrived_at) }}</bdi>
            </p>
            <p
                v-if="request.entered_by"
                class="text-sm text-muted-foreground"
                data-test="entered-by"
            >
                {{
                    $t('servicedesk:enter.by', {
                        channel: $t(`servicedesk:enter.way.${request.channel}`),
                        name: request.entered_by,
                    })
                }}
            </p>
            <p
                v-if="request.nobody_reads"
                class="text-sm font-medium text-destructive"
                role="note"
                data-test="nobody-reads"
            >
                {{ $t('servicedesk:nobody_reads') }}
            </p>
            <p v-else-if="request.mails_stopped" class="text-sm" role="note">
                {{ $t('servicedesk:mails_stopped') }}
            </p>
            <div
                v-if="request.delivery"
                class="flex flex-wrap items-center gap-2 text-sm"
                role="status"
                data-test="delivery"
            >
                <p>
                    {{
                        $t(`servicedesk:delivery.${request.delivery.state}`, {
                            email: request.delivery.email,
                        })
                    }}
                </p>
                <Button
                    v-if="
                        request.delivery.state === 'bounced' &&
                        request.may.reply
                    "
                    size="sm"
                    variant="outline"
                    data-test="confirm-address"
                    @click="
                        router.post(
                            MailsController.confirm.url(request.id),
                            {},
                            { preserveScroll: true },
                        )
                    "
                    >{{ $t('servicedesk:delivery.confirm') }}</Button
                >
            </div>
        </div>

        <dl v-if="request.answers.length > 0" class="space-y-2 text-sm">
            <div v-for="(a, i) in request.answers" :key="i">
                <dt class="text-muted-foreground">
                    <bdi>{{ a.label }}</bdi>
                </dt>
                <dd class="break-words whitespace-pre-wrap" dir="auto">
                    {{ a.value }}
                </dd>
            </div>
        </dl>

        <article
            v-for="m in request.messages"
            :key="m.id"
            class="space-y-1 rounded-lg p-3 text-sm"
            :class="m.side === 'staff' ? 'bg-primary/10' : 'bg-muted'"
            data-test="message"
        >
            <p
                class="flex flex-wrap items-center gap-x-2 text-muted-foreground"
            >
                <bdi class="font-medium text-foreground">{{ m.author }}</bdi>
                <bdi>{{ formatDateTime(m.at) }}</bdi>
                <Badge v-if="m.rule" variant="outline">{{
                    $t('servicedesk:by_rule', { rule: m.rule })
                }}</Badge>
                <Badge v-if="m.by_mail" variant="outline">{{
                    $t('servicedesk:portal.by_mail')
                }}</Badge>
                <Badge v-if="m.side === 'staff'" variant="outline">{{
                    $t('servicedesk:public')
                }}</Badge>
                <Button
                    v-if="request.may.remove && !m.removed_at"
                    size="sm"
                    variant="ghost"
                    class="ms-auto"
                    :aria-label="`${$t('servicedesk:remove_text')}: ${m.author} ${formatDateTime(m.at)}`"
                    data-test="remove-text"
                    @click="remove(m.id)"
                    >{{ $t('servicedesk:remove_text') }}</Button
                >
            </p>
            <p v-if="m.removed_at" class="italic">
                {{
                    $t('servicedesk:portal.text_removed', {
                        time: formatDateTime(m.removed_at),
                    })
                }}
            </p>
            <p
                v-else-if="m.body"
                class="break-words whitespace-pre-wrap"
                dir="auto"
            >
                {{ m.body }}
            </p>
            <QuotedText :text="m.quoted" />
            <ul v-if="m.files.length > 0" class="space-y-1">
                <li
                    v-for="f in m.files"
                    :key="f.id"
                    class="flex flex-wrap items-center gap-2"
                >
                    <a
                        class="break-all text-link underline-offset-4 hover:underline"
                        :href="
                            DeskController.file.url({
                                item: request.id,
                                file: f.id,
                            })
                        "
                        ><bdi>{{ f.name }}</bdi></a
                    >
                    <span class="text-muted-foreground">{{
                        $t('servicedesk:portal.file_size', {
                            kb: Math.ceil(f.bytes / 1024),
                        })
                    }}</span>
                    <Badge v-if="!f.scanned" variant="outline">{{
                        $t('servicedesk:not_scanned')
                    }}</Badge>
                    <Button
                        v-if="request.may.attach"
                        size="sm"
                        variant="ghost"
                        :aria-label="`${$t('servicedesk:to_task')}: ${f.name}`"
                        @click="
                            router.post(
                                DeskController.attach.url({
                                    item: request.id,
                                    file: f.id,
                                }),
                                {},
                                { preserveScroll: true },
                            )
                        "
                        >{{ $t('servicedesk:to_task') }}</Button
                    >
                </li>
            </ul>
            <HeldBack :files="m.held_back" mailbox />
        </article>

        <p v-if="request.closed" class="text-sm" data-test="closed">
            {{ $t('servicedesk:closed') }}
        </p>
        <template v-if="request.may.reply">
            <Button
                v-if="!writing"
                variant="outline"
                data-test="reply"
                @click="start"
                >{{ $t('servicedesk:reply') }}</Button
            >
            <form v-else class="space-y-3" @submit.prevent="send">
                <TextareaField
                    v-model="form.body"
                    name="reply"
                    :label="$t('servicedesk:reply')"
                    :errors="{ reply: form.errors.body }"
                    :maxlength="10000"
                />
                <DraftReply
                    v-if="request.may.draft"
                    :drafting="drafting"
                    @say="drafting.say = $event"
                />
                <p class="text-sm" role="note">
                    {{ $t('servicedesk:reply_final') }}
                </p>
                <FilesField
                    v-model="form.files"
                    :label="$t('servicedesk:portal.files_add')"
                    :error="form.errors.files"
                />
                <label
                    v-if="request.public_status !== 'solved'"
                    class="flex items-center gap-2 text-sm"
                    ><input v-model="form.wait" type="checkbox" name="wait" />{{
                        $t('servicedesk:reply_wait')
                    }}</label
                >
                <InputError :message="form.errors.seen" />
                <div class="flex flex-wrap gap-2">
                    <Button
                        type="submit"
                        :disabled="form.processing || form.body.trim() === ''"
                        data-test="send-reply"
                        >{{ $t('servicedesk:reply_send') }}</Button
                    >
                    <Button
                        type="button"
                        variant="ghost"
                        @click="writing = false"
                        >{{ $t('servicedesk:cancel') }}</Button
                    >
                </div>
            </form>
        </template>
    </section>
</template>
