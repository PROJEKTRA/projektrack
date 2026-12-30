<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { onMounted, ref } from 'vue';
import ReleaseTimeController from '@/actions/Modules/Product/Http/ReleaseTimeController';
import FieldHint from '@/components/FieldHint.vue';
import FormDialog from '@/components/FormDialog.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { formatDay, formatNumber } from '@/i18n/formats';
import { formatHours } from '@/lib/hours';
import { requestJson } from '@/lib/requestJson';
import type { Errors } from '../types';

/** What is open in a release beside the time the team has until its planned day (S-1942). */
const props = defineProps<{
    productId: string;
    releaseId: string;
    editable: boolean;
}>();

type Fit = {
    way: 'hours' | 'sprints' | null;
    why: string | null;
    from: string;
    to: string | null;
    unit: string;
    open: string;
    missing: number;
    time: number | null;
    over: number | null;
    people: number;
    absences: boolean;
    average: string | null;
    needed: number | null;
    left: number | null;
    fits: boolean | null;
    shares?: { id: string; name: string; percent: number }[];
};

const fit = ref<Fit | null>(null);
const failed = ref(false);
const editing = ref(false);
const form = useForm({
    shares: [] as { id: string; name: string; percent: number | string }[],
});

async function load(): Promise<void> {
    const answer = await requestJson<Fit>(
        'GET',
        ReleaseTimeController.time.url([props.productId, props.releaseId]),
    );

    if (answer.ok) {
        fit.value = answer.data;
        failed.value = false;
    } else {
        failed.value = true;
    }
}

onMounted(load);

function edit(): void {
    form.clearErrors();
    form.shares = (fit.value?.shares ?? []).map((s) => ({ ...s }));
    editing.value = true;
}

function save(): void {
    form.put(
        ReleaseTimeController.share.url([props.productId, props.releaseId]),
        {
            preserveScroll: true,
            onSuccess: () => {
                editing.value = false;
                void load();
            },
        },
    );
}
</script>

<template>
    <section
        class="space-y-3 rounded-card border bg-card p-5"
        :aria-label="$t('product:time.title')"
        data-test="release-time"
    >
        <div class="flex flex-wrap items-center gap-2">
            <h3 class="font-medium">{{ $t('product:time.title') }}</h3>
            <FieldHint
                :id="`time-${releaseId}`"
                :label="$t('product:time.title')"
                :text="$t('product:time.what')"
            />
            <Badge
                v-if="fit?.way"
                :variant="
                    fit.fits === null
                        ? 'secondary'
                        : fit.fits
                          ? 'default'
                          : 'destructive'
                "
                data-test="release-fits"
                >{{
                    fit.fits === null
                        ? $t('product:time.unknown')
                        : fit.fits
                          ? $t('product:time.fits')
                          : $t('product:time.not')
                }}</Badge
            >
            <Button
                v-if="editable && fit?.shares?.length"
                class="ms-auto"
                size="sm"
                variant="secondary"
                data-test="set-time"
                @click="edit"
                >{{ $t('product:time.set') }}</Button
            >
        </div>

        <p v-if="failed" role="alert" class="text-sm">
            {{ $t('product:time.failed') }}
        </p>
        <Skeleton v-else-if="!fit" class="h-16 w-full" />
        <p
            v-else-if="fit.why"
            class="max-w-3xl text-sm text-muted-foreground"
            data-test="time-why"
        >
            {{ $t(`product:time.why.${fit.why}`) }}
        </p>
        <template v-else>
            <dl
                v-if="fit.way === 'hours'"
                class="flex flex-wrap gap-x-10 gap-y-3 text-sm"
            >
                <div>
                    <dt class="text-muted-foreground">
                        {{ $t('product:time.there') }}
                    </dt>
                    <dd class="text-lg">
                        <bdi>{{ formatHours(fit.time ?? 0) }}</bdi>
                    </dd>
                    <dd class="text-muted-foreground">
                        {{
                            $t('product:time.of', {
                                n: fit.people,
                                from: formatDay(fit.from),
                                to: formatDay(fit.to ?? ''),
                            })
                        }}
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">
                        {{ $t('product:time.open') }}
                    </dt>
                    <dd class="text-lg">
                        <bdi>{{ formatHours(Number(fit.open)) }}</bdi>
                    </dd>
                    <dd data-test="time-over">
                        {{
                            (fit.over ?? 0) > 0
                                ? $t('product:time.over', {
                                      hours: formatHours(fit.over ?? 0),
                                  })
                                : $t('product:time.spare', {
                                      hours: formatHours(-(fit.over ?? 0)),
                                  })
                        }}
                    </dd>
                </div>
            </dl>
            <div v-else class="space-y-1 text-sm">
                <p class="text-base" data-test="time-sprints">
                    {{
                        $t('product:time.sprints', {
                            needed: fit.needed ?? 0,
                            left: fit.left ?? 0,
                            day: formatDay(fit.to ?? ''),
                        })
                    }}
                </p>
                <p class="text-muted-foreground">
                    {{
                        $t(`product:time.average.${fit.unit}`, {
                            amount: formatNumber(
                                Number(fit.average),
                                fit.average?.includes('.') ? 1 : 0,
                            ),
                        })
                    }}
                </p>
            </div>
            <p v-if="fit.missing" class="text-sm" data-test="time-missing">
                {{ $t('product:time.missing', { n: fit.missing }) }}
            </p>
            <p v-if="fit.way === 'hours'" class="text-sm text-muted-foreground">
                {{ $t('product:time.elsewhere') }}
                <template v-if="!fit.absences">{{
                    $t('product:time.no_absences')
                }}</template>
            </p>
        </template>
    </section>

    <FormDialog
        v-model:open="editing"
        :title="$t('product:time.set')"
        :description="$t('product:time.set_hint')"
        :save="$t('core:common.save')"
        :processing="form.processing"
        @submit="save"
    >
        <p
            v-if="(form.errors as Errors).shares"
            role="alert"
            class="text-sm text-destructive sm:col-span-2"
        >
            {{ (form.errors as Errors).shares }}
        </p>
        <TextField
            v-for="(s, i) in form.shares"
            :key="s.id"
            v-model="s.percent"
            :name="`shares.${i}.percent`"
            type="number"
            min="0"
            max="100"
            inputmode="numeric"
            :label="s.name"
            :errors="form.errors as Errors"
            required
        />
    </FormDialog>
</template>
