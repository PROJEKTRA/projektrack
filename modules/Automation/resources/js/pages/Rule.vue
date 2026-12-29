<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import RuleController from '@/actions/Modules/Automation/Http/RuleController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { requestJson } from '@/lib/requestJson';
import ConditionList from '../components/ConditionList.vue';
import QueryField from '../components/QueryField.vue';
import RunLog from '../components/RunLog.vue';
import SettingFields from '../components/SettingFields.vue';
import StepList from '../components/StepList.vue';
import { blank } from '../types';
import type {
    Choices,
    Condition,
    Entry,
    Rule,
    Run,
    Step,
    Values,
} from '../types';

const props = defineProps<{
    rule: Rule | null;
    runs: Run[] | null;
    projects: { id: string; name: string }[];
    everywhere: boolean;
    choices: Choices;
    canManage: boolean;
    /** Rules to start from, on the page of a new one. */
    templates?: {
        name: string;
        hint: string;
        content: Pick<Rule, 'trigger' | 'on' | 'query' | 'steps'>;
    }[];
}>();

/** Saving without the conditions a person may not know would lose them. */
const canChange = computed(() => props.canManage && !props.rule?.hidden);

defineOptions({
    layout: (page: { rule: Rule | null }) => ({
        breadcrumbs: [
            { title: t('automation:title'), href: RuleController.index() },
            {
                title: page.rule?.name ?? t('automation:new'),
                href: page.rule
                    ? RuleController.show(page.rule.id)
                    : RuleController.create(),
            },
        ],
    }),
});

const offered = ref<Choices>(props.choices);
const form = reactive({
    name: props.rule?.name ?? '',
    project_id:
        props.rule?.project_id ??
        (props.everywhere ? '' : (props.projects[0]?.id ?? '')),
    trigger: props.rule?.trigger ?? '',
    on: { ...props.rule?.on } as Values,
    query: props.rule?.query ?? '',
    conditions: JSON.parse(
        JSON.stringify(props.rule?.conditions ?? []),
    ) as Condition[],
    steps: JSON.parse(JSON.stringify(props.rule?.steps ?? [])) as Step[],
});
const errors = ref<Record<string, string | undefined>>({
    ...props.rule?.wrong,
});
const saving = ref(false);
const trigger = computed(() =>
    offered.value.triggers.find((x) => x.key === form.trigger),
);

// Each project has its own people; what somebody may do can differ too.
watch(
    () => form.project_id,
    async (project) => {
        const response = await fetch(
            RuleController.choices.url({ query: { project_id: project } }),
            { headers: { Accept: 'application/json' } },
        );

        if (response.ok) {
            offered.value = (await response.json()) as Choices;
        }
    },
);

function start(key: string): void {
    const before = trigger.value?.items;
    form.trigger = key;
    form.on = blank(trigger.value?.settings ?? []);
    form.conditions = form.conditions.filter((c) =>
        trigger.value?.fields.some((f) => f.key === c.field),
    );

    // Steps on an item need one.
    if (trigger.value?.items !== before) {
        form.query = '';
        form.steps = form.steps.filter((s) =>
            offered.value.actions.some(
                (a) =>
                    a.key === s.do &&
                    (a.items === null || a.items === trigger.value?.items),
            ),
        );
    }
}

function take(template: NonNullable<typeof props.templates>[number]): void {
    // Copied, so that a second look at the template finds it as it was.
    const content = JSON.parse(
        JSON.stringify(template.content),
    ) as typeof template.content;
    form.name = t(template.name);
    form.trigger = content.trigger;
    // Nothing chosen arrives as a list.
    form.on = {
        ...blank(trigger.value?.settings ?? []),
        ...(Array.isArray(content.on) ? {} : content.on),
    };
    form.query = content.query;
    form.conditions = [];
    form.steps = content.steps;
}

function save(): void {
    // Settings are whatever the modules ask for, so the payload has no type of its own.
    const data = {
        ...form,
        ...(props.rule ? { version: props.rule.version } : {}),
    } as never;
    const visit = {
        preserveScroll: true,
        onStart: () => (saving.value = true),
        onFinish: () => (saving.value = false),
        onSuccess: () => (errors.value = {}),
        onError: (e: Record<string, string>) => (errors.value = e),
    };

    if (props.rule) {
        router.put(RuleController.update.url(props.rule.id), data, visit);
    } else {
        router.post(RuleController.store.url(), data, visit);
    }
}

const stay = {
    preserveScroll: true,
    onError: (e: Record<string, string>) =>
        void toast.error(Object.values(e)[0] ?? ''),
};

function turn(enabled: boolean): void {
    if (props.rule) {
        router.put(RuleController.switch.url(props.rule.id), { enabled }, stay);
    }
}

function remove(): void {
    if (props.rule && window.confirm(t('automation:confirm_delete'))) {
        router.delete(RuleController.destroy.url(props.rule.id), stay);
    }
}

const item = ref('');
const trying = ref(false);
const trial = ref<{
    item: string | null;
    holds: boolean;
    log: Entry[];
} | null>(null);
const wrong = ref<string>();

async function tryIt(): Promise<void> {
    trying.value = true;
    trial.value = null;
    wrong.value = undefined;
    const result = await requestJson<{
        item: string | null;
        holds: boolean;
        log: Entry[];
    }>('POST', RuleController.try.url(), { ...form, item: item.value });
    trying.value = false;

    if (result.ok) {
        trial.value = result.data;
    } else {
        wrong.value = result.message ?? t('automation:run.error');
    }
}
</script>

<template>
    <Head :title="rule?.name ?? $t('automation:new')" />

    <div class="max-w-4xl space-y-8 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="rule?.name ?? $t('automation:new')"
                :description="
                    rule
                        ? $t('automation:owner_hint', { name: rule.owner })
                        : $t('automation:new_hint')
                "
            />
            <div v-if="rule" class="flex flex-wrap items-center gap-2">
                <Badge v-if="rule.paused" variant="destructive">{{
                    $t('automation:state.paused')
                }}</Badge>
                <Badge v-else :variant="rule.enabled ? 'secondary' : 'outline'">
                    {{
                        rule.enabled
                            ? $t('automation:state.on')
                            : $t('automation:state.off')
                    }}
                </Badge>
                <template v-if="canManage">
                    <Button
                        variant="outline"
                        data-test="switch"
                        @click="turn(!rule.enabled || rule.paused !== null)"
                        >{{
                            rule.enabled && !rule.paused
                                ? $t('automation:turn_off')
                                : $t('automation:turn_on')
                        }}</Button
                    >
                    <Button variant="ghost" @click="remove">{{
                        $t('automation:delete')
                    }}</Button>
                </template>
            </div>
        </div>
        <p v-if="rule?.paused" class="text-sm text-destructive" role="status">
            {{ $t(`automation:run.${rule.paused}`) }}
        </p>

        <section
            v-if="templates && templates.length > 0"
            class="space-y-3"
            aria-labelledby="templates"
        >
            <h2 id="templates" class="text-lg font-medium">
                {{ $t('automation:templates') }}
            </h2>
            <ul class="grid gap-3 sm:grid-cols-2">
                <li v-for="x in templates" :key="x.name">
                    <button
                        type="button"
                        class="h-full w-full rounded-lg border p-3 text-start hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
                        data-test="template"
                        @click="take(x)"
                    >
                        <span class="block font-medium">{{ $t(x.name) }}</span>
                        <span class="block text-sm text-muted-foreground">{{
                            $t(x.hint)
                        }}</span>
                    </button>
                </li>
            </ul>
        </section>

        <p v-if="rule?.hidden" class="text-sm text-muted-foreground">
            {{ $t('automation:hidden_conditions') }}
        </p>

        <form class="space-y-8" @submit.prevent="save">
            <fieldset :disabled="!canChange" class="space-y-8">
                <div class="grid gap-4 sm:grid-cols-2">
                    <TextField
                        v-model="form.name"
                        name="name"
                        :label="$t('automation:name')"
                        :errors="errors"
                        :maxlength="120"
                        required
                    />
                    <SelectField
                        v-model="form.project_id"
                        name="project_id"
                        :label="$t('automation:scope')"
                        :errors="errors"
                        :options="[
                            ...(everywhere || (rule && !rule.project_id)
                                ? [
                                      {
                                          value: '',
                                          text: $t('automation:everywhere'),
                                      },
                                  ]
                                : []),
                            ...projects.map((p) => ({
                                value: p.id,
                                text: p.name,
                            })),
                        ]"
                    />
                </div>

                <section class="space-y-4" aria-labelledby="when">
                    <h2 id="when" class="text-lg font-medium">
                        {{ $t('automation:when') }}
                    </h2>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <SelectField
                            :model-value="form.trigger"
                            name="trigger"
                            :label="$t('automation:trigger')"
                            :errors="errors"
                            :options="[
                                ...(trigger
                                    ? []
                                    : [
                                          {
                                              value: form.trigger,
                                              text: form.trigger
                                                  ? $t('automation:gone')
                                                  : $t('automation:choose'),
                                          },
                                      ]),
                                ...offered.triggers.map((x) => ({
                                    value: x.key,
                                    text: $t(x.label),
                                })),
                            ]"
                            @update:model-value="start"
                        />
                        <SettingFields
                            v-if="trigger"
                            v-model="form.on"
                            :settings="trigger.settings"
                            path="on"
                            :errors="errors"
                            :trigger="trigger"
                            :actions="offered.actions"
                            :disabled="!canChange"
                        />
                    </div>
                </section>

                <section
                    v-if="trigger?.items"
                    class="space-y-4"
                    aria-labelledby="only"
                >
                    <h2 id="only" class="text-lg font-medium">
                        {{ $t('automation:only') }}
                    </h2>
                    <QueryField
                        v-model="form.query"
                        :items="trigger.items"
                        :label="$t('automation:query')"
                        :error="errors.query"
                    />
                </section>
                <section
                    v-else-if="
                        trigger &&
                        (trigger.fields.length > 0 ||
                            form.conditions.length > 0)
                    "
                    class="space-y-4"
                    aria-labelledby="only"
                >
                    <div>
                        <h2 id="only" class="text-lg font-medium">
                            {{ $t('automation:only') }}
                        </h2>
                        <p class="text-sm text-muted-foreground">
                            {{ $t('automation:conditions_hint') }}
                        </p>
                    </div>
                    <ConditionList
                        v-model="form.conditions"
                        :fields="trigger.fields"
                        :errors="errors"
                        :disabled="!canChange"
                    />
                </section>

                <section
                    v-if="trigger"
                    class="space-y-4"
                    aria-labelledby="then"
                >
                    <h2 id="then" class="text-lg font-medium">
                        {{ $t('automation:then') }}
                    </h2>
                    <StepList
                        v-model="form.steps"
                        path="steps"
                        :errors="errors"
                        :trigger="trigger"
                        :actions="offered.actions"
                        :disabled="!canChange"
                    />
                </section>
            </fieldset>
            <InputError :message="errors.version" />
            <Button
                v-if="canChange"
                type="submit"
                :disabled="saving"
                data-test="save-rule"
                >{{ $t('core:common.save') }}</Button
            >
        </form>

        <section
            v-if="canChange && trigger"
            class="space-y-4 rounded-lg border p-4"
            aria-labelledby="try"
        >
            <div>
                <h2 id="try" class="text-lg font-medium">
                    {{ $t('automation:try') }}
                </h2>
                <p class="text-sm text-muted-foreground">
                    {{ $t('automation:try_hint') }}
                    <template v-if="form.conditions.length > 0">{{
                        $t('automation:try_conditions')
                    }}</template>
                </p>
            </div>
            <form
                class="flex flex-wrap items-end gap-3"
                @submit.prevent="tryIt"
            >
                <TextField
                    v-if="trigger.items"
                    v-model="item"
                    name="item"
                    :label="$t('automation:item')"
                    :errors="{}"
                    :maxlength="40"
                    required
                />
                <Button
                    type="submit"
                    variant="outline"
                    :disabled="trying"
                    data-test="try-rule"
                    >{{ $t('automation:try_now') }}</Button
                >
            </form>
            <div aria-live="polite">
                <InputError :message="wrong" />
                <template v-if="trial">
                    <p v-if="!trial.holds" class="text-sm">
                        {{ $t('automation:try_not') }}
                    </p>
                    <RunLog v-else :log="trial.log" />
                </template>
            </div>
        </section>

        <section v-if="rule && runs" class="space-y-4" aria-labelledby="runs">
            <h2 id="runs" class="text-lg font-medium">
                {{ $t('automation:runs') }}
            </h2>
            <p v-if="runs.length === 0" class="text-sm text-muted-foreground">
                {{ $t('automation:no_runs') }}
            </p>
            <ul v-else class="divide-y rounded-lg border">
                <li v-for="r in runs" :key="r.id" class="space-y-2 p-4">
                    <p
                        class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm"
                    >
                        <Badge
                            :variant="
                                ['failed', 'stopped'].includes(r.status)
                                    ? 'destructive'
                                    : 'secondary'
                            "
                            >{{ $t(`automation:status.${r.status}`) }}</Badge
                        >
                        <span>{{ formatDateTime(r.at) }}</span>
                        <bdi v-if="r.item">{{ r.item }}</bdi>
                        <bdi v-if="r.person" class="text-muted-foreground">{{
                            r.person
                        }}</bdi>
                        <span
                            v-if="r.resume_at"
                            class="text-muted-foreground"
                            >{{
                                $t('automation:next', {
                                    time: formatDateTime(r.resume_at),
                                })
                            }}</span
                        >
                    </p>
                    <RunLog v-if="r.log.length > 0" :log="r.log" />
                </li>
            </ul>
        </section>
    </div>
</template>
