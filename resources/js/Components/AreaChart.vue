<script setup>
import { computed, ref } from 'vue';

/**
 * Courbe en aire d'une série mensuelle, à la couleur du cabinet. Le survol d'un mois affiche sa valeur ;
 * un tableau masqué reprend les valeurs pour les lecteurs d'écran.
 */
const props = defineProps({
    labels: { type: Array, default: () => [] },
    values: { type: Array, default: () => [] },
    format: { type: Function, default: (value) => Number(value).toLocaleString('fr-FR') },
    caption: { type: String, default: '' },
});

const W = 720;
const H = 200;
const hovered = ref(null);

const max = computed(() => Math.max(...props.values.map(Number), 0) * 1.12 || 1);
const points = computed(() => {
    const n = props.values.length;
    return props.values.map((value, i) => [n > 1 ? (i / (n - 1)) * W : W / 2, H - (Number(value) / max.value) * H]);
});

/** Courbe monotone (Fritsch–Carlson) : lisse sans dépasser les valeurs réelles. */
const linePath = computed(() => {
    const p = points.value;
    if (p.length < 2) return '';
    const n = p.length;
    const dx = p[1][0] - p[0][0];
    const slopes = p.slice(0, -1).map((pt, i) => (p[i + 1][1] - pt[1]) / dx);
    const t = p.map((_, i) => {
        if (i === 0) return slopes[0];
        if (i === n - 1) return slopes[n - 2];
        return slopes[i - 1] * slopes[i] <= 0 ? 0 : (slopes[i - 1] + slopes[i]) / 2;
    });
    slopes.forEach((m, i) => {
        if (m === 0) {
            t[i] = 0;
            t[i + 1] = 0;
            return;
        }
        const a = t[i] / m;
        const b = t[i + 1] / m;
        const h = a * a + b * b;
        if (h > 9) {
            const tau = 3 / Math.sqrt(h);
            t[i] = tau * a * m;
            t[i + 1] = tau * b * m;
        }
    });
    let d = `M${p[0][0].toFixed(1)},${p[0][1].toFixed(1)}`;
    for (let i = 0; i < n - 1; i++) {
        const c1 = [p[i][0] + dx / 3, p[i][1] + (t[i] * dx) / 3];
        const c2 = [p[i + 1][0] - dx / 3, p[i + 1][1] - (t[i + 1] * dx) / 3];
        d += ` C${c1[0].toFixed(1)},${c1[1].toFixed(1)} ${c2[0].toFixed(1)},${c2[1].toFixed(1)} ${p[i + 1][0].toFixed(1)},${p[i + 1][1].toFixed(1)}`;
    }
    return d;
});
const areaPath = computed(() => (linePath.value ? `${linePath.value} L${W},${H} L0,${H} Z` : ''));

const active = computed(() => hovered.value ?? props.values.length - 1);
const marker = computed(() => {
    const pt = points.value[active.value];
    if (!pt) return null;
    return { left: `${(pt[0] / W) * 100}%`, top: `${(pt[1] / H) * 100}%`, right: pt[0] > W * 0.7 };
});
const shortLabel = (label) => String(label ?? '').split(' ')[0];
</script>

<template>
    <div>
        <div class="relative h-[200px]" @mouseleave="hovered = null">
            <div class="absolute inset-0 flex flex-col justify-between pointer-events-none" aria-hidden="true">
                <div class="border-t border-dashed border-slate-200/80" />
                <div class="border-t border-dashed border-slate-200/80" />
                <div class="border-t border-dashed border-slate-200/80" />
                <div class="border-t border-slate-200/80" />
            </div>
            <svg
                :viewBox="`0 0 ${W} ${H}`"
                preserveAspectRatio="none"
                class="absolute inset-0 w-full h-full overflow-visible"
                aria-hidden="true"
            >
                <defs>
                    <linearGradient id="area-fill" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0" stop-color="rgb(var(--color-brand-primary))" stop-opacity="0.16" />
                        <stop offset="1" stop-color="rgb(var(--color-brand-primary))" stop-opacity="0" />
                    </linearGradient>
                </defs>
                <path :d="areaPath" fill="url(#area-fill)" />
                <path
                    :d="linePath"
                    fill="none"
                    stroke="rgb(var(--color-brand-primary))"
                    stroke-width="2"
                    stroke-linecap="round"
                    vector-effect="non-scaling-stroke"
                />
            </svg>
            <template v-if="marker">
                <span
                    class="absolute w-2.5 h-2.5 -ml-[5px] -mt-[5px] rounded-full bg-white shadow-[0_0_0_2px_rgb(var(--color-brand-primary))] pointer-events-none"
                    :style="{ left: marker.left, top: marker.top }"
                    aria-hidden="true"
                />
                <span
                    class="absolute mt-3.5 px-2.5 py-1.5 rounded-[10px] bg-slate-900 text-white text-xs leading-snug whitespace-nowrap pointer-events-none"
                    :class="marker.right ? '-translate-x-full -ml-3' : 'ml-3'"
                    :style="{ left: marker.left, top: marker.top }"
                    aria-hidden="true"
                >
                    <span class="block text-white/70 capitalize">{{ labels[active] }}</span>
                    <span class="block font-semibold text-[13px] tabular-nums">{{ format(values[active]) }}</span>
                </span>
            </template>
            <div class="absolute inset-0 flex">
                <span
                    v-for="(label, i) in labels"
                    :key="label"
                    class="flex-1"
                    @mouseenter="hovered = i"
                />
            </div>
        </div>
        <div class="flex justify-between mt-2.5 text-[11px] text-slate-400 capitalize" aria-hidden="true">
            <span v-for="(label, i) in labels" :key="label" :class="i % 2 ? 'hidden sm:inline' : ''">{{ shortLabel(label) }}</span>
        </div>
        <table class="sr-only">
            <caption>{{ caption }}</caption>
            <tbody>
                <tr v-for="(label, i) in labels" :key="label">
                    <th scope="row">{{ label }}</th>
                    <td>{{ format(values[i]) }}</td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
