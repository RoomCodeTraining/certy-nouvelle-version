<script setup>
import { computed, onUnmounted, reactive, ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import CoverChoices from '@/Components/Asaci/CoverChoices.vue';
import { route } from '@/route';
import { money, primaryButton, quotationLines, secondaryButton } from '@/utils/asaci';

/**
 * Essais de formules et de garanties : la plateforme ASACI calcule la prime sans rien enregistrer.
 * Un essai retenu peut ensuite être appliqué à la proposition.
 */
const props = defineProps({
    requestId: { type: Number, required: true },
    options: { type: Object, required: true },
    cover: { type: Object, default: null },
    currentTotal: { type: Number, default: null },
});

const MAX_SCENARIOS = 4;
const hasBase = props.options.formulas.some((item) => item.code === 'BASE');
const snapshot = (source) => ({
    formula: source?.formula ?? (hasBase ? 'BASE' : null),
    damage: [...(source?.damage ?? [])],
    ipt: source?.ipt ?? null,
    ic: source?.ic ?? null,
    assistance: source?.assistance ?? null,
});
const keyOf = (value) => JSON.stringify({ ...value, damage: [...value.damage].sort() });

const choice = reactive(snapshot(props.cover));
const result = ref(null);
const resultKey = ref(null);
const error = ref('');
const errors = ref({});
const loading = ref(false);
const scenarios = ref([]);
const applying = ref(null);
const applyError = computed(() => usePage().props.errors?.cover ?? '');
// Dernier essai appliqué : la prime de la proposition y correspond, il ne reste qu'à valider.
const justApplied = ref(false);
const emit = defineEmits(['pending', 'validate']);

const isCurrent = computed(() => keyOf(choice) === keyOf(snapshot(props.cover)));

/** Libellé d'un essai : formule puis garanties optionnelles retenues. */
function describe(value) {
    const label = (group, code) => props.options.groups.find((item) => item.key === group)?.options.find((option) => option.code === code)?.label ?? code;
    const formula = props.options.formulas.find((item) => item.code === value.formula)?.label ?? 'Responsabilité civile';
    const extras = [
        ...value.damage.map((code) => label('damage', code)),
        ...['ipt', 'ic', 'assistance'].filter((group) => value[group]).map((group) => label(group, value[group])),
    ];
    return { formula, extras };
}

let timer = null;
let sequence = 0;
async function simulate() {
    const sent = snapshot(choice);
    const id = ++sequence;
    loading.value = true;
    error.value = '';
    errors.value = {};
    try {
        const { data } = await axios.post(route('asaci-requests.simulate', props.requestId), sent);
        if (id !== sequence) return;
        result.value = data;
        resultKey.value = keyOf(sent);
    } catch (exception) {
        if (id !== sequence) return;
        result.value = null;
        resultKey.value = null;
        const response = exception.response?.data ?? {};
        errors.value = Object.fromEntries(Object.entries(response.errors ?? {}).map(([field, messages]) => [field.split('.')[0], messages[0]]));
        error.value = response.errors ? '' : (response.message ?? 'Plateforme ASACI indisponible : réessayez dans quelques instants.');
    } finally {
        if (id === sequence) loading.value = false;
    }
}

watch(
    choice,
    () => {
        clearTimeout(timer);
        if (isCurrent.value) {
            sequence++;
            loading.value = false;
            result.value = null;
            resultKey.value = null;
            error.value = '';
            errors.value = {};
            return;
        }
        justApplied.value = false;
        timer = setTimeout(simulate, 600);
    },
    { deep: true },
);
onUnmounted(() => clearTimeout(timer));

const fresh = computed(() => result.value && resultKey.value === keyOf(choice));
watch(fresh, (value) => emit('pending', !!value && !isCurrent.value), { immediate: true });
watch(isCurrent, (value) => value && emit('pending', false));
const gap = (total) => (props.currentTotal == null ? null : total - props.currentTotal);
const gapLabel = (total) => {
    const value = gap(total);
    if (!value) return 'Même prime qu’actuellement';
    return `${value > 0 ? '+' : '−'} ${money(Math.abs(value))} par rapport à la prime actuelle`;
};
const lines = computed(() => quotationLines(result.value));
const kept = computed(() => scenarios.value.some((item) => item.key === resultKey.value));

function keep() {
    if (!fresh.value || kept.value) return;
    scenarios.value = [{ key: resultKey.value, choice: snapshot(choice), total: result.value.total, ...describe(choice) }, ...scenarios.value].slice(0, MAX_SCENARIOS);
}

function restore(scenario) {
    Object.assign(choice, snapshot(scenario.choice));
}

function apply(value, key) {
    router.put(
        route('asaci-requests.cover', props.requestId),
        {
            ...value,
            discount_rate: props.cover?.discount_rate || null,
            accessory_rate: props.cover?.accessory_rate || null,
            bns_rate: props.cover?.bns_rate || null,
        },
        {
            preserveScroll: true,
            preserveState: true,
            only: ['request', 'flash', 'errors'],
            onStart: () => (applying.value = key),
            onFinish: () => (applying.value = null),
            onSuccess: (page) => {
                if (page.props.errors?.cover) return;
                Object.assign(choice, snapshot(value));
                justApplied.value = true;
            },
        },
    );
}
</script>

<template>
    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
        <div class="flex flex-wrap items-baseline justify-between gap-2 px-5 pt-5 sm:px-6 sm:pt-6">
            <h2 class="text-sm font-semibold text-slate-900">Simulation</h2>
            <span class="text-xs text-slate-500">Rien n’est enregistré tant que vous n’appliquez pas</span>
        </div>

        <div class="space-y-5 p-5 sm:p-6">
            <CoverChoices :choice="choice" :options="options" :errors="errors" id-prefix="simulation" />
        </div>

        <p v-if="applyError" class="border-t border-red-200 bg-red-50 px-5 py-3 text-sm text-red-900 sm:px-6" role="alert">{{ applyError }}</p>

        <!-- Résultat de l'essai en cours -->
        <div class="border-t border-slate-200 bg-slate-50/60 px-5 py-4 sm:px-6" aria-live="polite">
            <div v-if="isCurrent && justApplied" class="flex flex-wrap items-center justify-between gap-3">
                <p class="text-sm text-emerald-800">✓ Choix appliqué : la prime de la proposition est à jour. Il ne reste qu’à la valider.</p>
                <button type="button" :class="primaryButton" @click="emit('validate')">Aller à la validation →</button>
            </div>
            <div v-else-if="isCurrent" class="flex flex-wrap items-center justify-between gap-3">
                <p class="text-sm text-slate-500">
                    Prime actuelle de la proposition : <span class="font-semibold tabular-nums text-slate-900">{{ money(currentTotal) }}</span>.
                    Changez la formule ou les garanties pour voir une autre prime.
                </p>
                <button type="button" :class="secondaryButton" @click="emit('validate')">Valider cette prime →</button>
            </div>
            <p v-else-if="loading" class="flex items-center gap-2 text-sm text-slate-500" role="status">
                <span class="size-4 animate-spin rounded-full border-2 border-slate-300 border-t-slate-900" aria-hidden="true" />
                Calcul par la plateforme ASACI…
            </p>
            <p v-else-if="error" class="text-sm text-red-600">
                {{ error }}
                <button type="button" class="ml-1 font-medium underline" @click="simulate">Réessayer</button>
            </p>
            <template v-else-if="fresh">
                <div class="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <p class="text-xs font-medium uppercase tracking-wide text-slate-500">Prime simulée</p>
                        <p class="text-2xl font-semibold tracking-tight tabular-nums text-slate-900">{{ money(result.total) }}</p>
                        <p v-if="result.net != null" class="text-sm tabular-nums text-slate-600">dont prime nette <span class="font-semibold text-slate-900">{{ money(result.net) }}</span></p>
                        <p v-if="currentTotal != null" class="mt-0.5 text-sm" :class="gap(result.total) > 0 ? 'text-amber-700' : gap(result.total) < 0 ? 'text-emerald-700' : 'text-slate-500'">
                            {{ gapLabel(result.total) }}
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <button type="button" :class="secondaryButton" :disabled="kept" @click="keep">
                            {{ kept ? '✓ Gardé pour comparer' : '+ Garder pour comparer' }}
                        </button>
                        <button type="button" :class="primaryButton" :disabled="applying !== null" @click="apply(snapshot(choice), 'current')">
                            {{ applying === 'current' ? 'Application…' : 'Appliquer à la proposition' }}
                        </button>
                    </div>
                </div>
                <details v-if="lines.length" class="mt-3 text-sm">
                    <summary class="cursor-pointer text-slate-600 hover:text-slate-900">Détail de la prime</summary>
                    <dl class="mt-2 divide-y divide-slate-100 rounded-lg border border-slate-200 bg-white">
                        <div v-for="[label, amount, subtotal] in lines" :key="label" class="flex justify-between gap-4 px-4 py-2" :class="subtotal && 'bg-slate-50'">
                            <dt :class="subtotal ? 'font-semibold text-slate-900' : 'text-slate-600'">{{ label }}</dt>
                            <dd class="whitespace-nowrap tabular-nums" :class="subtotal ? 'font-semibold text-slate-900' : 'text-slate-900'">{{ money(amount) }}</dd>
                        </div>
                    </dl>
                </details>
            </template>
        </div>

        <!-- Essais gardés -->
        <div v-if="scenarios.length" class="border-t border-slate-200">
            <h3 class="px-5 pt-4 text-sm font-semibold text-slate-900 sm:px-6">Comparer</h3>
            <ul class="divide-y divide-slate-100">
                <li v-for="scenario in scenarios" :key="scenario.key" class="flex flex-wrap items-center justify-between gap-3 px-5 py-3 sm:px-6">
                    <div class="min-w-0">
                        <p class="text-sm font-medium text-slate-900">{{ scenario.formula }}</p>
                        <p class="truncate text-xs text-slate-500">{{ scenario.extras.length ? scenario.extras.join(' · ') : 'Sans garantie optionnelle' }}</p>
                    </div>
                    <div class="flex items-center gap-3">
                        <div class="text-right">
                            <p class="text-sm font-semibold tabular-nums text-slate-900">{{ money(scenario.total) }}</p>
                            <p v-if="gap(scenario.total)" class="text-xs tabular-nums" :class="gap(scenario.total) > 0 ? 'text-amber-700' : 'text-emerald-700'">
                                {{ gap(scenario.total) > 0 ? '+' : '−' }} {{ money(Math.abs(gap(scenario.total))) }}
                            </p>
                        </div>
                        <button type="button" class="px-2 py-2 text-sm font-medium text-slate-600 hover:text-slate-900" @click="restore(scenario)">Reprendre</button>
                        <button type="button" :class="secondaryButton" :disabled="applying !== null" @click="apply(scenario.choice, scenario.key)">
                            {{ applying === scenario.key ? 'Application…' : 'Appliquer' }}
                        </button>
                        <button type="button" class="px-2 py-2 text-lg leading-none text-slate-400 hover:text-red-600" aria-label="Retirer de la comparaison" @click="scenarios = scenarios.filter((item) => item.key !== scenario.key)">×</button>
                    </div>
                </li>
            </ul>
        </div>
    </div>
</template>
