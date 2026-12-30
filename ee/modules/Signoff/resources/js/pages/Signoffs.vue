<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import SignoffController from '@/actions/Modules/Signoff/Http/SignoffController';
import FormDialog from '@/components/FormDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDateTime, formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';

type Row = {
    id: string;
    label: string;
    project: string;
    from: string;
    to: string;
    current: boolean;
    status: 'open' | 'approved' | 'withdrawn' | null;
    events: {
        kind: string;
        name: string;
        at: string;
        comment: string | null;
        mailed_to: string | null;
        handed_by: string | null;
        ip: string | null;
        browser: string | null;
        hash: string | null;
    }[];
    mails: { recipient: string; status: string }[];
    recipients: string[];
};

const props = defineProps<{
    reports: Row[];
    /** The policy for external sharing is on: a link names its recipient. */
    linkNeedsRecipient: boolean;
    /** A link just made; shown once. */
    link: string | null;
    linkUntil: string | null;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('signoff:title'), href: SignoffController.index() },
        ],
    }),
});

const statusOf = (r: Row): string =>
    r.status !== 'approved' && !r.current ? 'outdated' : (r.status ?? 'none');

// Nobody is ticked: whoever gets the mail can approve the report.
const sending = ref<Row | null>(null);
const form = useForm({ recipients: [] as string[] });

function start(row: Row): void {
    form.reset();
    form.clearErrors();
    sending.value = row;
}

function send(): void {
    if (sending.value) {
        form.post(SignoffController.send.url(sending.value.id), {
            preserveScroll: true,
            onSuccess: () => (sending.value = null),
        });
    }
}

const copy = (url: string) => navigator.clipboard.writeText(url);

// BL-127: while the policy for external sharing is on, the address comes first.
const linking = useForm({ recipient: '' });
const linked = ref<Row | null>(null);
const naming = ref(false);

function makeLink(): void {
    if (linked.value) {
        linking.post(SignoffController.link.url(linked.value.id), {
            onSuccess: () => (naming.value = false),
        });
    }
}

function askLink(row: Row): void {
    linked.value = row;
    linking.reset();
    linking.clearErrors();

    if (props.linkNeedsRecipient) {
        naming.value = true;
    } else {
        makeLink();
    }
}
</script>

<template>
    <Head :title="$t('signoff:title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('signoff:title')"
            about="signoff"
            :description="$t('signoff:description')"
        />
        <div
            v-if="link"
            class="space-y-2 rounded-lg border p-4 text-sm"
            role="status"
            data-test="signoff-link"
        >
            <p>
                {{ $t('signoff:link_shown') }}
                {{
                    linkUntil
                        ? $t('signoff:link_until', {
                              date: formatDay(linkUntil),
                          })
                        : ''
                }}
            </p>
            <p class="break-all">
                <bdi>{{ link }}</bdi>
            </p>
            <Button size="sm" variant="secondary" @click="copy(link)">{{
                $t('signoff:copy')
            }}</Button>
        </div>

        <InputError :message="$page.props.errors.report" />
        <EmptyState
            v-if="reports.length === 0"
            :title="$t('signoff:empty')"
            :description="$t('core:what.signoff.is')"
        />
        <div v-else class="relative overflow-x-auto rounded-lg border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            v-for="c in [
                                'report',
                                'project',
                                'period',
                                'status',
                                'actions',
                            ]"
                            :key="c"
                            scope="col"
                            class="px-3 py-2 text-start font-medium"
                        >
                            {{ $t(`signoff:field.${c}`) }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="r in reports"
                        :key="r.id"
                        class="border-t align-top"
                    >
                        <td class="px-3 py-2 whitespace-nowrap">
                            <bdi>{{ r.label }}</bdi>
                        </td>
                        <td class="px-3 py-2">
                            <bdi>{{ r.project }}</bdi>
                        </td>
                        <td class="px-3 py-2 whitespace-nowrap">
                            <bdi
                                >{{ formatDay(r.from) }} -
                                {{ formatDay(r.to) }}</bdi
                            >
                        </td>
                        <td class="space-y-2 px-3 py-2">
                            <Badge
                                :variant="
                                    statusOf(r) === 'approved'
                                        ? 'default'
                                        : 'secondary'
                                "
                                >{{
                                    $t(`signoff:status.${statusOf(r)}`)
                                }}</Badge
                            >
                            <details v-if="r.events.length">
                                <summary class="cursor-pointer">
                                    {{ $t('signoff:history') }}
                                </summary>
                                <ul class="space-y-2 pt-2">
                                    <li v-for="(e, i) in r.events" :key="i">
                                        <bdi>{{ formatDateTime(e.at) }}</bdi>:
                                        {{
                                            $t(`signoff:event.${e.kind}`, {
                                                name: e.name,
                                            })
                                        }}
                                        <bdi
                                            v-if="e.comment"
                                            class="block whitespace-pre-line"
                                            >{{ e.comment }}</bdi
                                        >
                                        <span
                                            v-if="e.mailed_to"
                                            class="block text-muted-foreground"
                                            >{{
                                                $t('signoff:via_mail', {
                                                    recipient: e.mailed_to,
                                                })
                                            }}</span
                                        >
                                        <span
                                            v-if="e.handed_by"
                                            class="block text-muted-foreground"
                                            >{{
                                                $t('signoff:via_user', {
                                                    name: e.handed_by,
                                                })
                                            }}</span
                                        >
                                        <span
                                            v-if="e.ip"
                                            class="block text-muted-foreground"
                                            >{{
                                                $t('signoff:evidence', {
                                                    ip: e.ip,
                                                    browser: e.browser ?? '',
                                                })
                                            }}</span
                                        >
                                        <span
                                            v-if="
                                                e.hash && e.kind === 'approved'
                                            "
                                            class="block break-all text-muted-foreground"
                                            >{{
                                                $t('signoff:evidence_hash', {
                                                    hash: e.hash,
                                                })
                                            }}</span
                                        >
                                    </li>
                                    <li
                                        v-for="(m, i) in r.mails"
                                        :key="`m${i}`"
                                        class="text-muted-foreground"
                                    >
                                        <bdi>{{ m.recipient }}</bdi>:
                                        {{
                                            $t(
                                                `signoff:mail_status.${m.status}`,
                                            )
                                        }}
                                    </li>
                                </ul>
                            </details>
                        </td>
                        <td class="px-3 py-2">
                            <div class="flex flex-wrap gap-2">
                                <template
                                    v-if="r.current && r.status !== 'approved'"
                                >
                                    <Button
                                        size="sm"
                                        :aria-label="`${$t('signoff:send')}: ${r.label}`"
                                        data-test="signoff-send"
                                        @click="start(r)"
                                        >{{ $t('signoff:send') }}</Button
                                    >
                                    <Button
                                        size="sm"
                                        variant="secondary"
                                        :aria-label="`${$t('signoff:link')}: ${r.label}`"
                                        @click="askLink(r)"
                                        >{{ $t('signoff:link') }}</Button
                                    >
                                </template>
                                <Button
                                    v-if="r.status === 'open'"
                                    size="sm"
                                    variant="ghost"
                                    :aria-label="`${$t('signoff:withdraw')}: ${r.label}`"
                                    @click="
                                        router.delete(
                                            SignoffController.withdraw.url(
                                                r.id,
                                            ),
                                            { preserveScroll: true },
                                        )
                                    "
                                    >{{ $t('signoff:withdraw') }}</Button
                                >
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <FormDialog
        v-model:open="naming"
        :title="$t('signoff:link')"
        :description="$t('core:external_sharing.copy_recipient_hint')"
        :save="$t('signoff:link')"
        :processing="linking.processing"
        @submit="makeLink"
    >
        <TextField
            v-model="linking.recipient"
            class="sm:col-span-2"
            name="recipient"
            type="email"
            required
            :label="$t('core:external_sharing.copy_recipient')"
            :errors="linking.errors"
        />
    </FormDialog>

    <FormDialog
        :open="sending !== null"
        :title="$t('signoff:send')"
        :description="$t('signoff:send_description')"
        :save="$t('signoff:send')"
        :processing="form.processing"
        @update:open="(open) => !open && (sending = null)"
        @submit="send"
    >
        <p
            v-if="sending?.recipients.length === 0"
            class="text-sm sm:col-span-2"
        >
            {{ $t('signoff:recipients_none') }}
        </p>
        <fieldset v-else class="space-y-2 sm:col-span-2">
            <legend class="text-sm font-medium">
                {{ $t('signoff:recipients') }}
            </legend>
            <label
                v-for="r in sending?.recipients ?? []"
                :key="r"
                class="flex items-center gap-2 text-sm"
                ><input
                    v-model="form.recipients"
                    type="checkbox"
                    :value="r"
                /><bdi>{{ r }}</bdi></label
            >
        </fieldset>
        <InputError
            class="sm:col-span-2"
            :message="Object.values(form.errors)[0]"
        />
    </FormDialog>
</template>
