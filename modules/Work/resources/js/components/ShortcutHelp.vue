<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Keyboard } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { shortcutsOff, switchShortcuts } from '../shortcuts';

/** Which keys a page has, and the switch for them. */
defineProps<{ keys: string[] }>();
const open = defineModel<boolean>('open', { required: true });
</script>

<template>
    <Button
        size="icon"
        variant="ghost"
        :aria-label="$t('work:keys.title')"
        :title="$t('work:keys.title')"
        @click="open = true"
        ><Keyboard class="size-4" aria-hidden="true"
    /></Button>
    <Dialog v-model:open="open">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ $t('work:keys.title') }}</DialogTitle>
                <DialogDescription>{{
                    $t('work:keys.description')
                }}</DialogDescription>
            </DialogHeader>
            <dl class="space-y-2 text-sm">
                <div v-for="k in keys" :key="k" class="flex items-center gap-3">
                    <dt>
                        <kbd
                            class="inline-block min-w-7 rounded border bg-muted px-1.5 py-0.5 text-center font-mono"
                            dir="ltr"
                            >{{ k }}</kbd
                        >
                    </dt>
                    <dd>
                        {{
                            $t(
                                `work:keys.${{ '/': 'slash', '?': 'help' }[k] ?? k}`,
                            )
                        }}
                    </dd>
                </div>
            </dl>
            <label class="flex items-center gap-2 text-sm">
                <input
                    type="checkbox"
                    class="size-4"
                    :checked="!shortcutsOff"
                    @change="
                        switchShortcuts(
                            !($event.target as HTMLInputElement).checked,
                        )
                    "
                />
                {{ $t('work:keys.on') }}
            </label>
        </DialogContent>
    </Dialog>
</template>
