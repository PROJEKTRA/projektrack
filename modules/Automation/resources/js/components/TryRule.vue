<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Check, X } from '@lucide/vue';
import { computed, reactive, ref, watch } from 'vue';
import RuleController from '@/actions/Modules/Automation/Http/RuleController';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { requestJson } from '@/lib/requestJson';
import type { Condition, Entry, Step, Trigger, Values } from '../types';
import RunLog from './RunLog.vue';

/** What a rule would do: with what happened, with values that are typed in, and how often in 30 days (S-2015). */
const props = defineProps<{
    trigger: Trigger;
    form: {
        name: string;
        project_id: string;
        on: Values;
        conditions: Condition[];
        steps: Step[];
    } & Record<string, unknown>;
}>();

type Trial = {
    item: string | null;
    holds: boolean;
    today: boolean;
    conditions: {
        field: string;
        asked: string;
        value: string;
        holds: boolean;
    }[];
    log: Entry[];
};
type Heard = {
    id: string;
    at: string;
    item: string | null;
    person: string | null;
    told: string[];
};
type Count = {
    ran: number;
    mails: number;
    contacts: number;
    looked_at: number;
    since: string | null;
    too_often: boolean;
};

const item = ref('');
const busy = ref(false);
const trial = ref<Trial | null>(null);
const events = ref<Heard[] | null>(null);
const count = ref<Count | null>(null);
const wrong = ref<string>();
const facts = reactive<Record<string, string>>({});
const values = reactive<Record<string, string>>({});
const data = reactive<Record<string, { value: string; currency: string }>>({});

// What one trigger told means nothing for another.
watch(
    () => [props.trigger.key, props.form.project_id],
    () => {
        trial.value = events.value = count.value = null;
        wrong.value = undefined;
        [facts, values, data].forEach((of) =>
            Object.keys(of).forEach((key) => delete of[key]),
        );
    },
);

/** Only what this rule asks for or writes has to be typed. */
const asked = computed(() =>
    props.trigger.settings.filter(
        (s) => s.options && Boolean(props.form.on[s.key]) && !isClock.value,
    ),
);
const isClock = computed(() =>
    props.trigger.settings.some((s) => s.key === 'every'),
);
const words = computed(() => {
    const steps = JSON.stringify(props.form.steps);

    return props.trigger.words.filter(
        (w) =>
            props.trigger.values.includes(w.value) && steps.includes(w.value),
    );
});
const fields = computed(() =>
    props.trigger.fields.filter((f) =>
        props.form.conditions.some((c) => c.field === f.key),
    ),
);
const needed = computed(
    () => asked.value.length + words.value.length + fields.value.length > 0,
);
/** The first condition that does not hold is what stops the rule. */
const stopper = computed(
    () => trial.value?.conditions.findIndex((c) => !c.holds) ?? -1,
);

function given() {
    return {
        facts,
        values,
        data: fields.value
            .filter((f) => (data[f.key]?.value ?? '') !== '')
            .map((f) => ({
                field: f.key,
                value:
                    f.kind === 'choices'
                        ? [data[f.key].value]
                        : data[f.key].value,
                ...(f.kind === 'money'
                    ? {
                          currency:
                              data[f.key].currency ||
                              (f.options?.[0]?.value ?? ''),
                      }
                    : {}),
            })),
    };
}

function type(key: string, change: { value?: string; currency?: string }) {
    data[key] = { ...(data[key] ?? { value: '', currency: '' }), ...change };
}

async function ask<T>(
    method: 'GET' | 'POST',
    url: string,
    body?: Record<string, unknown>,
): Promise<T | null> {
    busy.value = true;
    wrong.value = undefined;
    const result = await requestJson<T>(method, url, body);
    busy.value = false;

    if (result.ok) {
        return result.data;
    }

    wrong.value = result.message ?? t('automation:run.error');

    return null;
}

async function tryOn(what: Record<string, unknown>): Promise<void> {
    trial.value = null;
    trial.value = await ask<Trial>('POST', RuleController.try.url(), {
        ...props.form,
        ...what,
    });
}

async function look(): Promise<void> {
    events.value =
        (
            await ask<{ data: Heard[] }>(
                'GET',
                RuleController.events.url({
                    query: {
                        trigger: props.trigger.key,
                        project_id: props.form.project_id,
                    },
                }),
            )
        )?.data ?? null;
}

async function often(): Promise<void> {
    count.value = await ask<Count>('POST', RuleController.count.url(), {
        ...props.form,
    });
}
</script>

<template>
    <section class="space-y-4 rounded-lg border p-4" aria-labelledby="try">
        <div>
            <h2 id="try" class="text-lg font-medium">
                {{ $t('automation:try') }}
            </h2>
            <p class="text-sm text-muted-foreground">
                {{ $t('automation:try_hint') }}
            </p>
        </div>

        <div class="flex flex-wrap gap-2">
            <Button
                type="button"
                variant="outline"
                :disabled="busy"
                data-test="try-events"
                @click="look"
                >{{ $t('automation:try_events') }}</Button
            >
            <Button
                type="button"
                variant="outline"
                :disabled="busy"
                data-test="try-count"
                @click="often"
                >{{ $t('automation:try_days') }}</Button
            >
        </div>
        <p v-if="count" class="text-sm" role="status" data-test="try-counted">
            {{
                count.looked_at === 0
                    ? $t('automation:try_none')
                    : $t('automation:try_count', {
                          ran: count.ran,
                          mails: count.mails,
                          contacts: count.contacts,
                          events: count.looked_at,
                          since: formatDateTime(count.since ?? ''),
                      })
            }}
            <strong v-if="count.too_often" class="block text-destructive">{{
                $t('automation:try_limit')
            }}</strong>
        </p>
        <p v-if="events?.length === 0" class="text-sm" role="status">
            {{ $t('automation:try_none') }}
        </p>
        <ul
            v-else-if="events"
            class="max-h-72 divide-y overflow-y-auto rounded-lg border"
        >
            <li
                v-for="e in events"
                :key="e.id"
                class="flex flex-wrap items-center justify-between gap-2 p-3 text-sm"
            >
                <span class="min-w-0">
                    <bdi class="tabular-nums">{{ formatDateTime(e.at) }}</bdi>
                    <bdi v-if="e.item" class="block font-medium">{{
                        e.item
                    }}</bdi>
                    <bdi class="block text-muted-foreground">{{
                        [...e.told, e.person].filter(Boolean).join(' · ')
                    }}</bdi>
                </span>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    :disabled="busy"
                    :aria-label="
                        $t('automation:try_this', {
                            what: `${formatDateTime(e.at)} ${e.item ?? ''}`,
                        })
                    "
                    data-test="try-event"
                    @click="tryOn({ event: e.id })"
                    >{{ $t('automation:try_now') }}</Button
                >
            </li>
        </ul>

        <form
            class="space-y-3"
            @submit.prevent="tryOn({ item, given: given() })"
        >
            <p v-if="needed" class="text-sm text-muted-foreground">
                {{ $t('automation:try_typed') }}
            </p>
            <div class="grid items-end gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <TextField
                    v-if="trigger.items"
                    v-model="item"
                    name="item"
                    :label="$t('automation:item')"
                    :errors="{}"
                    :maxlength="40"
                    required
                />
                <SelectField
                    v-for="s in asked"
                    :key="s.key"
                    :model-value="facts[s.key] ?? ''"
                    :name="`facts.${s.key}`"
                    :label="$t(s.label)"
                    :options="[
                        { value: '', text: $t('automation:unknown') },
                        ...(s.options ?? []),
                    ]"
                    :errors="{}"
                    @update:model-value="facts[s.key] = $event"
                />
                <template v-for="f in fields" :key="f.key">
                    <SelectField
                        v-if="f.kind === 'choices'"
                        :model-value="data[f.key]?.value ?? ''"
                        :name="`data.${f.key}`"
                        :label="$t(f.label)"
                        :options="[
                            { value: '', text: $t('automation:unknown') },
                            ...(f.options ?? []),
                        ]"
                        :errors="{}"
                        @update:model-value="type(f.key, { value: $event })"
                    />
                    <TextField
                        v-else
                        :model-value="data[f.key]?.value ?? ''"
                        :name="`data.${f.key}`"
                        :label="$t(f.label)"
                        :errors="{}"
                        inputmode="decimal"
                        :maxlength="12"
                        @update:model-value="
                            type(f.key, { value: String($event ?? '') })
                        "
                    />
                    <SelectField
                        v-if="f.kind === 'money'"
                        :model-value="
                            data[f.key]?.currency || f.options?.[0]?.value || ''
                        "
                        :name="`data.${f.key}.currency`"
                        :label="$t('automation:condition_currency')"
                        :options="f.options ?? []"
                        :errors="{}"
                        @update:model-value="type(f.key, { currency: $event })"
                    />
                </template>
                <TextField
                    v-for="w in words"
                    :key="w.value"
                    :model-value="values[w.value] ?? ''"
                    :name="`values.${w.value}`"
                    :label="w.text"
                    :errors="{}"
                    :maxlength="300"
                    @update:model-value="values[w.value] = String($event ?? '')"
                />
            </div>
            <Button
                type="submit"
                variant="outline"
                :disabled="busy"
                data-test="try-rule"
                >{{ $t('automation:try_now') }}</Button
            >
        </form>

        <div aria-live="polite" class="space-y-3">
            <InputError :message="wrong" />
            <template v-if="trial">
                <p class="text-sm font-medium">
                    <bdi v-if="trial.item">{{ trial.item }}: </bdi>
                    {{
                        trial.holds
                            ? $t('automation:try_runs')
                            : $t('automation:try_not')
                    }}
                </p>
                <p v-if="trial.today" class="text-sm text-muted-foreground">
                    {{ $t('automation:try_today') }}
                </p>
                <ul
                    v-if="trial.conditions.length > 0"
                    class="space-y-1 text-sm"
                >
                    <li
                        v-for="(c, i) in trial.conditions"
                        :key="i"
                        class="flex items-start gap-2"
                        :class="{
                            'font-medium text-destructive': i === stopper,
                        }"
                        data-test="tried-condition"
                    >
                        <component
                            :is="c.holds ? Check : X"
                            class="mt-0.5 size-4 shrink-0"
                            aria-hidden="true"
                        />
                        <span
                            ><bdi>{{
                                c.value === ''
                                    ? `${c.field}: ${c.asked}`
                                    : $t('automation:try_condition', {
                                          field: c.field,
                                          value: c.value,
                                          asked: c.asked,
                                      })
                            }}</bdi
                            >{{ ' '
                            }}{{
                                c.holds
                                    ? $t('automation:try_holds')
                                    : $t('automation:try_fails')
                            }}</span
                        >
                    </li>
                </ul>
                <RunLog
                    v-if="trial.log.length > 0"
                    :log="trial.log"
                    :class="{ 'opacity-60': !trial.holds }"
                />
            </template>
        </div>
    </section>
</template>
