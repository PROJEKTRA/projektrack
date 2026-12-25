<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue';
import UserController from '@/actions/App/Http/Controllers/Admin/UserController';
import FileDrop from '@/components/FileDrop.vue';
import FormDialog from '@/components/FormDialog.vue';
import { t } from '@/i18n/strings';

/** What the server says about the list before anybody is invited (S-1801). */
interface Check {
    rows: number;
    new: number;
    known: number;
    failed: number;
    /** Places the plan lacks for the new people. */
    missing: number;
    items: {
        row: number;
        status: 'new' | 'known' | 'error';
        name: string;
        email: string;
        roles: string;
        messages: string[];
    }[];
}

const open = defineModel<boolean>('open', { required: true });
const form = useForm<{ file: File | null }>({ file: null });
const checked = ref<Check | null>(null);
const results = useTemplateRef<HTMLElement>('results');
const ready = computed(
    () => (checked.value?.new ?? 0) > 0 && checked.value?.missing === 0,
);

// Another file has not been checked yet.
watch(
    () => form.file,
    () => {
        checked.value = null;
        form.clearErrors();
    },
);
watch(open, (shown) => {
    if (shown) {
        form.file = null;
    }
});

/** First the check, then the invitations. The server reads and checks the file both times. */
function send(): void {
    const sent = form.file;

    if (!sent) {
        return;
    }
    const invite = ready.value;
    form.post(
        invite
            ? UserController.storeList.url()
            : UserController.checkList.url(),
        {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: async (page) => {
                // Another file was chosen meanwhile: this answer is not about it.
                if (form.file !== sent) {
                    return;
                }
                if (invite) {
                    open.value = false;

                    return;
                }
                checked.value =
                    (page.flash as { peopleList?: Check }).peopleList ?? null;
                await nextTick();
                results.value?.scrollIntoView?.({ block: 'nearest' });
            },
        },
    );
}
</script>

<template>
    <FormDialog
        v-model:open="open"
        wide
        :title="$t('core:users.list')"
        :description="
            $t('core:users.list_help', {
                name: t('core:users.name'),
                email: t('core:users.email'),
                role: t('core:users.roles'),
            })
        "
        :save="
            ready
                ? $t('core:users.list_send', { count: checked!.new })
                : $t('core:users.list_check')
        "
        :processing="form.processing"
        @submit="send"
    >
        <FileDrop
            v-model="form.file"
            class="sm:col-span-2"
            name="file"
            accept=".csv,.xlsx,text/csv"
            :label="$t('core:users.list_file')"
            help=".csv, .xlsx"
            :error="form.errors.file"
        />
        <section
            v-if="checked"
            ref="results"
            class="min-w-0 space-y-2 text-sm sm:col-span-2"
            data-test="people-list-result"
        >
            <p role="status" class="font-medium">
                {{
                    $t('core:users.list_result', {
                        rows: checked.rows,
                        new: checked.new,
                        known: checked.known,
                        failed: checked.failed,
                    })
                }}
            </p>
            <p v-if="checked.missing > 0" role="alert" class="text-destructive">
                {{ $t('core:users.plan_short', { count: checked.missing }) }}
            </p>
            <p
                v-else-if="checked.known + checked.failed > 0"
                class="text-muted-foreground"
            >
                {{ $t('core:users.list_skipped') }}
            </p>
            <div class="overflow-x-auto rounded-lg border">
                <table class="w-full">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th
                                v-for="heading in [
                                    'list_row',
                                    'list_state',
                                    'name',
                                    'roles',
                                ]"
                                :key="heading"
                                scope="col"
                                class="px-3 py-2 text-start font-medium"
                            >
                                {{ $t(`core:users.${heading}`) }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="item in checked.items"
                            :key="item.row"
                            class="border-t align-top"
                        >
                            <td class="px-3 py-2 tabular-nums">
                                {{ item.row }}
                            </td>
                            <td
                                class="px-3 py-2"
                                :class="
                                    item.status === 'error' &&
                                    'text-destructive'
                                "
                            >
                                {{
                                    $t(`core:users.list_status.${item.status}`)
                                }}
                            </td>
                            <td class="px-3 py-2">
                                <bdi class="block break-words">{{
                                    item.name
                                }}</bdi>
                                <bdi
                                    class="block break-all text-muted-foreground"
                                    >{{ item.email }}</bdi
                                >
                            </td>
                            <td class="px-3 py-2">
                                <bdi class="break-words">{{ item.roles }}</bdi>
                                <p
                                    v-for="message in item.messages"
                                    :key="message"
                                    class="text-destructive"
                                >
                                    {{ message }}
                                </p>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </FormDialog>
</template>
