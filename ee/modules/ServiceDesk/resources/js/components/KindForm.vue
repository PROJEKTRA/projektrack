<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextareaField from '@/components/TextareaField.vue';
import TextField from '@/components/TextField.vue';
import { t } from '@/i18n/strings';
import type { FormKind } from '../types';
import FilesField from './FilesField.vue';

/** The questions of a kind of request, as the customer fills them in; also the preview in the settings. */
const props = defineProps<{
    kind: FormKind;
    errors: Record<string, string | undefined>;
}>();
const answers = defineModel<Record<string, string | string[]>>('answers', {
    required: true,
});
const files = defineModel<Record<string, File[]>>('files', { required: true });

const text = (id: string): string => {
    const value = answers.value[id];

    return typeof value === 'string' ? value : '';
};
const set = (id: string, value: string | string[]) =>
    (answers.value = { ...answers.value, [id]: value });
const picked = (id: string): string[] => {
    const value = answers.value[id];

    return Array.isArray(value) ? value : [];
};
const label = (q: FormKind['questions'][number]) =>
    q.required
        ? t('servicedesk:portal.needed', { question: q.label })
        : q.label;
const name = (id: string) => `answers.${id}`;
const questions = computed(() => props.kind.questions);
</script>

<template>
    <div v-for="q in questions" :key="q.id" data-test="question">
        <TextareaField
            v-if="q.kind === 'long'"
            :model-value="text(q.id)"
            :name="name(q.id)"
            :label="label(q)"
            :errors="errors"
            :maxlength="5000"
            @update:model-value="set(q.id, $event)"
        />
        <SelectField
            v-else-if="q.kind === 'choice'"
            :model-value="text(q.id)"
            :name="name(q.id)"
            :label="label(q)"
            :errors="errors"
            :options="[
                { value: '', text: t('servicedesk:portal.choose') },
                ...q.options.map((o) => ({ value: o.id, text: o.label })),
            ]"
            @update:model-value="set(q.id, $event)"
        />
        <fieldset v-else-if="q.kind === 'choices'" class="space-y-2">
            <legend class="text-sm font-medium">{{ label(q) }}</legend>
            <label
                v-for="o in q.options"
                :key="o.id"
                class="flex items-center gap-2 text-sm"
                ><input
                    type="checkbox"
                    :checked="picked(q.id).includes(o.id)"
                    @change="
                        set(
                            q.id,
                            picked(q.id).includes(o.id)
                                ? picked(q.id).filter((x) => x !== o.id)
                                : [...picked(q.id), o.id],
                        )
                    "
                /><bdi>{{ o.label }}</bdi></label
            >
            <InputError :message="errors[name(q.id)]" />
        </fieldset>
        <fieldset v-else-if="q.kind === 'file'" class="space-y-2">
            <legend class="text-sm font-medium">{{ label(q) }}</legend>
            <FilesField
                :model-value="files[q.id] ?? []"
                :label="$t('servicedesk:portal.files_add')"
                :error="errors[name(q.id)]"
                @update:model-value="files = { ...files, [q.id]: $event }"
            />
        </fieldset>
        <TextField
            v-else
            :model-value="text(q.id)"
            :name="name(q.id)"
            :label="label(q)"
            :errors="errors"
            :type="q.kind === 'date' ? 'date' : 'text'"
            :decimal="q.kind === 'number'"
            :inputmode="q.kind === 'number' ? 'decimal' : undefined"
            :maxlength="255"
            @update:model-value="set(q.id, String($event ?? ''))"
        />
    </div>
</template>
