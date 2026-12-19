<script setup>
import { computed } from 'vue';

/** Initiales d'une personne dans une pastille dont la teinte dépend du nom (stable d'une page à l'autre). */
const props = defineProps({
    name: { type: String, default: '' },
    size: { type: Number, default: 32 },
    square: { type: Boolean, default: false },
});

const tones = [
    'bg-violet-100 text-violet-700',
    'bg-pink-100 text-pink-700',
    'bg-sky-100 text-sky-700',
    'bg-amber-100 text-amber-800',
    'bg-emerald-100 text-emerald-700',
    'bg-rose-100 text-rose-700',
    'bg-indigo-100 text-indigo-700',
];

const initials = computed(
    () =>
        (props.name || '?')
            .split(/\s+/)
            .filter((part) => /\p{L}/u.test(part))
            .slice(0, 2)
            .map((part) => part.match(/\p{L}/u)[0])
            .join('')
            .toUpperCase() || '?',
);
const tone = computed(() => tones[[...(props.name || '')].reduce((sum, char) => sum + char.charCodeAt(0), 0) % tones.length]);
const style = computed(() => ({
    width: `${props.size}px`,
    height: `${props.size}px`,
    fontSize: `${Math.max(10, Math.round(props.size * 0.36))}px`,
    borderRadius: props.square ? `${Math.round(props.size * 0.3)}px` : '9999px',
}));
</script>

<template>
    <span class="inline-grid place-items-center shrink-0 font-semibold tracking-tight" :class="tone" :style="style" aria-hidden="true">
        {{ initials }}
    </span>
</template>
