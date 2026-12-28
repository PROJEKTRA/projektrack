<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import SelectField from '@/components/SelectField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';

/*
 * The look of the documents of a customer or of one draft (S-1853). The server sends it only to who
 * may choose it, and only when there is a look with a name.
 */
const props = defineProps<{
    look: {
        value: string;
        options: { value: string; text: string }[];
        /** The look of the customer a draft follows. */
        follows: string | null;
        url: string;
    };
}>();

const form = useForm({ look: props.look.value });
const options = computed(() => [
    {
        value: '',
        text: props.look.follows
            ? t('core:look.as_customer', { name: props.look.follows })
            : t('core:look.as_company'),
    },
    ...props.look.options,
]);

function save(): void {
    form.transform((data) => ({ look: data.look || null })).put(
        props.look.url,
        { preserveScroll: true, onSuccess: () => form.defaults() },
    );
}
</script>

<template>
    <form
        class="flex flex-wrap items-end gap-2"
        data-test="look-choice"
        @submit.prevent="save"
    >
        <div class="min-w-56">
            <SelectField
                v-model="form.look"
                name="look"
                :label="$t('core:look.title')"
                :options="options"
                :errors="form.errors"
            />
        </div>
        <Button
            type="submit"
            variant="outline"
            :disabled="form.processing || !form.isDirty"
            >{{ $t('core:common.save') }}</Button
        >
    </form>
</template>
