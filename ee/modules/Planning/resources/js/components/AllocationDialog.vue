<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import AllocationController from '@/actions/Modules/Planning/Http/AllocationController';
import FormDialog from '@/components/FormDialog.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatHours, parseHours } from '@/lib/hours';
import { requestJson } from '@/lib/requestJson';
import type { Allocation, Member, Package, Preview } from '../types';

/** S-1926: hours of a person on a work package, with what they do to the plan before they are saved. */
const props = defineProps<{
    packages: Package[];
    members: Member[];
    allocation: Allocation | null;
    today: string;
    /** A work package chosen already. */
    on: string | null;
}>();
const open = defineModel<boolean>('open', { required: true });

function values() {
    const a = props.allocation;
    // Hours of somebody who left go to somebody else from the next day on.
    const rest = a !== null && a.open_minutes > 0;
    const target = props.packages.find(
        (p) => p.id === (a?.work_package.id ?? props.on),
    );

    return {
        work_package_id: target?.id ?? '',
        user_id: rest ? '' : (a?.person?.id ?? ''),
        start_date:
            (rest ? a.open_from : a?.start_date) ??
            (target?.start_date && target.start_date > props.today
                ? target.start_date
                : props.today),
        end_date: a?.end_date ?? target?.end_date ?? '',
        mode: !rest && a?.minutes_per_week ? 'week' : 'all',
        hours:
            a === null
                ? ''
                : formatHours(
                      rest ? a.open_minutes : (a.minutes_per_week ?? a.minutes),
                  ),
        tentative: a?.tentative ?? false,
    };
}

const form = useForm(values());
const errors = computed((): Record<string, string | undefined> => ({
    ...(form.errors as Record<string, string | undefined>),
    hours:
        (form.errors as Record<string, string | undefined>).minutes ??
        (form.errors as Record<string, string | undefined>).minutes_per_week ??
        form.errors.hours,
}));
const preview = ref<Preview | null>(null);
const refused = ref<string | null>(null);

const input = computed(() => {
    const minutes = parseHours(form.hours);

    return {
        work_package_id: form.work_package_id,
        user_id: form.user_id,
        start_date: form.start_date,
        end_date: form.end_date,
        ...(minutes === null
            ? {}
            : form.mode === 'week'
              ? { minutes_per_week: minutes }
              : { minutes }),
        tentative: form.tentative,
    };
});
const complete = computed(
    () =>
        form.work_package_id !== '' &&
        form.user_id !== '' &&
        form.start_date !== '' &&
        form.end_date !== '' &&
        (parseHours(form.hours) ?? 0) > 0,
);

let timer: ReturnType<typeof setTimeout> | undefined;
let asked = 0;

watch(open, (shown) => {
    if (shown) {
        form.defaults(values());
        form.reset();
        form.clearErrors();
    }
});
watch(
    [open, input],
    () => {
        clearTimeout(timer);
        // An answer that comes late is about other values.
        const mine = ++asked;
        preview.value = null;
        refused.value = null;

        if (!open.value || !complete.value) {
            return;
        }

        timer = setTimeout(async () => {
            const answer = await requestJson<Preview>(
                'GET',
                AllocationController.preview[
                    '/planning/allocations/preview'
                ].url({
                    query: {
                        ...input.value,
                        tentative: form.tentative ? 1 : 0,
                        ...(props.allocation
                            ? { allocation: props.allocation.id }
                            : {}),
                    },
                }),
            );

            if (mine !== asked) {
                return;
            }

            if (answer.ok) {
                preview.value = answer.data;
            } else {
                refused.value = answer.message;
            }
        }, 400);
    },
    { deep: true },
);
onBeforeUnmount(() => clearTimeout(timer));

const tooMuch = computed(
    () =>
        preview.value?.person?.weeks.filter((w) => (w.over_minutes ?? 0) > 0) ??
        [],
);
const person = computed(() => props.members.find((m) => m.id === form.user_id));

function submit(): void {
    if (parseHours(form.hours) === null) {
        form.setError('hours', t('planning:plan.hours_unread'));

        return;
    }

    const request = form.transform(() => ({
        ...input.value,
        ...(props.allocation ? { version: props.allocation.version } : {}),
    }));
    const then = {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    };

    if (props.allocation) {
        request.put(AllocationController.update.url(props.allocation.id), then);
    } else {
        request.post(AllocationController.store.url(), then);
    }
}
</script>

<template>
    <FormDialog
        v-model:open="open"
        :title="$t(allocation ? 'planning:plan.edit' : 'planning:plan.new')"
        :description="$t('planning:plan.about')"
        :save="$t('planning:plan.save')"
        :processing="form.processing"
        @submit="submit"
    >
        <SelectField
            v-model="form.work_package_id"
            name="work_package_id"
            :label="$t('planning:plan.package')"
            :errors="errors"
            required
            :options="[
                { value: '', text: t('planning:plan.choose') },
                ...packages
                    .filter((p) => p.open || p.id === form.work_package_id)
                    .map((p) => ({ value: p.id, text: `${p.code} ${p.name}` })),
            ]"
        />
        <SelectField
            v-model="form.user_id"
            name="user_id"
            :label="$t('planning:plan.person')"
            :errors="errors"
            required
            :hint="$t('planning:plan.person_hint')"
            :options="[
                { value: '', text: t('planning:plan.choose') },
                ...members.map((m) => ({ value: m.id, text: m.name })),
            ]"
        />
        <TextField
            v-model="form.start_date"
            name="start_date"
            type="date"
            :label="$t('planning:plan.from')"
            :errors="errors"
            required
        />
        <TextField
            v-model="form.end_date"
            name="end_date"
            type="date"
            :label="$t('planning:plan.to')"
            :errors="errors"
            required
        />
        <TextField
            v-model="form.hours"
            name="hours"
            :label="$t('planning:plan.hours')"
            :errors="errors"
            :placeholder="$t('planning:plan.hours_example')"
            required
        />
        <SelectField
            v-model="form.mode"
            name="mode"
            :label="$t('planning:plan.mode')"
            :errors="errors"
            :hint="$t('planning:plan.mode_hint')"
            :options="[
                { value: 'all', text: t('planning:plan.mode_all') },
                { value: 'week', text: t('planning:plan.mode_week') },
            ]"
        />
        <label class="flex items-start gap-2 text-sm sm:col-span-2">
            <input
                v-model="form.tentative"
                type="checkbox"
                name="tentative"
                class="mt-0.5"
            />
            <span
                >{{ $t('planning:plan.tentative') }}
                <span class="block text-muted-foreground">{{
                    $t('planning:plan.tentative_help')
                }}</span></span
            >
        </label>
        <InputError class="sm:col-span-2" :message="errors.version" />
        <div
            class="space-y-1 rounded-card border bg-card p-3 text-sm sm:col-span-2"
            aria-live="polite"
            data-test="preview"
        >
            <p v-if="refused">{{ refused }}</p>
            <p v-else-if="!preview" class="text-muted-foreground">
                {{ $t('planning:plan.preview_wait') }}
            </p>
            <template v-else>
                <p>
                    {{
                        $t('planning:plan.preview_all', {
                            hours: formatHours(preview.minutes),
                        })
                    }}
                </p>
                <template v-if="preview.person">
                    <p
                        v-for="week in tooMuch"
                        :key="week.from"
                        class="font-medium"
                        data-test="too-much"
                    >
                        {{
                            $t('planning:plan.too_much', {
                                day: formatDay(week.from),
                                planned: formatHours(week.planned_minutes),
                                available: formatHours(
                                    week.available_minutes ?? 0,
                                ),
                                over: formatHours(week.over_minutes ?? 0),
                            })
                        }}
                    </p>
                    <p v-if="tooMuch.length > 0" class="text-muted-foreground">
                        {{ $t('planning:plan.all_the_same') }}
                    </p>
                    <p
                        v-else-if="
                            preview.person.weeks.some(
                                (w) => w.available_minutes === null,
                            )
                        "
                        class="text-muted-foreground"
                    >
                        {{ $t('planning:plan.unknown') }}
                    </p>
                    <p v-else>
                        {{
                            $t('planning:plan.fits', {
                                name: person?.name ?? '',
                            })
                        }}
                    </p>
                </template>
                <p v-else class="text-muted-foreground" data-test="not-shown">
                    {{ $t('planning:plan.not_shown') }}
                </p>
                <p
                    v-if="(preview.package?.over_minutes ?? 0) > 0"
                    class="font-medium"
                    data-test="package-over"
                >
                    {{
                        $t('planning:plan.package_over', {
                            over: formatHours(
                                preview.package?.over_minutes ?? 0,
                            ),
                            planned: formatHours(
                                preview.package?.planned_minutes ?? 0,
                            ),
                        })
                    }}
                </p>
            </template>
        </div>
    </FormDialog>
</template>
