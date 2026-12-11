<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { X } from '@lucide/vue';
import { computed, ref } from 'vue';
import CertificateController from '@/actions/Modules/Crm/Http/CertificateController';
import FormDialog from '@/components/FormDialog.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';

export type Certificate = {
    id: string;
    state: string | null;
    number: string;
    reason: string;
    valid_from: string;
    valid_to: string | null;
    file: boolean;
};

const props = defineProps<{
    company: string;
    certificates: Certificate[];
    states: Record<string, string>;
    manage: boolean;
}>();

const open = ref(false);
const form = useForm({
    state: '',
    number: '',
    reason: '',
    valid_from: '',
    valid_to: '',
    file: null as File | null,
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
const states = computed(() => [
    { value: '', text: t('crm:certificate.all_states') },
    ...Object.entries(props.states).map(([value, text]) => ({ value, text })),
]);

function save(): void {
    form.transform((d) => ({
        ...d,
        state: d.state || null,
        valid_to: d.valid_to || null,
    })).post(CertificateController.store.url(props.company), {
        onSuccess: () => {
            open.value = false;
            form.reset();
        },
    });
}

function remove(id: string): void {
    router.delete(CertificateController.destroy.url([props.company, id]), {
        preserveScroll: true,
    });
}
</script>

<template>
    <section>
        <div class="mb-2 flex items-center justify-between gap-4">
            <h2 class="font-medium">{{ $t('crm:certificate.title') }}</h2>
            <Button
                v-if="manage"
                size="sm"
                variant="secondary"
                data-test="add-certificate"
                @click="open = true"
                >{{ $t('crm:certificate.add') }}</Button
            >
        </div>
        <p v-if="certificates.length === 0" class="text-muted-foreground">
            {{ $t('crm:none') }}
        </p>
        <ul class="space-y-3 text-sm">
            <li
                v-for="c in certificates"
                :key="c.id"
                class="flex items-start justify-between gap-2"
            >
                <div>
                    <span class="font-medium"
                        ><bdi>{{ c.number }}</bdi></span
                    >
                    <p class="text-muted-foreground">
                        <bdi
                            >{{
                                c.state
                                    ? states.find((s) => s.value === c.state)
                                          ?.text
                                    : $t('crm:certificate.all_states')
                            }}, {{ c.reason }}</bdi
                        >
                    </p>
                    <p class="text-muted-foreground">
                        <bdi>{{
                            [c.valid_from, c.valid_to]
                                .filter((d): d is string => d !== null)
                                .map((d) => formatDay(d))
                                .join(' - ')
                        }}</bdi>
                        <a
                            v-if="c.file"
                            class="ms-2 underline"
                            :href="
                                CertificateController.file.url([company, c.id])
                            "
                            download
                            >{{ $t('crm:certificate.file') }}</a
                        >
                    </p>
                </div>
                <Button
                    v-if="manage"
                    size="icon"
                    variant="ghost"
                    :aria-label="`${$t('crm:certificate.remove')}: ${c.number}`"
                    @click="remove(c.id)"
                    ><X class="size-4"
                /></Button>
            </li>
        </ul>
        <FormDialog
            v-model:open="open"
            :title="$t('crm:certificate.add')"
            :description="$t('crm:certificate.description')"
            :save="$t('crm:save')"
            :processing="form.processing"
            @submit="save"
        >
            <SelectField
                v-model="form.state"
                name="state"
                :label="$t('crm:certificate.state')"
                :errors="errors"
                :options="states"
            />
            <TextField
                v-model="form.number"
                name="number"
                :maxlength="60"
                :label="$t('crm:certificate.number')"
                :errors="errors"
                required
            />
            <TextField
                v-model="form.reason"
                name="reason"
                :maxlength="191"
                :label="$t('crm:certificate.reason')"
                :errors="errors"
                required
            />
            <TextField
                v-model="form.valid_from"
                name="valid_from"
                type="date"
                :label="$t('crm:certificate.valid_from')"
                :errors="errors"
                required
            />
            <TextField
                v-model="form.valid_to"
                name="valid_to"
                type="date"
                :label="$t('crm:certificate.valid_to')"
                :errors="errors"
            />
            <label class="space-y-2 text-sm sm:col-span-2"
                ><span class="font-medium">{{
                    $t('crm:certificate.file')
                }}</span>
                <input
                    type="file"
                    accept=".pdf,.png,.jpg,.jpeg"
                    class="block w-full"
                    @change="
                        form.file =
                            ($event.target as HTMLInputElement).files?.[0] ??
                            null
                    " />
                <InputError :message="errors.file"
            /></label>
        </FormDialog>
    </section>
</template>
