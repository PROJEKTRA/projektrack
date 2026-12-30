<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import PortalController from '@/actions/Modules/ServiceDesk/Http/PortalController';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextareaField from '@/components/TextareaField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import ClosedNote from '../../components/ClosedNote.vue';
import FilesField from '../../components/FilesField.vue';
import KindForm from '../../components/KindForm.vue';
import KindIcon from '../../components/KindIcon.vue';
import type { FormKind } from '../../types';

/** A new request (S-1894, S-1895): first the kind, then its questions. */
const props = defineProps<{
    /** Nothing new can be sent (S-1998). */
    closed: boolean;
    kinds: FormKind[];
    companies: { id: string; name: string }[];
    filesLimit: number;
    /** What the company says about AI and the data (S-1913); empty for nothing. */
    aiNote: string;
    /** The closed request it is about (S-1996). */
    about: {
        number: number;
        label: string;
        subject: string;
        company_id: string;
    } | null;
}>();

// One kind is no choice.
const chosen = ref<FormKind | null>(
    props.kinds.length === 1 ? props.kinds[0] : null,
);
const form = useForm({
    company_id:
        props.about?.company_id ??
        (props.companies.length === 1 ? props.companies[0].id : ''),
    about: props.about?.number ?? null,
    request_type_id: null as string | null,
    subject: '',
    body: '',
    answers: {} as Record<string, string | string[]>,
    answer_files: {} as Record<string, File[]>,
    files: [] as File[],
    // Sent twice over a slow line is still one request.
    key: crypto.randomUUID(),
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

function send(): void {
    form.transform((data) => ({
        ...data,
        request_type_id: chosen.value?.id ?? null,
    })).post(PortalController.store.url(), { forceFormData: true });
}
</script>

<template>
    <Head :title="$t('servicedesk:portal.nav.new')" />

    <h1 class="text-xl font-semibold">
        {{ $t('servicedesk:portal.nav.new') }}
    </h1>
    <ClosedNote v-if="closed" />
    <p v-if="about" class="text-sm" data-test="about">
        {{ $t('servicedesk:portal.about', { number: about.label }) }}
        <bdi>{{ about.subject }}</bdi>
    </p>
    <InputError :message="errors.about" />
    <p v-if="!closed && companies.length === 0">
        {{ $t('servicedesk:portal.no_company') }}
    </p>
    <template v-else-if="!closed">
        <section v-if="kinds.length > 1" class="space-y-3">
            <h2 class="font-medium">
                {{ $t('servicedesk:portal.what') }}
            </h2>
            <div class="grid gap-3 sm:grid-cols-2">
                <button
                    v-for="k in kinds"
                    :key="k.id ?? ''"
                    type="button"
                    class="flex items-start gap-3 rounded-lg border p-4 text-start focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
                    :class="chosen === k ? 'border-primary bg-primary/10' : ''"
                    :aria-pressed="chosen === k"
                    data-test="kind"
                    @click="chosen = k"
                >
                    <KindIcon :icon="k.icon" />
                    <span class="min-w-0">
                        <bdi class="block font-medium">{{ k.name }}</bdi>
                        <bdi class="block text-sm text-muted-foreground">{{
                            k.description
                        }}</bdi>
                    </span>
                </button>
            </div>
            <InputError :message="errors.request_type_id" />
        </section>

        <form
            v-if="chosen"
            class="space-y-5"
            data-test="request-form"
            @submit.prevent="send"
        >
            <h2 v-if="kinds.length > 1" class="font-medium">
                <bdi>{{ chosen.name }}</bdi>
            </h2>
            <SelectField
                v-if="companies.length > 1"
                v-model="form.company_id"
                name="company_id"
                :label="$t('servicedesk:portal.for_company')"
                :errors="errors"
                :options="[
                    { value: '', text: t('servicedesk:portal.choose') },
                    ...companies.map((c) => ({ value: c.id, text: c.name })),
                ]"
            />
            <TextField
                v-model="form.subject"
                name="subject"
                required
                :maxlength="200"
                :label="$t('servicedesk:portal.subject')"
                :errors="errors"
            />
            <KindForm
                v-model:answers="form.answers"
                v-model:files="form.answer_files"
                :kind="chosen"
                :errors="errors"
            />
            <TextareaField
                v-model="form.body"
                name="body"
                :rows="6"
                :maxlength="10000"
                :label="
                    chosen.questions.length > 0
                        ? $t('servicedesk:portal.more')
                        : $t('servicedesk:portal.text')
                "
                :errors="errors"
            />
            <FilesField
                v-model="form.files"
                :label="$t('servicedesk:portal.files_add')"
                :error="errors.files"
            />
            <p class="text-sm text-muted-foreground">
                {{ $t('servicedesk:portal.files_hint', { count: filesLimit }) }}
                {{ $t('servicedesk:portal.final') }}
            </p>
            <p
                v-if="aiNote"
                class="text-sm whitespace-pre-line text-muted-foreground"
                dir="auto"
                data-test="ai-note"
            >
                {{ aiNote }}
            </p>
            <Button
                type="submit"
                :disabled="form.processing"
                data-test="send"
                >{{ $t('servicedesk:portal.send') }}</Button
            >
        </form>
    </template>
</template>
