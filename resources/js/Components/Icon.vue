<script setup>
import { icons } from '@/utils/icons';

/** Icône au trait de l'interface ; name est une clé de utils/icons.js. */
defineProps({
    name: { type: String, required: true },
    size: { type: [Number, String], default: 16 },
    stroke: { type: [Number, String], default: 1.75 },
});
</script>

<template>
    <svg
        :width="size"
        :height="size"
        viewBox="0 0 24 24"
        fill="none"
        stroke="currentColor"
        :stroke-width="stroke"
        stroke-linecap="round"
        stroke-linejoin="round"
        aria-hidden="true"
        class="shrink-0"
    >
        <path :d="icons[name] ?? icons.file" />
    </svg>
</template>
