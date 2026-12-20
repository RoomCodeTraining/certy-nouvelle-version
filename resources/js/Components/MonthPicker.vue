<script setup>
import { computed } from 'vue';

/**
 * Choix d'un mois (v-model « AAAA-MM ») : flèches mois précédent / suivant et sélecteur natif.
 * Le mois en cours est le dernier proposé.
 */
const month = defineModel({ type: String, required: true });

const thisMonth = () => {
    const now = new Date();
    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`;
};
const label = computed(() => monthLabel(month.value));
function shift(delta) {
    const [y, m] = month.value.split('-').map(Number);
    const date = new Date(y, m - 1 + delta, 1);
    month.value = `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}`;
}
</script>

<script>
/** Libellé d'un mois « AAAA-MM » : « Décembre 2026 ». */
export function monthLabel(month) {
    const [y, m] = month.split('-').map(Number);
    const text = new Intl.DateTimeFormat('fr-FR', { month: 'long', year: 'numeric' }).format(new Date(y, m - 1, 1));
    return text.charAt(0).toUpperCase() + text.slice(1);
}
</script>

<template>
    <div class="inline-flex items-center rounded-lg border border-slate-200 bg-white">
        <button type="button" class="grid size-10 place-items-center rounded-l-lg text-slate-500 hover:bg-slate-50 hover:text-slate-900" aria-label="Mois précédent" @click="shift(-1)">‹</button>
        <label class="relative flex h-10 min-w-40 cursor-pointer items-center justify-center border-x border-slate-200 px-3 text-sm font-medium text-slate-900 hover:bg-slate-50">
            {{ label }}
            <input v-model="month" type="month" aria-label="Choisir le mois" class="absolute inset-0 cursor-pointer opacity-0" @click="$event.target.showPicker?.()" />
        </label>
        <button
            type="button"
            class="grid size-10 place-items-center rounded-r-lg text-slate-500 hover:bg-slate-50 hover:text-slate-900 disabled:cursor-not-allowed disabled:opacity-40"
            aria-label="Mois suivant"
            :disabled="month >= thisMonth()"
            @click="shift(1)"
        >
            ›
        </button>
    </div>
</template>
