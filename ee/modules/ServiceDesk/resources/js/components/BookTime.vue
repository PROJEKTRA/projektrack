<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import DeskController from '@/actions/Modules/ServiceDesk/Http/DeskController';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import { formatHours, parseHours } from '@/lib/hours';
import { useShortcuts } from '@/lib/shortcuts';
import type { RequestTime } from '../types';
import PlaceFields from './PlaceFields.vue';
import type { PlaceProject } from './PlaceFields.vue';

/** Minutes on a request (S-1905). Without a project it asks for one first and keeps what was typed. */
const props = defineProps<{
    id: string;
    time: RequestTime;
    projects: PlaceProject[] | null;
    /** What stands in the service report belongs to one person of the customer. */
    onlyRequester: boolean;
}>();

const form = useForm({
    date: props.time.today,
    minutes: '',
    note: '',
    job_role_id: props.time.roles[0]?.id ?? '',
    project_id: '',
    work_package_id: '',
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
/** 45 is minutes, 1:30 hours and minutes. */
const minutes = computed(() =>
    /^\d{1,4}$/.test(form.minutes.trim())
        ? Number(form.minutes)
        : parseHours(form.minutes),
);
const at = ref<HTMLElement | null>(null);

useShortcuts({
    b: {
        text: 'servicedesk:keys.book',
        on: () => props.time.book,
        run: () =>
            at.value
                ?.querySelector<HTMLElement>('input[name=minutes]')
                ?.focus(),
    },
});

function book(): void {
    form.transform((data) => ({
        ...data,
        minutes: minutes.value,
        job_role_id: data.job_role_id || null,
    })).post(DeskController.time.url(props.id), {
        preserveScroll: true,
        onSuccess: () => form.reset('minutes', 'note'),
    });
}
</script>

<template>
    <section class="space-y-3" :aria-label="$t('servicedesk:time.title')">
        <h2 class="font-medium">{{ $t('servicedesk:time.title') }}</h2>
        <p class="text-sm" data-test="request-minutes">
            {{ $t('work:time.sum', { time: formatHours(time.minutes) }) }}
        </p>
        <form
            v-if="time.book"
            ref="at"
            class="grid items-end gap-3 sm:grid-cols-2 lg:grid-cols-4"
            data-test="time-form"
            @submit.prevent="book"
        >
            <PlaceFields
                v-if="projects"
                v-model:project="form.project_id"
                v-model:package="form.work_package_id"
                :projects="projects"
                :errors="errors"
                :none="t('servicedesk:choose')"
            />
            <TextField
                v-model="form.minutes"
                name="minutes"
                required
                autocomplete="off"
                :label="$t('servicedesk:time.minutes')"
                :errors="errors"
            />
            <TextField
                v-model="form.date"
                name="date"
                type="date"
                required
                :label="$t('work:time.date')"
                :errors="errors"
            />
            <TextField
                v-model="form.note"
                name="time_note"
                :maxlength="500"
                :label="$t('work:time.note')"
                :errors="{ time_note: errors.note }"
            />
            <SelectField
                v-if="time.roles.length > 0"
                v-model="form.job_role_id"
                name="job_role_id"
                :label="$t('work:time.role')"
                :errors="errors"
                :options="
                    time.roles.map((r) => ({ value: r.id, text: r.name }))
                "
            />
            <p class="col-span-full text-sm text-muted-foreground">
                {{
                    $t(
                        `servicedesk:time.${onlyRequester ? 'hint_only' : 'hint'}`,
                    )
                }}
            </p>
            <InputError
                class="col-span-full"
                :message="
                    errors.description ??
                    errors.time ??
                    (projects ? undefined : errors.work_package_id)
                "
            />
            <Button
                type="submit"
                variant="outline"
                class="justify-self-start"
                :disabled="form.processing"
                data-test="book"
                >{{ $t('work:time.book') }}</Button
            >
        </form>
    </section>
</template>
