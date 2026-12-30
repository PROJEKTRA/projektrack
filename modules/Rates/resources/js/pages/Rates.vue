<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import RateTabs from '../components/RateTabs.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Coins, Plus } from '@lucide/vue';
import { computed, onMounted, ref } from 'vue';
import RateController from '@/actions/Modules/Rates/Http/RateController';
import WorkRoleController from '@/actions/Modules/Rates/Http/WorkRoleController';
import CurrencyField from '@/components/CurrencyField.vue';
import FormDialog from '@/components/FormDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDay } from '@/i18n/formats';
import { formatDecimal, showDecimal } from '@/lib/decimal';
import { t } from '@/i18n/strings';

type Rule = {
    id: string;
    kind: string;
    scope: string;
    name: string;
    rate: string;
    currency: string;
    valid_from: string;
    valid_to: string | null;
};
type Assignment = {
    id: string;
    user: string;
    role: string;
    valid_from: string;
    valid_to: string | null;
};

const props = defineProps<{
    rules: Rule[];
    exchange: {
        id: string;
        from: string;
        to: string;
        rate: string;
        date: string;
    }[];
    kinds: string[];
    scopes: string[];
    choices: Record<string, { value: string; text: string }[]>;
    currency: string;
    today: string;
    assignments?: Assignment[];
    projectRoles?: {
        id: string;
        project: string;
        user: string;
        role: string;
        priced: boolean;
    }[];
    /** From Admin > Users (BL-071): the rate dialog opens for this person. */
    person?: string | null;
    /** From a client or a contract (S-1721): the level to add a rate on. */
    prefill?: { scope: string; scope_id: string } | null;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('rates:title'), href: RateController.index() },
        ],
    }),
});

const open = ref(false);
const ending = ref<Rule | null>(null);
const endOpen = ref(false);
const form = useForm({
    kind: 'sales',
    scope: 'tenant',
    scope_id: '',
    job_role_id: '',
    rate: '',
    currency: props.currency,
    valid_from: props.today,
});
const endForm = useForm({ valid_to: props.today });
const fxOpen = ref(false);
const roleOpen = ref(false);
const role = useForm({ name: '' });
const roleErrors = computed(
    () => role.errors as Record<string, string | undefined>,
);
const assignOpen = ref(false);
const assign = useForm({
    user_id: '',
    job_role_id: '',
    valid_from: props.today,
});
const assignErrors = computed(
    () => assign.errors as Record<string, string | undefined>,
);
const inProjectOpen = ref(false);
const inProject = useForm({ project_id: '', user_id: '', job_role_id: '' });
const inProjectErrors = computed(
    () => inProject.errors as Record<string, string | undefined>,
);
const fx = useForm({
    from_currency: 'USD',
    to_currency: props.currency,
    rate: '',
    rate_date: props.today,
});
// "1.173" is 1173 in some formats: a rate that large is asked about once, as it was read.
const askedRate = ref('');

function saveExchange(): void {
    if (Number(fx.rate) >= 1000 && askedRate.value !== fx.rate) {
        askedRate.value = fx.rate;

        return;
    }

    fx.post(RateController.exchange.url(), {
        preserveScroll: true,
        onSuccess: () => (fxOpen.value = false),
    });
}

const fxErrors = computed(
    () => fx.errors as Record<string, string | undefined>,
);
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
const endErrors = computed(
    () => endForm.errors as Record<string, string | undefined>,
);

function create(): void {
    form.reset();
    form.clearErrors();
    open.value = true;
}

onMounted(() => {
    if (props.person) {
        create();
        form.scope = 'user';
        form.scope_id = props.person;
    } else if (props.prefill) {
        create();
        form.scope = props.prefill.scope;
        form.scope_id = props.prefill.scope_id;
    }
});

/** Levels on which a rate can hold for one job role only (S-1719). */
const withRole = ['project', 'company', 'contract'];

function submit(): void {
    form.transform((d) => ({
        ...d,
        scope_id: d.scope_id || null,
        job_role_id: withRole.includes(d.scope) ? d.job_role_id || null : null,
    })).post(RateController.store.url(), {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    });
}

const endingRole = ref<Assignment | null>(null);
const endRoleOpen = ref(false);
const endRoleForm = useForm({ valid_to: props.today });
const endRoleErrors = computed(
    () => endRoleForm.errors as Record<string, string | undefined>,
);

/** A job role ends on a day (BL-038); a later end can be brought forward. */
const endable = (a: Assignment) => !a.valid_to || a.valid_to >= props.today;

function askEndRole(assignment: Assignment): void {
    endingRole.value = assignment;
    endRoleForm.clearErrors();
    endRoleForm.valid_to = props.today;
    endRoleOpen.value = true;
}

function endRole(): void {
    if (endingRole.value) {
        endRoleForm.post(RateController.endRole.url(endingRole.value.id), {
            preserveScroll: true,
            onSuccess: () => (endRoleOpen.value = false),
        });
    }
}

function end(): void {
    if (ending.value) {
        endForm.post(RateController.end.url(ending.value.id), {
            preserveScroll: true,
            onSuccess: () => (endOpen.value = false),
        });
    }
}
</script>

<template>
    <Head :title="$t('rates:title')" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                class="min-w-0 flex-1 basis-96"
                :title="$t('rates:title')"
                about="rate"
                :description="$t('rates:description')"
            />
            <div v-if="rules.length > 0" class="flex flex-wrap gap-2">
                <Button data-test="new-rate" @click="create"
                    ><Plus class="size-4" />{{ $t('rates:new') }}</Button
                >
            </div>
        </div>
        <RateTabs current="rates" />
        <p
            v-if="kinds.includes('cost')"
            class="max-w-prose text-sm text-muted-foreground"
            data-test="cost-person"
        >
            {{ $t('rates:cost_person') }}
        </p>
        <EmptyState
            v-if="rules.length === 0"
            :icon="Coins"
            :title="$t('rates:empty')"
            :description="$t('core:what.rate.is')"
        >
            <Button data-test="new-rate" @click="create"
                ><Plus class="size-4" />{{ $t('rates:new') }}</Button
            >
        </EmptyState>
        <div v-else class="relative overflow-x-auto rounded-lg border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            v-for="c in [
                                'scope',
                                'name',
                                'rate',
                                'valid_from',
                                'valid_to',
                            ]"
                            :key="c"
                            scope="col"
                            class="px-4 py-2 text-start font-medium"
                        >
                            {{ $t(`rates:field.${c}`) }}
                        </th>
                        <th scope="col">
                            <span class="sr-only">{{ $t('rates:end') }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="r in rules" :key="r.id" class="border-t">
                        <td class="px-4 py-2">
                            {{
                                kinds.length > 1
                                    ? `${$t(`rates:kind.${r.kind}`)}: `
                                    : ''
                            }}{{ $t(`rates:scope.${r.scope}`) }}
                        </td>
                        <td class="px-4 py-2">
                            <bdi>{{ r.name }}</bdi>
                        </td>
                        <td class="px-4 py-2 tabular-nums">
                            <bdi
                                >{{ formatDecimal(r.rate, 2) }}
                                {{ r.currency }}</bdi
                            >
                        </td>
                        <td class="px-4 py-2">
                            <bdi>{{ formatDay(r.valid_from) }}</bdi>
                        </td>
                        <td class="px-4 py-2">
                            <bdi>{{
                                r.valid_to
                                    ? formatDay(r.valid_to)
                                    : $t('rates:open')
                            }}</bdi>
                        </td>
                        <td class="px-4 py-2 text-end">
                            <Button
                                v-if="!r.valid_to"
                                size="sm"
                                variant="ghost"
                                @click="((ending = r), (endOpen = true))"
                                >{{ $t('rates:end') }}</Button
                            >
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
    <div class="space-y-3 px-4 pb-6">
        <div class="flex items-center justify-between gap-4">
            <h2 class="text-lg font-semibold">
                {{ $t('rates:exchange.title') }}
            </h2>
            <Button size="sm" variant="secondary" @click="fxOpen = true">{{
                $t('rates:exchange.new')
            }}</Button>
        </div>
        <p class="text-sm text-muted-foreground">
            <bdi>{{ $t('rates:exchange.fixed') }}</bdi>
        </p>
        <ul class="text-sm">
            <li v-for="e in exchange" :key="e.id">
                <bdi>{{
                    `${formatDay(e.date)}: 1 ${e.from} = ${showDecimal(e.rate)} ${e.to}`
                }}</bdi>
            </li>
        </ul>
    </div>
    <section class="space-y-2 px-4 pb-6" data-test="assignments">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-lg font-semibold">{{ $t('rates:role.title') }}</h2>
            <div class="flex flex-wrap gap-2">
                <!-- Renaming, retiring and deleting are on the page of the roles (S-1746). -->
                <Button size="sm" variant="ghost" class="min-h-10" as-child
                    ><Link
                        :href="WorkRoleController.index()"
                        data-test="all-roles"
                        >{{ $t('rates:roles.all') }}</Link
                    ></Button
                >
                <Button
                    size="sm"
                    variant="secondary"
                    @click="roleOpen = true"
                    >{{ $t('rates:role.new') }}</Button
                >
                <Button
                    size="sm"
                    variant="secondary"
                    :disabled="choices.job_role.length === 0"
                    @click="assignOpen = true"
                    >{{ $t('rates:role.assign') }}</Button
                >
            </div>
        </div>
        <p
            v-if="choices.job_role.length === 0"
            class="text-sm text-muted-foreground"
            data-test="role-needed"
        >
            {{ $t('rates:role.needed') }}
        </p>
        <p v-if="!assignments?.length" class="text-sm text-muted-foreground">
            {{ $t('rates:role.empty') }}
        </p>
        <div v-else class="relative overflow-x-auto rounded-lg border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            v-for="c in [
                                'scope.user',
                                'scope.job_role',
                                'field.valid_from',
                                'field.valid_to',
                            ]"
                            :key="c"
                            scope="col"
                            class="px-4 py-2 text-start font-medium"
                        >
                            {{ $t(`rates:${c}`) }}
                        </th>
                        <th scope="col">
                            <span class="sr-only">{{
                                $t('rates:role.end')
                            }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="a in assignments" :key="a.id" class="border-t">
                        <td class="px-4 py-2">
                            <bdi>{{ a.user }}</bdi>
                        </td>
                        <td class="px-4 py-2">
                            <bdi>{{ a.role }}</bdi>
                        </td>
                        <td class="px-4 py-2">
                            <bdi>{{ formatDay(a.valid_from) }}</bdi>
                        </td>
                        <td class="px-4 py-2">
                            <bdi>{{
                                a.valid_to
                                    ? formatDay(a.valid_to)
                                    : $t('rates:open')
                            }}</bdi>
                        </td>
                        <td class="px-4 py-2 text-end">
                            <Button
                                v-if="endable(a)"
                                size="sm"
                                variant="ghost"
                                :data-test="`end-role-${a.id}`"
                                @click="askEndRole(a)"
                                >{{ $t('rates:end') }}</Button
                            >
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>
    <section class="space-y-2 px-4 pb-6" data-test="project-roles">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-lg font-semibold">
                {{ $t('rates:role.in_projects') }}
            </h2>
            <Button
                size="sm"
                variant="secondary"
                :disabled="choices.job_role.length === 0"
                data-test="new-project-role"
                @click="inProjectOpen = true"
                >{{ $t('rates:role.add_in_project') }}</Button
            >
        </div>
        <p class="text-sm text-muted-foreground">
            {{ $t('rates:role.in_projects_hint') }}
        </p>
        <p
            v-if="choices.job_role.length === 0"
            class="text-sm text-muted-foreground"
            data-test="role-needed-project"
        >
            {{ $t('rates:role.needed') }}
        </p>
        <div
            v-if="projectRoles?.length"
            class="relative overflow-x-auto rounded-lg border"
        >
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            v-for="c in [
                                'scope.project',
                                'scope.user',
                                'scope.job_role',
                            ]"
                            :key="c"
                            scope="col"
                            class="px-4 py-2 text-start font-medium"
                        >
                            {{ $t(`rates:${c}`) }}
                        </th>
                        <th scope="col">
                            <span class="sr-only">{{
                                $t('rates:role.remove')
                            }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="a in projectRoles" :key="a.id" class="border-t">
                        <td class="px-4 py-2">
                            <bdi>{{ a.project }}</bdi>
                        </td>
                        <td class="px-4 py-2">
                            <bdi>{{ a.user }}</bdi>
                        </td>
                        <td class="px-4 py-2">
                            <bdi>{{ a.role }}</bdi>
                            <span
                                v-if="!a.priced"
                                class="block text-xs text-muted-foreground"
                                >{{ $t('rates:role.unpriced') }}</span
                            >
                        </td>
                        <td class="px-4 py-2 text-end">
                            <Button
                                size="sm"
                                variant="ghost"
                                :aria-label="
                                    $t('rates:role.remove_named', {
                                        role: a.role,
                                        user: a.user,
                                    })
                                "
                                @click="
                                    router.delete(
                                        RateController.removeProjectRole.url(
                                            a.id,
                                        ),
                                        { preserveScroll: true },
                                    )
                                "
                                >{{ $t('rates:role.remove') }}</Button
                            >
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>
    <FormDialog
        v-model:open="inProjectOpen"
        :title="$t('rates:role.add_in_project')"
        :save="$t('rates:save')"
        :processing="inProject.processing"
        @submit="
            inProject.post(RateController.projectRole.url(), {
                preserveScroll: true,
                onSuccess: () => (inProjectOpen = false),
            })
        "
    >
        <SelectField
            v-model="inProject.project_id"
            name="project_id"
            :label="$t('rates:scope.project')"
            :errors="inProjectErrors"
            :options="[{ value: '', text: '' }, ...choices.project]"
        />
        <SelectField
            v-model="inProject.user_id"
            name="user_id"
            :label="$t('rates:scope.user')"
            :errors="inProjectErrors"
            :options="[{ value: '', text: '' }, ...choices.user]"
        />
        <SelectField
            v-model="inProject.job_role_id"
            name="job_role_id"
            :label="$t('rates:scope.job_role')"
            :errors="inProjectErrors"
            :options="[{ value: '', text: '' }, ...choices.job_role]"
        />
    </FormDialog>
    <FormDialog
        v-model:open="endRoleOpen"
        :title="$t('rates:role.end')"
        :save="$t('rates:end')"
        :processing="endRoleForm.processing"
        @submit="endRole"
    >
        <TextField
            v-model="endRoleForm.valid_to"
            name="valid_to"
            type="date"
            :label="$t('rates:field.valid_to')"
            :errors="endRoleErrors"
            required
        />
    </FormDialog>
    <FormDialog
        v-model:open="roleOpen"
        :title="$t('rates:role.new')"
        :save="$t('rates:save')"
        :processing="role.processing"
        @submit="
            role.post(RateController.jobRole.url(), {
                preserveScroll: true,
                onSuccess: () => ((roleOpen = false), role.reset()),
            })
        "
    >
        <TextField
            v-model="role.name"
            name="name"
            :label="$t('rates:field.name')"
            :errors="roleErrors"
            required
        />
    </FormDialog>
    <FormDialog
        v-model:open="assignOpen"
        :title="$t('rates:role.assign')"
        :save="$t('rates:save')"
        :processing="assign.processing"
        @submit="
            assign.post(RateController.assign.url(), {
                preserveScroll: true,
                onSuccess: () => (assignOpen = false),
            })
        "
    >
        <SelectField
            v-model="assign.user_id"
            name="user_id"
            :label="$t('rates:scope.user')"
            :errors="assignErrors"
            :options="[{ value: '', text: '' }, ...choices.user]"
        />
        <SelectField
            v-model="assign.job_role_id"
            name="job_role_id"
            :label="$t('rates:scope.job_role')"
            :errors="assignErrors"
            :options="[{ value: '', text: '' }, ...choices.job_role]"
        />
        <TextField
            v-model="assign.valid_from"
            name="valid_from"
            type="date"
            :label="$t('rates:field.valid_from')"
            :errors="assignErrors"
            required
        />
    </FormDialog>
    <FormDialog
        v-model:open="fxOpen"
        :title="$t('rates:exchange.new')"
        :save="$t('rates:save')"
        :processing="fx.processing"
        @submit="saveExchange"
    >
        <CurrencyField
            v-model="fx.from_currency"
            name="from_currency"
            :label="$t('rates:exchange.from')"
            :errors="fxErrors"
        />
        <CurrencyField
            v-model="fx.to_currency"
            name="to_currency"
            :label="$t('rates:exchange.to')"
            :errors="fxErrors"
        />
        <TextField
            v-model="fx.rate"
            name="rate"
            inputmode="decimal"
            :label="$t('rates:exchange.rate')"
            :errors="fxErrors"
            required
        />
        <TextField
            v-model="fx.rate_date"
            name="rate_date"
            type="date"
            :label="$t('rates:exchange.date')"
            :errors="fxErrors"
            required
        />
        <p
            v-if="askedRate !== '' && askedRate === fx.rate"
            role="alert"
            class="text-sm text-destructive"
            data-test="large-rate"
        >
            {{
                $t('rates:exchange.large', {
                    from: fx.from_currency,
                    to: fx.to_currency,
                    rate: showDecimal(fx.rate),
                })
            }}
        </p>
    </FormDialog>

    <FormDialog
        v-model:open="open"
        :title="$t('rates:new')"
        :save="$t('rates:save')"
        :processing="form.processing"
        @submit="submit"
    >
        <SelectField
            v-if="kinds.length > 1"
            v-model="form.kind"
            name="kind"
            :label="$t('rates:field.kind')"
            :errors="errors"
            :options="
                kinds.map((value) => ({
                    value,
                    text: t(`rates:kind.${value}`),
                }))
            "
        />
        <SelectField
            v-model="form.scope"
            name="scope"
            :label="$t('rates:field.scope')"
            :errors="errors"
            :options="
                scopes.map((value) => ({
                    value,
                    text: t(`rates:scope.${value}`),
                }))
            "
            @update:model-value="form.scope_id = ''"
        />
        <SelectField
            v-if="form.scope !== 'tenant'"
            v-model="form.scope_id"
            name="scope_id"
            :label="$t('rates:field.name')"
            :errors="errors"
            :options="[{ value: '', text: '' }, ...choices[form.scope]]"
        />
        <SelectField
            v-if="withRole.includes(form.scope)"
            v-model="form.job_role_id"
            name="job_role_id"
            :label="$t('rates:field.only_role')"
            :errors="errors"
            :options="[
                { value: '', text: $t('rates:field.everybody') },
                ...choices.job_role,
            ]"
        />
        <p
            v-if="
                ['company', 'project', 'contract'].includes(form.scope) &&
                !form.job_role_id
            "
            class="text-sm text-muted-foreground sm:col-span-2"
            data-test="everybody-wins"
        >
            {{ $t('rates:hint.everybody') }}
        </p>
        <p
            v-if="form.scope === 'contract'"
            class="text-sm text-muted-foreground sm:col-span-2"
            data-test="agreed-stays"
        >
            {{ $t('rates:hint.contract') }}
        </p>
        <TextField
            v-model="form.rate"
            name="rate"
            inputmode="decimal"
            :label="$t('rates:field.rate')"
            :errors="errors"
            required
        />
        <CurrencyField
            v-model="form.currency"
            name="currency"
            :label="$t('rates:field.currency')"
            :errors="errors"
        />
        <TextField
            v-model="form.valid_from"
            name="valid_from"
            type="date"
            :label="$t('rates:field.valid_from')"
            :errors="errors"
            required
        />
    </FormDialog>
    <FormDialog
        v-model:open="endOpen"
        :title="$t('rates:end_title')"
        :save="$t('rates:end')"
        :processing="endForm.processing"
        @submit="end"
    >
        <TextField
            v-model="endForm.valid_to"
            name="valid_to"
            type="date"
            :label="$t('rates:field.valid_to')"
            :errors="endErrors"
            required
        />
    </FormDialog>
</template>
