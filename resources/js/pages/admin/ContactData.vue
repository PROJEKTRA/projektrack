<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { toast } from 'vue-sonner';
import ContactDataController from '@/actions/App/Http/Controllers/Admin/ContactDataController';
import UserController from '@/actions/App/Http/Controllers/Admin/UserController';
import Heading from '@/components/Heading.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatPlain } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { postDownload, requestJson } from '@/lib/requestJson';

/*
 * What is stored about somebody without an account, by e-mail address: as a
 * file, and removed (S-1783).
 */
type Found = { label: string; count: number }[];

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('core:users.title'), href: UserController.index() },
            {
                title: t('core:privacy.contact.title'),
                href: ContactDataController.show(),
            },
        ],
    }),
});

const email = ref('');
/** The address the list below is about. */
const shown = ref('');
const found = ref<Found | null>(null);
const warnings = ref<string[]>([]);
const error = ref('');
const busy = ref(false);

async function find(): Promise<void> {
    busy.value = true;
    const result = await requestJson<{ found: Found; warnings: string[] }>(
        'POST',
        ContactDataController.find.url(),
        { email: email.value },
    );
    busy.value = false;
    error.value = result.ok
        ? ''
        : (result.message ?? t('core:common.error_title'));
    found.value = result.ok ? result.data.found : null;
    warnings.value = result.ok ? result.data.warnings : [];
    shown.value = email.value;
}

// A form post with the CSRF token, never a link (SEC-34).
async function download(): Promise<void> {
    busy.value = true;
    const ok = await postDownload(ContactDataController.exportMethod.url(), {
        email: shown.value,
    });
    busy.value = false;

    if (!ok) {
        toast.error(t('core:common.error_title'));
    }
}

function remove(): void {
    router.post(
        ContactDataController.forget.url(),
        { email: shown.value },
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => (busy.value = true),
            onFinish: () => (busy.value = false),
            onSuccess: () => void find(),
        },
    );
}
</script>

<template>
    <Head :title="$t('core:privacy.contact.title')" />

    <div class="max-w-3xl space-y-8 px-4 py-6">
        <Heading
            :title="$t('core:privacy.contact.title')"
            :description="$t('core:privacy.contact.text')"
        />

        <form
            class="flex max-w-xl flex-wrap items-end gap-3"
            @submit.prevent="find"
        >
            <TextField
                v-model="email"
                class="min-w-64 flex-1"
                name="email"
                type="email"
                autocomplete="off"
                :label="$t('core:privacy.contact.email')"
                :errors="{ email: error }"
                :maxlength="254"
                required
            />
            <Button type="submit" :disabled="busy" data-test="find-contact">{{
                $t('core:privacy.contact.find')
            }}</Button>
        </form>

        <div aria-live="polite">
            <p
                v-if="found?.length === 0"
                class="text-sm"
                data-test="contact-none"
            >
                {{ $t('core:privacy.contact.none') }}
            </p>
            <section v-else-if="found" class="space-y-3">
                <h2 class="font-semibold">
                    {{ $t('core:privacy.contact.found') }}:
                    <bdi class="break-all">{{ shown }}</bdi>
                </h2>
                <p class="text-sm">{{ $t('core:privacy.contact.files') }}</p>
                <dl class="max-w-sm text-sm" data-test="contact-found">
                    <div
                        v-for="area in found"
                        :key="area.label"
                        class="flex justify-between gap-4 border-b py-2"
                    >
                        <dt>{{ area.label }}</dt>
                        <dd class="tabular-nums">
                            {{ formatPlain(area.count) }}
                        </dd>
                    </div>
                </dl>
                <Button
                    variant="outline"
                    :disabled="busy"
                    data-test="export-contact"
                    @click="download"
                    >{{ $t('core:privacy.export') }}</Button
                >
                <div class="space-y-2 border-t pt-4 text-sm">
                    <p>{{ $t('core:privacy.contact.goes') }}</p>
                    <p>{{ $t('core:privacy.contact.stays') }}</p>
                    <p
                        v-for="warning in warnings"
                        :key="warning"
                        class="font-medium text-destructive"
                        data-test="contact-warning"
                    >
                        {{ warning }}
                    </p>
                </div>
                <Button
                    variant="destructive"
                    :disabled="busy"
                    data-test="remove-contact"
                    @click="remove"
                    >{{ $t('core:privacy.contact.remove') }}</Button
                >
            </section>
        </div>
    </div>
</template>
