<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import IntegrationController from '@/actions/App/Http/Controllers/Admin/IntegrationController';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';

type Option = { value: string; text: string };
type Call = {
    id: string;
    event: string;
    status: 'waiting' | 'sent' | 'failed';
    attempts: number;
    answer: number | null;
    at: string;
};

const props = defineProps<{
    providers: {
        id: string;
        name: string;
        issuer: string;
        client_id: string;
    }[];
    apps: {
        id: string;
        name: string;
        confidential: boolean;
        redirects: string[];
        scopes: string[];
        per_minute: number;
    }[];
    webhooks: {
        id: string;
        name: string;
        url: string;
        events: string[];
        active: boolean;
        calls: Call[];
    }[];
    chat: { host: string | null };
    scopes: Option[];
    events: Option[];
    callbacks: Record<string, string>;
    addresses: { authorize: string; token: string; revoke: string };
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('core:integrations.title'),
                href: IntegrationController.index(),
            },
        ],
    }),
});

const page = usePage();
const secret = computed(
    () =>
        (
            page.flash as {
                secret?: {
                    kind: 'app' | 'webhook';
                    id: string;
                    text: string | null;
                };
            }
        ).secret,
);

const provider = useForm({
    name: '',
    issuer: '',
    client_id: '',
    client_secret: '',
});
const app = useForm({
    name: '',
    redirects: '',
    scopes: [] as string[],
    confidential: true,
    per_minute: '60',
});
const webhook = useForm({ name: '', url: '', events: [] as string[] });
const chatForm = useForm({ url: '' });

const eventText = (key: string): string =>
    props.events.find((e) => e.value === key)?.text ?? key;
// Errors of one address of the list show at the field.
const redirectError = computed(
    () =>
        Object.entries(app.errors).find(([k]) =>
            k.startsWith('redirects'),
        )?.[1],
);

function addProvider(): void {
    provider.post(IntegrationController.storeProvider.url(), {
        preserveScroll: true,
        onSuccess: () => provider.reset(),
    });
}

function addApp(): void {
    app.transform((data) => ({
        ...data,
        redirects: data.redirects.split(/\s+/).filter(Boolean),
    })).post(IntegrationController.storeApp.url(), {
        preserveScroll: true,
        onSuccess: () => app.reset(),
    });
}

function addWebhook(): void {
    webhook.post(IntegrationController.storeWebhook.url(), {
        preserveScroll: true,
        onSuccess: () => webhook.reset(),
    });
}

function saveChat(): void {
    chatForm.put(IntegrationController.storeChat.url(), {
        preserveScroll: true,
        onSuccess: () => chatForm.reset(),
    });
}

const removingChat = ref(false);

function removeChat(): void {
    removingChat.value = false;
    router.delete(IntegrationController.destroyChat.url(), {
        preserveScroll: true,
    });
}

function remove(url: string, name: string): void {
    if (window.confirm(t('core:integrations.confirm', { name }))) {
        router.delete(url, { preserveScroll: true });
    }
}
</script>

<template>
    <Head :title="$t('core:integrations.title')" />

    <div class="max-w-3xl space-y-10 px-4 py-6">
        <Heading
            :title="$t('core:integrations.title')"
            :description="$t('core:integrations.description')"
        />

        <div
            v-if="secret"
            class="space-y-2 rounded-lg border border-primary p-4 text-sm"
            role="status"
            data-test="secret"
        >
            <p v-if="secret.text" class="font-medium">
                {{ $t('core:integrations.once') }}
            </p>
            <p v-if="secret.kind === 'app'" class="break-all">
                {{ $t('core:integrations.apps.client_id') }}:
                <code dir="ltr" data-test="client-id">{{ secret.id }}</code>
            </p>
            <p v-if="secret.text" class="break-all">
                {{ $t('core:integrations.secret') }}:
                <code dir="ltr" data-test="secret-text">{{ secret.text }}</code>
            </p>
        </div>

        <section class="space-y-4">
            <Heading
                variant="small"
                :title="$t('core:integrations.sso.title')"
                :description="$t('core:integrations.sso.description')"
            />
            <ul v-if="providers.length" class="divide-y rounded-lg border">
                <li
                    v-for="p in providers"
                    :key="p.id"
                    class="flex flex-wrap items-center justify-between gap-3 p-4"
                >
                    <div class="min-w-0">
                        <bdi class="font-medium">{{ p.name }}</bdi>
                        <p class="text-sm break-all text-muted-foreground">
                            <bdi dir="ltr">{{ p.issuer }}</bdi>
                        </p>
                        <p class="text-sm break-all">
                            {{ $t('core:integrations.sso.callback') }}:
                            <code dir="ltr">{{ callbacks[p.id] }}</code>
                        </p>
                    </div>
                    <Button
                        variant="ghost"
                        @click="
                            remove(
                                IntegrationController.destroyProvider.url(p.id),
                                p.name,
                            )
                        "
                        >{{ $t('core:integrations.delete') }}</Button
                    >
                </li>
            </ul>
            <form
                class="grid gap-4 rounded-lg border p-4 sm:grid-cols-2"
                @submit.prevent="addProvider"
            >
                <TextField
                    v-model="provider.name"
                    name="sso-name"
                    :label="$t('core:integrations.name')"
                    :errors="{ 'sso-name': provider.errors.name }"
                    :maxlength="80"
                    required
                />
                <TextField
                    v-model="provider.issuer"
                    name="issuer"
                    type="url"
                    dir="ltr"
                    :label="$t('core:integrations.sso.issuer')"
                    :errors="provider.errors"
                    :maxlength="500"
                    required
                />
                <TextField
                    v-model="provider.client_id"
                    name="client_id"
                    dir="ltr"
                    :label="$t('core:integrations.apps.client_id')"
                    :errors="provider.errors"
                    :maxlength="255"
                    required
                />
                <TextField
                    v-model="provider.client_secret"
                    name="client_secret"
                    type="password"
                    dir="ltr"
                    autocomplete="off"
                    :label="$t('core:integrations.secret')"
                    :errors="provider.errors"
                    :maxlength="1000"
                />
                <div class="sm:col-span-2">
                    <Button
                        type="submit"
                        :disabled="provider.processing"
                        data-test="add-provider"
                        >{{ $t('core:integrations.add') }}</Button
                    >
                </div>
            </form>
        </section>

        <section class="space-y-4">
            <Heading
                variant="small"
                :title="$t('core:integrations.apps.title')"
                :description="$t('core:integrations.apps.description')"
            />
            <ul v-if="apps.length" class="divide-y rounded-lg border">
                <li
                    v-for="a in apps"
                    :key="a.id"
                    class="flex flex-wrap items-center justify-between gap-3 p-4"
                >
                    <div class="min-w-0 text-sm">
                        <bdi class="text-base font-medium">{{ a.name }}</bdi>
                        <p class="break-all text-muted-foreground">
                            {{ $t('core:integrations.apps.client_id') }}:
                            <code dir="ltr">{{ a.id }}</code>
                        </p>
                        <p class="break-all text-muted-foreground">
                            <bdi dir="ltr">{{ a.scopes.join(', ') }}</bdi>
                        </p>
                    </div>
                    <Button
                        variant="ghost"
                        @click="
                            remove(
                                IntegrationController.destroyApp.url(a.id),
                                a.name,
                            )
                        "
                        >{{ $t('core:integrations.delete') }}</Button
                    >
                </li>
            </ul>
            <form
                class="grid gap-4 rounded-lg border p-4 sm:grid-cols-2"
                @submit.prevent="addApp"
            >
                <dl class="space-y-1 text-sm break-all sm:col-span-2">
                    <div v-for="(url, key) in addresses" :key="key">
                        <dt class="inline">
                            {{ $t(`core:integrations.apps.${key}`) }}:
                        </dt>
                        <dd class="inline">
                            <code dir="ltr">{{ url }}</code>
                        </dd>
                    </div>
                </dl>
                <TextField
                    v-model="app.name"
                    name="app-name"
                    :label="$t('core:integrations.name')"
                    :errors="{ 'app-name': app.errors.name }"
                    :maxlength="80"
                    required
                />
                <TextField
                    v-model="app.per_minute"
                    name="per_minute"
                    type="number"
                    :label="$t('core:integrations.apps.per_minute')"
                    :errors="app.errors"
                    required
                />
                <div class="grid gap-2 sm:col-span-2">
                    <Label for="redirects">{{
                        $t('core:integrations.apps.redirects')
                    }}</Label>
                    <textarea
                        id="redirects"
                        v-model="app.redirects"
                        dir="ltr"
                        rows="2"
                        required
                        class="rounded-md border bg-transparent px-3 py-2 text-sm"
                    />
                    <InputError :message="redirectError" />
                </div>
                <fieldset class="space-y-2 sm:col-span-2">
                    <legend class="text-sm font-medium">
                        {{ $t('core:integrations.apps.scopes') }}
                    </legend>
                    <div class="grid gap-1 sm:grid-cols-2">
                        <label
                            v-for="s in scopes"
                            :key="s.value"
                            class="flex items-start gap-2 text-sm"
                        >
                            <input
                                v-model="app.scopes"
                                type="checkbox"
                                :value="s.value"
                                class="mt-1"
                            />
                            <span>{{ s.text }}</span>
                        </label>
                    </div>
                    <InputError :message="app.errors.scopes" />
                </fieldset>
                <label class="flex items-start gap-2 text-sm sm:col-span-2">
                    <input
                        v-model="app.confidential"
                        type="checkbox"
                        class="mt-1"
                    />
                    <span>{{ $t('core:integrations.apps.confidential') }}</span>
                </label>
                <div class="sm:col-span-2">
                    <Button
                        type="submit"
                        :disabled="app.processing"
                        data-test="add-app"
                        >{{ $t('core:integrations.add') }}</Button
                    >
                </div>
            </form>
        </section>

        <section class="space-y-4">
            <Heading
                variant="small"
                :title="$t('core:integrations.webhooks.title')"
                :description="$t('core:integrations.webhooks.description')"
            />
            <ul v-if="webhooks.length" class="divide-y rounded-lg border">
                <li v-for="w in webhooks" :key="w.id" class="space-y-3 p-4">
                    <div
                        class="flex flex-wrap items-center justify-between gap-3"
                    >
                        <div class="min-w-0 text-sm">
                            <p class="flex items-center gap-2">
                                <bdi class="text-base font-medium">{{
                                    w.name
                                }}</bdi>
                                <Badge v-if="!w.active" variant="secondary">{{
                                    $t('core:integrations.webhooks.off')
                                }}</Badge>
                            </p>
                            <p class="break-all text-muted-foreground">
                                <bdi dir="ltr">{{ w.url }}</bdi>
                            </p>
                            <p class="text-muted-foreground">
                                {{ w.events.map(eventText).join(', ') }}
                            </p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <Button
                                variant="outline"
                                @click="
                                    router.post(
                                        IntegrationController.tryWebhook.url(
                                            w.id,
                                        ),
                                        {},
                                        { preserveScroll: true },
                                    )
                                "
                                >{{
                                    $t('core:integrations.webhooks.try')
                                }}</Button
                            >
                            <Button
                                variant="outline"
                                @click="
                                    router.put(
                                        IntegrationController.updateWebhook.url(
                                            w.id,
                                        ),
                                        { active: !w.active },
                                        { preserveScroll: true },
                                    )
                                "
                                >{{
                                    w.active
                                        ? $t('core:integrations.webhooks.stop')
                                        : $t('core:integrations.webhooks.start')
                                }}</Button
                            >
                            <Button
                                variant="ghost"
                                @click="
                                    remove(
                                        IntegrationController.destroyWebhook.url(
                                            w.id,
                                        ),
                                        w.name,
                                    )
                                "
                                >{{ $t('core:integrations.delete') }}</Button
                            >
                        </div>
                    </div>
                    <ul v-if="w.calls.length" class="space-y-1 text-sm">
                        <li
                            v-for="c in w.calls"
                            :key="c.id"
                            class="flex flex-wrap gap-x-3 text-muted-foreground"
                        >
                            <bdi>{{ formatDateTime(c.at) }}</bdi>
                            <span>{{ eventText(c.event) }}</span>
                            <span
                                :class="{
                                    'text-destructive': c.status === 'failed',
                                }"
                                >{{
                                    $t(
                                        `core:integrations.webhooks.status.${c.status}`,
                                    )
                                }}<bdi v-if="c.answer" dir="ltr">
                                    ({{ c.answer }})</bdi
                                ></span
                            >
                        </li>
                    </ul>
                </li>
            </ul>
            <form
                class="grid gap-4 rounded-lg border p-4 sm:grid-cols-2"
                @submit.prevent="addWebhook"
            >
                <TextField
                    v-model="webhook.name"
                    name="webhook-name"
                    :label="$t('core:integrations.name')"
                    :errors="{ 'webhook-name': webhook.errors.name }"
                    :maxlength="80"
                    required
                />
                <TextField
                    v-model="webhook.url"
                    name="url"
                    type="url"
                    dir="ltr"
                    :label="$t('core:integrations.webhooks.url')"
                    :errors="webhook.errors"
                    :maxlength="500"
                    required
                />
                <fieldset class="space-y-2 sm:col-span-2">
                    <legend class="text-sm font-medium">
                        {{ $t('core:integrations.webhooks.events') }}
                    </legend>
                    <div class="grid gap-1 sm:grid-cols-2">
                        <label
                            v-for="e in events"
                            :key="e.value"
                            class="flex items-start gap-2 text-sm"
                        >
                            <input
                                v-model="webhook.events"
                                type="checkbox"
                                :value="e.value"
                                class="mt-1"
                            />
                            <span>{{ e.text }}</span>
                        </label>
                    </div>
                    <InputError :message="webhook.errors.events" />
                </fieldset>
                <p class="text-sm text-muted-foreground sm:col-span-2">
                    {{ $t('core:integrations.webhooks.signature') }}
                </p>
                <div class="sm:col-span-2">
                    <Button
                        type="submit"
                        :disabled="webhook.processing"
                        data-test="add-webhook"
                        >{{ $t('core:integrations.add') }}</Button
                    >
                </div>
            </form>
        </section>

        <section class="space-y-4">
            <Heading
                variant="small"
                :title="$t('core:integrations.chat.title')"
                :description="$t('core:integrations.chat.description')"
            />
            <p class="text-sm text-muted-foreground" data-test="chat-state">
                {{
                    chat.host === null
                        ? $t('core:integrations.chat.off')
                        : $t('core:integrations.chat.on', { host: chat.host })
                }}
            </p>
            <form
                class="grid gap-4 rounded-lg border p-4"
                @submit.prevent="saveChat"
            >
                <TextField
                    v-model="chatForm.url"
                    name="url"
                    type="url"
                    dir="ltr"
                    autocomplete="off"
                    :label="$t('core:integrations.chat.url')"
                    :errors="chatForm.errors"
                    :maxlength="500"
                    required
                />
                <div class="flex flex-wrap gap-2">
                    <Button
                        type="submit"
                        :disabled="chatForm.processing"
                        data-test="save-chat"
                        >{{ $t('core:integrations.chat.set') }}</Button
                    >
                    <template v-if="chat.host !== null">
                        <Button
                            type="button"
                            variant="outline"
                            data-test="try-chat"
                            @click="
                                router.post(
                                    IntegrationController.tryChat.url(),
                                    {},
                                    { preserveScroll: true },
                                )
                            "
                            >{{ $t('core:integrations.chat.try') }}</Button
                        >
                        <Button
                            type="button"
                            variant="ghost"
                            data-test="remove-chat"
                            @click="removingChat = true"
                            >{{ $t('core:integrations.chat.remove') }}</Button
                        >
                    </template>
                </div>
            </form>
        </section>
    </div>

    <FormDialog
        v-model:open="removingChat"
        :title="$t('core:integrations.chat.remove')"
        :description="$t('core:integrations.chat.confirm')"
        :save="$t('core:integrations.chat.remove')"
        :processing="false"
        @submit="removeChat"
    />
</template>
