<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { watch } from 'vue';
import IdeaOutsideController from '@/actions/Modules/Product/Http/IdeaOutsideController';
import FormDialog from '@/components/FormDialog.vue';
import InputError from '@/components/InputError.vue';
import type { Errors } from '../types';

/** Whether customers send ideas for the product in the portal, and what they see (S-2071). */
const props = defineProps<{
    productId: string;
    now: { open: boolean; votes: boolean };
    /** A closed product can only be closed for customers too. */
    active: boolean;
}>();
const open = defineModel<boolean>('open', { required: true });
const form = useForm({ open: false, votes: false });

watch(open, (is) => {
    if (is) {
        form.clearErrors();
        form.open = props.now.open;
        form.votes = props.now.votes;
    }
});

function save(): void {
    form.put(IdeaOutsideController.portal.url(props.productId), {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    });
}
</script>

<template>
    <FormDialog
        v-model:open="open"
        :title="$t('product:customers.title')"
        :description="$t('product:customers.what')"
        :save="$t('core:common.save')"
        :processing="form.processing"
        @submit="save"
    >
        <label
            class="flex items-start gap-2 text-sm sm:col-span-2 pointer-coarse:min-h-10"
            ><input
                v-model="form.open"
                type="checkbox"
                class="mt-0.5 size-4 shrink-0"
                :disabled="!active && !now.open"
                data-test="portal-open"
            /><span
                >{{ $t('product:customers.open') }}
                <span class="block text-muted-foreground">{{
                    $t('product:customers.open_hint')
                }}</span></span
            ></label
        >
        <label
            class="flex items-start gap-2 text-sm sm:col-span-2 pointer-coarse:min-h-10"
            ><input
                v-model="form.votes"
                type="checkbox"
                class="mt-0.5 size-4 shrink-0"
                :disabled="!form.open"
            />{{ $t('product:customers.votes') }}</label
        >
        <InputError
            class="sm:col-span-2"
            :message="(form.errors as Errors).product"
        />
    </FormDialog>
</template>
