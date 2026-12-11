<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, useForm, usePoll } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatMoney } from '@/i18n/formats';

/**
 * Buying a license without an account, and the page the buyer comes back to
 * (PRD-LIC-09). A guest has no texts of modules: every word comes with the page.
 */
type Plan = {
    id: string;
    name: string;
    term_months: number;
    full: number;
    light: number;
    currency: string;
};
const props = defineProps<{
    plans: Plan[];
    instance: string;
    domain: string;
    state: 'waiting' | 'paid' | 'checking' | 'ready' | null;
    license: string | null;
    words: Record<string, string>;
}>();

defineOptions({
    layout: (page: { words: Record<string, string> }) => ({
        title: page.words.title,
        description: '',
        wide: true,
    }),
});

const form = useForm({
    plan_id: props.plans[0]?.id ?? '',
    full_seats: 1,
    light_seats: 0,
    customer_name: '',
    email: '',
    instance_id: props.instance,
    domain: props.domain,
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
const plan = computed(() => props.plans.find((p) => p.id === form.plan_id));

// The payment is told by the provider, a moment after the buyer is back.
const { start, stop } = usePoll(
    5000,
    { only: ['state', 'license'] },
    { autoStart: false },
);
watch(
    () => props.state,
    (state) => (state === 'waiting' || state === 'paid' ? start() : stop()),
    { immediate: true },
);

const download = computed(() =>
    props.license === null
        ? ''
        : `data:text/plain;charset=utf-8,${encodeURIComponent(props.license)}`,
);
</script>

<template>
    <Head :title="words.title" />

    <section v-if="state" class="space-y-4 text-sm" aria-live="polite">
        <p class="text-base">{{ words[`state_${state}`] }}</p>
        <template v-if="license">
            <h2 class="font-medium">{{ words.license }}</h2>
            <code class="block text-xs break-all" dir="ltr">{{ license }}</code>
            <Button as-child>
                <a :href="download" download="license.lic">{{
                    words.license
                }}</a>
            </Button>
            <p>{{ words.install }}</p>
        </template>
    </section>

    <form
        v-else
        class="space-y-4"
        @submit.prevent="form.post('/licensing/buy')"
    >
        <p class="text-sm">{{ words.intro }}</p>
        <SelectField
            v-model="form.plan_id"
            name="plan_id"
            :label="words.plan"
            :errors="errors"
            :options="plans.map((p) => ({ value: p.id, text: p.name }))"
        />
        <p v-if="plan" class="text-sm text-muted-foreground">
            {{ words.price }}
            <bdi
                >{{ formatMoney(plan.full, plan.currency) }} /
                {{ formatMoney(plan.light, plan.currency) }}</bdi
            >
        </p>
        <TextField
            v-model="form.full_seats"
            name="full_seats"
            type="number"
            :label="words.full"
            :errors="errors"
            required
        />
        <TextField
            v-model="form.light_seats"
            name="light_seats"
            type="number"
            :label="words.light"
            :errors="errors"
            required
        />
        <TextField
            v-model="form.customer_name"
            name="customer_name"
            :label="words.customer"
            :errors="errors"
            required
        />
        <TextField
            v-model="form.email"
            name="email"
            type="email"
            :label="words.email"
            :errors="errors"
            required
        />
        <p class="text-sm text-muted-foreground">{{ words.email_help }}</p>
        <TextField
            v-model="form.instance_id"
            name="instance_id"
            :label="words.instance"
            :errors="errors"
            required
        />
        <p class="text-sm text-muted-foreground">
            {{ words.instance_help }}
        </p>
        <TextField
            v-model="form.domain"
            name="domain"
            :label="words.domain"
            :errors="errors"
            required
        />
        <Button type="submit" :disabled="form.processing">{{
            words.submit
        }}</Button>
    </form>
</template>
