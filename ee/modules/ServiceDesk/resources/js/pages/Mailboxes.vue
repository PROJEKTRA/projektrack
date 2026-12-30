<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, router, useForm, usePoll } from '@inertiajs/vue3';
import { computed, nextTick, ref } from 'vue';
import DeskController from '@/actions/Modules/ServiceDesk/Http/DeskController';
import MailboxesController from '@/actions/Modules/ServiceDesk/Http/MailboxesController';
import DateInput from '@/components/DateInput.vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import DeskTabs from '../components/DeskTabs.vue';

/** Mailboxes whose mails become requests: tried before they are saved, tested in both directions, and how they do. */
type Mailbox = {
    id: string;
    name: string;
    address: string;
    host: string;
    username: string;
    request_type_id: string | null;
    checked_at: string | null;
    error: string | null;
    test: 'none' | 'sent' | 'works' | 'late';
    today: number;
};
const props = defineProps<{
    mailboxes: Mailbox[];
    limit: number;
    kinds: { id: string; name: string }[];
    sender: string;
    may: {
        requests: boolean;
        kinds: boolean;
        targets: boolean;
        settings: boolean;
    };
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('servicedesk:module_name'),
                href: DeskController.index(),
            },
            {
                title: t('servicedesk:mailbox.title'),
                href: MailboxesController.index(),
            },
        ],
    }),
});

/** The mailbox that is open for changes; empty for a new one, null while the form is closed. */
const open = ref<string | null>(props.mailboxes.length === 0 ? '' : null);
const form = useForm({
    id: '',
    name: '',
    address: '',
    host: '',
    username: '',
    password: '',
    request_type_id: '',
    from: '',
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
const sending = useForm({});
const known = computed(() =>
    props.mailboxes.some(
        (m) => m.address.toLowerCase() === props.sender.toLowerCase(),
    ),
);

// The test mail comes back with the next check: the page says so by itself.
usePoll(30_000, { only: ['mailboxes'] });

function edit(mailbox: Mailbox | null): void {
    form.clearErrors();
    form.id = mailbox?.id ?? '';
    form.name = mailbox?.name ?? '';
    form.address = mailbox?.address ?? '';
    form.host = mailbox?.host ?? '';
    form.username = mailbox?.username ?? '';
    form.password = '';
    form.request_type_id = mailbox?.request_type_id ?? '';
    form.from = '';
    open.value = form.id;
    void nextTick(() =>
        document
            .querySelector<HTMLInputElement>('form[data-test="mailbox"] input')
            ?.focus(),
    );
}

const plain = (data: ReturnType<typeof form.data>) => ({
    ...data,
    request_type_id: data.request_type_id || null,
    from: data.from || null,
});

function test(): void {
    form.transform(plain).post(MailboxesController.test.url(), {
        preserveScroll: true,
        preserveState: true,
    });
}

function save(): void {
    const options = {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            open.value = null;
        },
    };

    if (form.id === '') {
        form.transform(plain).post(MailboxesController.store.url(), options);
    } else {
        form.transform(plain).put(
            MailboxesController.update.url(form.id),
            options,
        );
    }
}

function remove(mailbox: Mailbox): void {
    if (window.confirm(t('servicedesk:mailbox.remove_confirm'))) {
        router.delete(MailboxesController.destroy.url(mailbox.id), {
            preserveScroll: true,
            onSuccess: () => (open.value = null),
        });
    }
}
</script>

<template>
    <Head :title="$t('servicedesk:mailbox.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('servicedesk:mailbox.title')"
            :description="$t('servicedesk:mailbox.description')"
        />
        <DeskTabs
            current="mailboxes"
            :requests="may.requests"
            :kinds="may.kinds"
            :targets="may.targets"
            :settings="may.settings"
        />

        <div class="max-w-3xl space-y-6">
            <article
                v-for="m in mailboxes"
                :key="m.id"
                class="space-y-3 rounded-lg border p-4"
                data-test="mailbox-card"
            >
                <div class="flex flex-wrap items-center gap-2">
                    <h2 class="font-medium">
                        <bdi>{{ m.name }}</bdi>
                    </h2>
                    <bdi class="text-sm break-all text-muted-foreground">{{
                        m.address
                    }}</bdi>
                </div>
                <p
                    v-if="m.error"
                    class="rounded-lg border border-destructive p-3 text-sm"
                    role="alert"
                >
                    {{ $t(`servicedesk:mailbox.error.${m.error}`) }}
                </p>
                <p class="text-sm">
                    <template v-if="m.checked_at">{{
                        $t('servicedesk:mailbox.checked', {
                            date: formatDateTime(m.checked_at),
                        })
                    }}</template>
                    ·
                    {{ $t('servicedesk:mailbox.today', { count: m.today }) }}
                </p>
                <p class="text-sm" role="status" data-test="test-state">
                    {{ $t(`servicedesk:mailbox.test_state.${m.test}`) }}
                </p>
                <div class="flex flex-wrap gap-2">
                    <Button
                        size="sm"
                        variant="outline"
                        :disabled="sending.processing"
                        :aria-label="`${$t('servicedesk:mailbox.send_test')}: ${m.name}`"
                        @click="
                            sending.post(MailboxesController.send.url(m.id), {
                                preserveScroll: true,
                            })
                        "
                        >{{ $t('servicedesk:mailbox.send_test') }}</Button
                    >
                    <Button
                        size="sm"
                        variant="outline"
                        :aria-label="`${$t('servicedesk:mailbox.change')}: ${m.name}`"
                        @click="edit(m)"
                        >{{ $t('servicedesk:mailbox.change') }}</Button
                    >
                    <Button
                        size="sm"
                        variant="ghost"
                        :aria-label="`${$t('servicedesk:mailbox.remove')}: ${m.name}`"
                        @click="remove(m)"
                        >{{ $t('servicedesk:mailbox.remove') }}</Button
                    >
                </div>
            </article>
            <InputError
                :message="(sending.errors as Record<string, string>).test"
            />

            <EmptyState
                v-if="mailboxes.length === 0 && open === null"
                :title="$t('servicedesk:mailbox.none')"
            />
            <Button
                v-if="open === null && mailboxes.length < limit"
                data-test="add-mailbox"
                @click="edit(null)"
                >{{ $t('servicedesk:mailbox.add') }}</Button
            >

            <form
                v-if="open !== null"
                class="grid gap-4 rounded-lg border p-4 sm:grid-cols-2"
                data-test="mailbox"
                @submit.prevent="save"
            >
                <h2 class="font-medium sm:col-span-2">
                    {{
                        open === ''
                            ? $t('servicedesk:mailbox.add')
                            : $t('servicedesk:mailbox.change')
                    }}
                </h2>
                <TextField
                    v-model="form.name"
                    name="name"
                    :label="$t('servicedesk:mailbox.name')"
                    :errors="errors"
                    :maxlength="80"
                    required
                />
                <TextField
                    v-model="form.address"
                    name="address"
                    type="email"
                    :label="$t('servicedesk:mailbox.address')"
                    :errors="errors"
                    :maxlength="191"
                    autocomplete="off"
                    required
                />
                <TextField
                    v-model="form.host"
                    class="sm:col-span-2"
                    name="host"
                    :label="$t('servicedesk:mailbox.host')"
                    :errors="errors"
                    :maxlength="191"
                    autocomplete="off"
                    required
                />
                <TextField
                    v-model="form.username"
                    name="username"
                    :label="$t('servicedesk:mailbox.username')"
                    :errors="errors"
                    :maxlength="191"
                    autocomplete="off"
                    required
                />
                <TextField
                    v-model="form.password"
                    name="password"
                    type="password"
                    :label="$t('servicedesk:mailbox.password')"
                    :errors="errors"
                    autocomplete="new-password"
                    :required="open === ''"
                />
                <p class="text-sm text-muted-foreground sm:col-span-2">
                    {{
                        open === ''
                            ? $t('servicedesk:mailbox.help')
                            : $t('servicedesk:mailbox.password_kept')
                    }}
                </p>
                <SelectField
                    v-model="form.request_type_id"
                    name="request_type_id"
                    :label="$t('servicedesk:mailbox.kind')"
                    :errors="errors"
                    :options="[
                        {
                            value: '',
                            text: $t('servicedesk:mailbox.kind_none'),
                        },
                        ...kinds.map((k) => ({ value: k.id, text: k.name })),
                    ]"
                />
                <div class="grid content-start gap-1.5">
                    <Label for="mailbox-from">{{
                        $t('servicedesk:mailbox.from')
                    }}</Label>
                    <DateInput
                        id="mailbox-from"
                        v-model="form.from"
                        name="from"
                    />
                    <p class="text-sm text-muted-foreground">
                        {{ $t('servicedesk:mailbox.from_hint') }}
                    </p>
                    <InputError :message="errors.from" />
                </div>
                <div class="flex flex-wrap gap-2 sm:col-span-2">
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-test="save-mailbox"
                        >{{ $t('servicedesk:mailbox.save') }}</Button
                    >
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="form.processing"
                        data-test="try-mailbox"
                        @click="test"
                        >{{ $t('servicedesk:mailbox.test') }}</Button
                    >
                    <Button
                        v-if="mailboxes.length > 0"
                        type="button"
                        variant="ghost"
                        @click="open = null"
                        >{{ $t('servicedesk:cancel') }}</Button
                    >
                </div>
            </form>

            <p
                v-if="mailboxes.length > 0 && !known"
                class="text-sm text-muted-foreground"
                role="note"
            >
                {{ $t('servicedesk:mailbox.sender', { address: sender }) }}
            </p>
        </div>
    </div>
</template>
