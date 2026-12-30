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
import { Checkbox } from '@/components/ui/checkbox';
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
        <label class="flex items-start gap-2 text-sm sm:col-span-2"
            ><Checkbox
                :model-value="form.open"
                :disabled="!active && !now.open"
                data-test="portal-open"
                @update:model-value="form.open = $event === true"
            /><span
                >{{ $t('product:customers.open') }}
                <span class="block text-muted-foreground">{{
                    $t('product:customers.open_hint')
                }}</span></span
            ></label
        >
        <label class="flex items-start gap-2 text-sm sm:col-span-2"
            ><Checkbox
                :model-value="form.votes"
                :disabled="!form.open"
                @update:model-value="form.votes = $event === true"
            />{{ $t('product:customers.votes') }}</label
        >
        <InputError
            class="sm:col-span-2"
            :message="(form.errors as Errors).product"
        />
    </FormDialog>
</template>
