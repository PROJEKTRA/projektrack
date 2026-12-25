<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { toast } from 'vue-sonner';
import PersonDataController from '@/actions/App/Http/Controllers/Admin/PersonDataController';
import UserController from '@/actions/App/Http/Controllers/Admin/UserController';
import Heading from '@/components/Heading.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import { postDownload } from '@/lib/requestJson';

/*
 * The data of a person as a file (S-1765), and the name removed after the
 * person left (S-1766).
 */
const props = defineProps<{
    person: { id: string; name: string; email: string };
    state: 'anonymous' | 'active' | 'open' | 'ready';
    /** What has to be finished first, as sentences. */
    open: string[];
}>();

defineOptions({
    layout: (props: { person: { id: string } }) => ({
        breadcrumbs: [
            { title: t('core:users.title'), href: UserController.index() },
            {
                title: t('core:privacy.title'),
                href: PersonDataController.show(props.person.id),
            },
        ],
    }),
});

const exporting = ref(false);
const form = useForm({ name: '' });

// A form post with the CSRF token, never a link (SEC-34).
async function download(): Promise<void> {
    exporting.value = true;
    const ok = await postDownload(
        PersonDataController.exportMethod.url(props.person.id),
        {},
    );
    exporting.value = false;

    if (!ok) {
        toast.error(t('core:common.error_title'));
    }
}

function anonymize(): void {
    form.post(PersonDataController.anonymize.url(props.person.id), {
        preserveScroll: true,
    });
}
</script>

<template>
    <Head :title="$t('core:privacy.title')" />

    <div class="max-w-3xl space-y-8 px-4 py-6">
        <Heading :title="$t('core:privacy.title')" :description="person.name" />

        <section class="space-y-3">
            <h2 class="font-semibold">{{ $t('core:privacy.export_title') }}</h2>
            <p class="text-sm">{{ $t('core:privacy.export_text') }}</p>
            <Button
                variant="outline"
                :disabled="exporting"
                data-test="export-person"
                @click="download"
                >{{ $t('core:privacy.export') }}</Button
            >
        </section>

        <section class="space-y-3 border-t pt-6">
            <h2 class="font-semibold">
                {{ $t('core:privacy.anonymize_title') }}
            </h2>
            <p
                v-if="state === 'anonymous'"
                class="text-sm"
                data-test="person-anonymous"
            >
                {{ $t('core:privacy.anonymous') }}
            </p>
            <template v-else>
                <dl class="space-y-2 text-sm">
                    <template
                        v-for="part in ['goes', 'stays', 'issued']"
                        :key="part"
                    >
                        <dt class="font-medium">
                            {{ $t(`core:privacy.${part}`) }}
                        </dt>
                        <dd>{{ $t(`core:privacy.${part}_text`) }}</dd>
                    </template>
                </dl>
                <p
                    v-if="state === 'active'"
                    class="text-sm font-medium"
                    data-test="person-active"
                >
                    {{ $t('core:privacy.active') }}
                </p>
                <div
                    v-else-if="state === 'open'"
                    class="text-sm"
                    data-test="person-open"
                >
                    <p class="font-medium">{{ $t('core:privacy.first') }}</p>
                    <ul class="list-disc ps-5">
                        <li v-for="text in open" :key="text">{{ text }}</li>
                    </ul>
                </div>
                <form
                    v-else
                    class="max-w-md space-y-3"
                    @submit.prevent="anonymize"
                >
                    <TextField
                        v-model="form.name"
                        name="name"
                        autocomplete="off"
                        :label="$t('core:privacy.name')"
                        :errors="form.errors"
                        required
                    />
                    <Button
                        type="submit"
                        variant="destructive"
                        :disabled="form.processing"
                        data-test="anonymize-person"
                        >{{ $t('core:privacy.anonymize') }}</Button
                    >
                </form>
            </template>
        </section>
    </div>
</template>
