<script setup>
/** Statut sous forme de point coloré et de libellé : ok, wait, bad, info ou off. */
defineProps({
    label: { type: String, required: true },
    tone: { type: String, default: 'off' },
});

const tones = {
    ok: ['bg-emerald-500', 'text-emerald-700'],
    wait: ['bg-amber-500', 'text-amber-700'],
    bad: ['bg-red-500', 'text-red-700'],
    info: ['bg-sky-500', 'text-sky-700'],
    off: ['bg-slate-400', 'text-slate-500'],
};
</script>

<template>
    <span class="inline-flex items-center gap-1.5 text-[13px] whitespace-nowrap" :class="(tones[tone] ?? tones.off)[1]">
        <span class="w-1.5 h-1.5 rounded-full" :class="(tones[tone] ?? tones.off)[0]" aria-hidden="true" />
        {{ label }}
    </span>
</template>
