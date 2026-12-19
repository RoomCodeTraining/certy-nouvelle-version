<script setup>
import { computed, ref } from 'vue';

/** Logo d'une compagnie ; à défaut (ou si l'image ne charge pas), ses initiales dans une vignette. */
const props = defineProps({
    name: { type: String, default: '' },
    logoUrl: { type: String, default: null },
    size: { type: Number, default: 22 },
});

const failed = ref(false);
const initials = computed(() =>
    props.name
        .replace(/[^\p{L}\p{N}\s]/gu, ' ')
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((word) => word[0])
        .join('')
        .toUpperCase() || '?',
);
const style = computed(() => ({
    width: `${props.size}px`,
    height: `${props.size}px`,
    borderRadius: `${Math.max(5, Math.round(props.size / 4))}px`,
    fontSize: `${Math.max(9, Math.round((props.size * 2) / 5))}px`,
}));
</script>

<template>
    <span
        class="inline-grid place-items-center shrink-0 overflow-hidden bg-white font-bold tracking-tight text-slate-600 shadow-[inset_0_0_0_1px_rgba(0,0,0,0.07)]"
        :style="style"
        role="img"
        :aria-label="`Logo ${name}`"
    >
        <img v-if="logoUrl && !failed" :src="logoUrl" alt="" class="w-full h-full object-contain p-[2px]" @error="failed = true" />
        <template v-else>{{ initials }}</template>
    </span>
</template>
