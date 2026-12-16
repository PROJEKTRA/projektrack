<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import InboundTabs from '../components/InboundTabs.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import IncomingInvoiceController from '@/actions/Modules/EinvoiceInbound/Http/IncomingInvoiceController';
import MailboxController from '@/actions/Modules/EinvoiceInbound/Http/MailboxController';
import Heading from '@/components/Heading.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';

const props = defineProps<{
    mailbox: {
        host: string;
        username: string;
        checked_at: string | null;
        error: string | null;
    } | null;
    mails: {
        id: string;
        received_at: string;
        sender: string;
        subject: string;
        results:
            | { file: string; invoice: string | null; error: string | null }[]
            | null;
    }[];
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('einvoice_inbound:title'),
                href: IncomingInvoiceController.index(),
            },
            {
                title: t('einvoice_inbound:mailbox.title'),
                href: MailboxController.show(),
            },
        ],
    }),
});

const form = useForm({
    host: props.mailbox?.host ?? '',
    username: props.mailbox?.username ?? '',
    password: '',
});
const removal = useForm({});

function save(): void {
    form.put(MailboxController.save.url(), {
        preserveScroll: true,
        onSuccess: () => form.reset('password'),
    });
}
</script>

<template>
    <Head :title="$t('einvoice_inbound:mailbox.title')" />

    <div class="max-w-3xl space-y-6 px-4 py-6">
        <Heading
            :title="$t('einvoice_inbound:mailbox.title')"
            :description="$t('einvoice_inbound:mailbox.description')"
        />
        <InboundTabs current="mailbox" can-manage />
        <p
            v-if="mailbox?.error"
            class="rounded-lg border border-destructive p-4 text-sm"
            role="alert"
        >
            {{ $t(`einvoice_inbound:errors.${mailbox.error}`) }}
        </p>
        <p v-if="mailbox?.checked_at" class="text-sm" role="status">
            {{
                $t('einvoice_inbound:mailbox.checked', {
                    date: formatDateTime(mailbox.checked_at),
                })
            }}
        </p>
        <form
            class="pt-form grid gap-4 rounded-lg border p-4 sm:grid-cols-2"
            @submit.prevent="save"
        >
            <TextField
                v-model="form.host"
                class="sm:col-span-2"
                name="host"
                :label="$t('einvoice_inbound:mailbox.host')"
                :errors="form.errors"
                :maxlength="191"
                autocomplete="off"
                required
            />
            <TextField
                v-model="form.username"
                name="username"
                :label="$t('einvoice_inbound:mailbox.username')"
                :errors="form.errors"
                :maxlength="191"
                autocomplete="off"
                required
            />
            <TextField
                v-model="form.password"
                name="password"
                type="password"
                :label="$t('einvoice_inbound:mailbox.password')"
                :errors="form.errors"
                autocomplete="new-password"
                :required="!mailbox"
            />
            <p class="text-sm text-muted-foreground sm:col-span-2">
                {{
                    mailbox
                        ? $t('einvoice_inbound:mailbox.password_kept')
                        : $t('einvoice_inbound:mailbox.help')
                }}
            </p>
            <div class="flex flex-wrap gap-2 sm:col-span-2">
                <Button
                    type="submit"
                    :disabled="form.processing"
                    data-test="save-mailbox"
                    >{{ $t('einvoice_inbound:mailbox.save') }}</Button
                >
                <Button
                    v-if="mailbox"
                    type="button"
                    variant="ghost"
                    :disabled="removal.processing"
                    @click="removal.delete(MailboxController.remove.url())"
                    >{{ $t('einvoice_inbound:mailbox.remove') }}</Button
                >
            </div>
        </form>

        <section v-if="mailbox" class="space-y-2">
            <h2 class="font-medium">
                {{ $t('einvoice_inbound:mailbox.mails') }}
            </h2>
            <p v-if="mails.length === 0" class="text-sm text-muted-foreground">
                {{ $t('einvoice_inbound:mailbox.no_mails') }}
            </p>
            <article
                v-for="m in mails"
                :key="m.id"
                class="space-y-1 rounded-lg border p-3 text-sm"
            >
                <p class="font-medium">
                    <bdi>{{
                        m.subject || $t('einvoice_inbound:mailbox.no_subject')
                    }}</bdi>
                </p>
                <p class="text-muted-foreground">
                    <bdi>{{ formatDateTime(m.received_at) }}</bdi>
                    <bdi v-if="m.sender" class="ms-2">{{ m.sender }}</bdi>
                </p>
                <p v-if="m.results === null">
                    {{ $t('einvoice_inbound:mailbox.unreadable') }}
                </p>
                <p v-else-if="m.results.length === 0">
                    {{ $t('einvoice_inbound:mailbox.no_files') }}
                </p>
                <p v-for="(r, i) in m.results ?? []" :key="i">
                    <Link
                        v-if="r.invoice"
                        class="text-primary underline-offset-4 hover:underline"
                        :href="IncomingInvoiceController.show.url(r.invoice)"
                        ><bdi>{{ r.file }}</bdi></Link
                    >
                    <template v-else
                        ><bdi>{{ r.file }}</bdi
                        >: {{ r.error }}</template
                    >
                </p>
            </article>
        </section>
    </div>
</template>
