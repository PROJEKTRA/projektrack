<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import RuleController from '@/actions/Modules/Automation/Http/RuleController';
import ConnectionController from '@/actions/Modules/AutomationPro/Http/ConnectionController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';

type Connection = {
    id: string;
    name: string;
    direction: 'in' | 'out';
    url: string | null;
    used_at: string | null;
};

defineProps<{ connections: Connection[] }>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('automation:title'), href: RuleController.index() },
            {
                title: t('automation_pro:connections.title'),
                href: ConnectionController.index(),
            },
        ],
    }),
});

const page = usePage();
const secret = computed(
    () =>
        (
            page.flash as {
                secret?: { id: string; text: string };
            }
        ).secret,
);
const form = useForm({ name: '', direction: 'out', url: '' });

function add(): void {
    form.post(ConnectionController.store.url(), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
}

function remove(connection: Connection): void {
    if (
        window.confirm(
            t('automation_pro:connections.confirm', { name: connection.name }),
        )
    ) {
        router.delete(ConnectionController.destroy.url(connection.id), {
            preserveScroll: true,
        });
    }
}
</script>

<template>
    <Head :title="$t('automation_pro:connections.title')" />

    <div class="max-w-3xl space-y-6 px-4 py-6">
        <Heading
            :title="$t('automation_pro:connections.title')"
            :description="$t('automation_pro:connections.description')"
        />

        <div
            v-if="secret"
            class="space-y-2 rounded-lg border border-primary p-4"
            role="status"
            data-test="secret"
        >
            <p class="text-sm font-medium">
                {{ $t('automation_pro:connections.once') }}
            </p>
            <p class="break-all">
                <code dir="ltr">{{ secret.text }}</code>
            </p>
        </div>

        <form
            class="pt-form grid gap-4 rounded-lg border p-4 sm:grid-cols-2"
            @submit.prevent="add"
        >
            <TextField
                v-model="form.name"
                name="name"
                :label="$t('automation_pro:connections.name')"
                :errors="form.errors"
                :maxlength="120"
                required
            />
            <SelectField
                v-model="form.direction"
                name="direction"
                :label="$t('automation_pro:connections.direction')"
                :errors="form.errors"
                :options="[
                    { value: 'out', text: $t('automation_pro:direction.out') },
                    { value: 'in', text: $t('automation_pro:direction.in') },
                ]"
            />
            <TextField
                v-if="form.direction === 'out'"
                v-model="form.url"
                class="sm:col-span-2"
                name="url"
                type="url"
                dir="ltr"
                :label="$t('automation_pro:connections.url')"
                :errors="form.errors"
                :maxlength="500"
                required
            />
            <p class="text-sm text-muted-foreground sm:col-span-2">
                {{ $t(`automation_pro:direction.${form.direction}_hint`) }}
            </p>
            <div class="sm:col-span-2">
                <Button
                    type="submit"
                    :disabled="form.processing"
                    data-test="add-connection"
                    >{{ $t('automation_pro:connections.add') }}</Button
                >
            </div>
        </form>

        <EmptyState
            v-if="connections.length === 0"
            :title="$t('automation_pro:connections.empty')"
            :description="$t('automation_pro:connections.empty_hint')"
        />
        <ul v-else class="divide-y rounded-lg border">
            <li
                v-for="c in connections"
                :key="c.id"
                class="flex flex-wrap items-center justify-between gap-3 p-4"
            >
                <div class="min-w-0 space-y-1">
                    <p class="flex flex-wrap items-center gap-2">
                        <bdi class="font-medium">{{ c.name }}</bdi>
                        <Badge variant="secondary">{{
                            $t(`automation_pro:direction.${c.direction}`)
                        }}</Badge>
                    </p>
                    <p
                        v-if="c.url"
                        class="text-sm break-all text-muted-foreground"
                    >
                        <bdi dir="ltr">{{ c.url }}</bdi>
                    </p>
                    <p v-if="c.used_at" class="text-sm text-muted-foreground">
                        {{
                            $t('automation_pro:connections.used', {
                                time: formatDateTime(c.used_at),
                            })
                        }}
                    </p>
                </div>
                <Button variant="ghost" @click="remove(c)">{{
                    $t('automation_pro:connections.delete')
                }}</Button>
            </li>
        </ul>
    </div>
</template>
