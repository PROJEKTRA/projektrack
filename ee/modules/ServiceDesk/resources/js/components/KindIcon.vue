<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import {
    CircleHelp,
    FileText,
    KeyRound,
    Mail,
    MessageCircle,
    Monitor,
    Printer,
    ShoppingCart,
    TriangleAlert,
    UserPlus,
    Wifi,
    Wrench,
} from '@lucide/vue';
import type { Component } from 'vue';

/** The sign of a kind of request; the name beside it says the same. */
defineProps<{ icon: string }>();

const icons: Record<string, Component> = {
    message_circle: MessageCircle,
    triangle_alert: TriangleAlert,
    monitor: Monitor,
    printer: Printer,
    key_round: KeyRound,
    user_plus: UserPlus,
    shopping_cart: ShoppingCart,
    wrench: Wrench,
    wifi: Wifi,
    mail: Mail,
    file_text: FileText,
    circle_help: CircleHelp,
};
</script>

<template>
    <component
        :is="icons[icon] ?? MessageCircle"
        class="size-5 shrink-0"
        aria-hidden="true"
    />
</template>
