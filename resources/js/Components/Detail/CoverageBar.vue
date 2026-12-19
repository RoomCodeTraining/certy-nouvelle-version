<script setup>
import { computed } from 'vue';
import { formatDate } from '@/utils/formatDate';

/** Période de couverture d'un contrat : dates, avancement et jours restants. */
const props = defineProps({
    start: { type: String, default: null },
    end: { type: String, default: null },
    status: { type: String, default: null },
});

const day = 24 * 60 * 60 * 1000;
function parse(value) {
    const match = String(value ?? '').slice(0, 10).match(/^(\d{4})-(\d{2})-(\d{2})$/);
    return match ? new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3])) : null;
}

const state = computed(() => {
    const start = parse(props.start);
    const end = parse(props.end);
    if (!start || !end) return null;
    const today = new Date();
    today.setHours(0, 0, 0, 0);
    const total = Math.max(1, Math.round((end - start) / day) + 1);
    const elapsed = Math.round((today - start) / day);
    const left = Math.round((end - today) / day);
    const live = ['active', 'validated'].includes(props.status);
    const percent = Math.min(100, Math.max(0, (elapsed / total) * 100));
    let label;
    let tone = 'bg-slate-900';
    if (props.status === 'cancelled') {
        label = 'Contrat annulé';
        tone = 'bg-slate-300';
    } else if (elapsed < 0) {
        label = `Débute dans ${-elapsed} j`;
    } else if (left < 0) {
        label = `Échu depuis ${-left} j`;
        tone = 'bg-slate-300';
    } else {
        label = left === 0 ? "Expire aujourd'hui" : `${left} j restant${left > 1 ? 's' : ''}`;
        if (live && left <= 30) tone = 'bg-amber-500';
    }
    return { total, percent, label, tone, soon: live && left >= 0 && left <= 30 };
});
</script>

<template>
    <div v-if="state">
        <div class="flex items-baseline justify-between gap-3 text-sm">
            <span class="font-medium text-slate-900 tabular-nums whitespace-nowrap">
                {{ formatDate(start) }} <span class="text-slate-400">→</span> {{ formatDate(end) }}
            </span>
        </div>
        <div
            class="mt-2.5 h-1.5 rounded-full bg-slate-200/80 overflow-hidden"
            role="progressbar"
            :aria-valuenow="Math.round(state.percent)"
            aria-valuemin="0"
            aria-valuemax="100"
            :aria-label="`Période écoulée : ${Math.round(state.percent)} %`"
        >
            <div class="h-full rounded-full" :class="state.tone" :style="{ width: `${state.percent}%` }" />
        </div>
        <p class="mt-1.5 text-xs" :class="state.soon ? 'text-amber-700 font-medium' : 'text-slate-500'">
            {{ state.label }} <span class="text-slate-400 font-normal">· {{ state.total }} jours</span>
        </p>
    </div>
    <p v-else class="text-sm text-slate-400">—</p>
</template>
