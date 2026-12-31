<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Target } from '@lucide/vue';
import { computed, ref } from 'vue';
import GoalController from '@/actions/Modules/Product/Http/GoalController';
import InitiativeController from '@/actions/Modules/Product/Http/InitiativeController';
import ProductController from '@/actions/Modules/Product/Http/ProductController';
import EmptyState from '@/components/EmptyState.vue';
import FormDialog from '@/components/FormDialog.vue';
import SelectField from '@/components/SelectField.vue';
import TextareaField from '@/components/TextareaField.vue';
import { Button } from '@/components/ui/button';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import GoalDialog from '../components/GoalDialog.vue';
import ProductHead from '../components/ProductHead.vue';
import ProgressBar from '../components/ProgressBar.vue';
import StateBadge from '../components/StateBadge.vue';
import type { Errors, Goal, Heading, Named } from '../types';

const props = defineProps<{
    product: Heading;
    goals: Goal[];
    may: { manage: boolean; share: boolean };
    people?: Named[];
}>();

defineOptions({
    layout: (page: { product: Heading }) => ({
        breadcrumbs: [
            { title: t('product:title'), href: ProductController.index() },
            {
                title: page.product.name,
                href: ProductController.overview(page.product.id),
            },
            {
                title: t('product:goal.title'),
                href: GoalController.index(page.product.id),
            },
        ],
    }),
});

const editable = computed(
    () => props.may.manage && props.product.state === 'active',
);
const writing = ref(false);
const chosen = ref<Goal | null>(null);
const closing = ref(false);
const end = useForm({ state: 'reached', outcome: '' });

function write(goal: Goal | null): void {
    chosen.value = goal;
    writing.value = true;
}

function askClose(goal: Goal): void {
    chosen.value = goal;
    end.reset();
    end.clearErrors();
    closing.value = true;
}

function close(): void {
    if (chosen.value) {
        end.put(GoalController.close.url([props.product.id, chosen.value.id]), {
            preserveScroll: true,
            onSuccess: () => (closing.value = false),
        });
    }
}

function reopen(goal: Goal): void {
    router.put(
        GoalController.close.url([props.product.id, goal.id]),
        { state: 'open' },
        { preserveScroll: true },
    );
}

function destroy(goal: Goal): void {
    if (window.confirm(t('product:goal.delete_ask'))) {
        router.delete(GoalController.destroy.url([props.product.id, goal.id]), {
            preserveScroll: true,
        });
    }
}
</script>

<template>
    <Head :title="`${$t('product:goal.title')}: ${product.name}`" />

    <div class="space-y-6 px-4 py-6">
        <ProductHead :product="product" current="goals">
            <Button
                v-if="editable && goals.length"
                data-test="create-goal"
                @click="write(null)"
                >{{ $t('product:goal.create') }}</Button
            >
        </ProductHead>

        <EmptyState
            v-if="goals.length === 0"
            :title="$t('product:goal.empty')"
            :description="$t('product:goal.empty_hint')"
            :icon="Target"
        >
            <Button
                v-if="editable"
                data-test="create-goal"
                @click="write(null)"
                >{{ $t('product:goal.create') }}</Button
            >
        </EmptyState>

        <ul v-else class="space-y-3">
            <li
                v-for="g in goals"
                :id="`goal-${g.id}`"
                :key="g.id"
                class="grid gap-4 rounded-card border bg-card p-5 md:grid-cols-[minmax(0,1fr)_16rem]"
                :class="g.parent_id && 'ms-6 md:ms-10'"
            >
                <div class="min-w-0 space-y-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 class="font-medium">
                            <bdi>{{ g.title }}</bdi>
                        </h2>
                        <StateBadge kind="goal" :state="g.state" />
                    </div>
                    <p
                        v-if="g.state === 'dropped' && g.parent_id"
                        class="text-sm text-muted-foreground"
                    >
                        {{ $t('product:goal.not_above') }}
                    </p>
                    <p
                        v-if="g.reason"
                        class="text-sm whitespace-pre-line"
                        dir="auto"
                    >
                        {{ g.reason }}
                    </p>
                    <p
                        v-if="g.outcome"
                        class="border-s-2 ps-3 text-sm whitespace-pre-line text-muted-foreground"
                        dir="auto"
                    >
                        {{ g.outcome }}
                    </p>
                    <p
                        class="flex flex-wrap gap-x-3 text-sm text-muted-foreground"
                    >
                        <bdi v-if="g.starts_on">{{
                            formatDay(g.starts_on)
                        }}</bdi>
                        <bdi v-if="g.ends_on">{{ formatDay(g.ends_on) }}</bdi>
                        <bdi v-if="g.responsible">{{ g.responsible.name }}</bdi>
                    </p>
                    <ul
                        v-if="g.initiatives.length"
                        class="flex flex-wrap gap-2 text-sm"
                    >
                        <li v-for="i in g.initiatives" :key="i.id">
                            <Link
                                :href="
                                    InitiativeController.initiative.url([
                                        product.id,
                                        i.id,
                                    ])
                                "
                                class="inline-block rounded-md border px-2 py-1 hover:bg-muted"
                                ><bdi>{{ i.title }}</bdi></Link
                            >
                        </li>
                    </ul>
                </div>
                <div class="space-y-3">
                    <p
                        v-if="g.state !== 'open'"
                        class="text-xs text-muted-foreground"
                    >
                        {{ $t('product:goal.kept') }}
                    </p>
                    <ProgressBar :progress="g.progress" />
                    <div v-if="editable" class="flex flex-wrap gap-2">
                        <Button
                            size="sm"
                            variant="secondary"
                            :aria-label="`${$t('product:goal.edit')}: ${g.title}`"
                            @click="write(g)"
                            >{{ $t('product:change') }}</Button
                        >
                        <Button
                            v-if="g.state === 'open'"
                            size="sm"
                            variant="ghost"
                            :aria-label="`${$t('product:goal.close')}: ${g.title}`"
                            data-test="close-goal"
                            @click="askClose(g)"
                            >{{ $t('product:goal.close') }}</Button
                        >
                        <Button
                            v-else
                            size="sm"
                            variant="ghost"
                            :aria-label="`${$t('product:goal.reopen')}: ${g.title}`"
                            @click="reopen(g)"
                            >{{ $t('product:goal.reopen') }}</Button
                        >
                        <Button
                            size="sm"
                            variant="ghost"
                            :aria-label="`${$t('product:delete')}: ${g.title}`"
                            @click="destroy(g)"
                            >{{ $t('product:delete') }}</Button
                        >
                    </div>
                </div>
            </li>
        </ul>
    </div>

    <template v-if="editable">
        <GoalDialog
            v-model:open="writing"
            :product-id="product.id"
            :goal="chosen"
            :goals="goals"
            :people="people ?? []"
            :share="may.share"
        />
        <FormDialog
            v-model:open="closing"
            :title="$t('product:goal.close')"
            :description="$t('product:goal.close_hint')"
            :save="$t('product:goal.close')"
            :processing="end.processing"
            @submit="close"
        >
            <SelectField
                v-model="end.state"
                name="state"
                :label="$t('product:field.state')"
                :errors="end.errors as Errors"
                :options="
                    ['reached', 'not_reached', 'dropped'].map((s) => ({
                        value: s,
                        text: $t(`product:goal.state.${s}`),
                    }))
                "
            />
            <TextareaField
                v-model="end.outcome"
                class="sm:col-span-2"
                name="outcome"
                :label="$t('product:field.outcome')"
                :errors="end.errors as Errors"
                :rows="2"
                :maxlength="1000"
            />
        </FormDialog>
    </template>
</template>
