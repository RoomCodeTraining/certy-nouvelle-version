<script setup>
import { computed } from 'vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Paginator from '@/Components/Paginator.vue';
import { useListFilters } from '@/Composables/useListFilters';
import { route } from '@/route';
import { formatDate } from '@/utils/formatDate';
import { inputClass, money, primaryButton } from '@/utils/asaci';

// Le portefeuille est celui du cabinet : seul l'administrateur principal en retire les commissions.
const canWithdraw = computed(() => !!usePage().props.auth?.user?.is_root);

const props = defineProps({
    filters: { type: Object, required: true },
    statuses: { type: Array, default: () => [] },
    producers: { type: Array, default: () => [] },
    summary: { type: Object, required: true },
    totals: { type: Object, required: true },
    commissions: { type: Object, required: true },
    error: { type: String, default: null },
});

const breadcrumbs = [{ label: 'Finances' }, { label: 'Mes commissions' }];

const { filters, loading } = useListFilters(route('commissions.index'), {
    month: props.filters.month,
    status: props.filters.status,
    user_id: props.filters.user_id,
});

/* Mois affiché ---------------------------------------------------------- */
const thisMonth = () => {
    const now = new Date();
    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`;
};
const monthLabel = computed(() => {
    const [y, m] = filters.month.split('-').map(Number);
    const label = new Intl.DateTimeFormat('fr-FR', { month: 'long', year: 'numeric' }).format(new Date(y, m - 1, 1));
    return label.charAt(0).toUpperCase() + label.slice(1);
});
function shiftMonth(delta) {
    const [y, m] = filters.month.split('-').map(Number);
    const date = new Date(y, m - 1 + delta, 1);
    filters.month = `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}`;
}

const tabs = computed(() => [
    { value: '', label: 'Toutes', count: props.summary.all },
    ...props.statuses.map((status) => ({ value: status.value, label: `${status.label}s`, count: props.summary[status.value] ?? 0 })),
]);

const metrics = computed(() => [
    { label: 'Prime nette de base', value: money(props.totals.base), hint: `${props.totals.count} opération${props.totals.count > 1 ? 's' : ''}` },
    { label: 'Commissions', value: money(props.totals.commission), hint: 'Avant taxe' },
    { label: 'Taxes', value: money(props.totals.tax), hint: 'Retenues sur les commissions' },
    { label: 'Net à percevoir', value: money(props.totals.net), hint: 'Commissions moins taxes', strong: true },
]);

const STATUS_TONES = {
    CALCULATED: 'bg-slate-100 text-slate-700',
    INTEGRATED: 'bg-sky-50 text-sky-700',
    PAID: 'bg-emerald-50 text-emerald-700',
};
const TYPE_LABELS = { AFFAIRE_NOUVELLE: 'Affaire nouvelle' };
const typeLabel = (type) => TYPE_LABELS[type] ?? (type ? type.charAt(0) + type.slice(1).toLowerCase().replaceAll('_', ' ') : '—');
const rate = (value) => `${Number(value ?? 0).toLocaleString('fr-FR', { maximumFractionDigits: 2 })} %`;
const query = computed(() => Object.fromEntries(Object.entries(filters).filter(([, value]) => value)));
</script>

<template>
    <DashboardLayout>
        <Head title="Mes commissions" />

        <template #header>
            <PageHeader :breadcrumbs="breadcrumbs" title="Mes commissions" />
        </template>

        <div class="space-y-5">
            <p class="text-sm text-slate-600">Commissions calculées par la plateforme ASACI, de la prime nette de base au net à percevoir.</p>

            <!-- Période et filtres -->
            <div class="flex flex-wrap items-center gap-2">
                <div class="inline-flex items-center rounded-lg border border-slate-200 bg-white">
                    <button type="button" class="grid size-10 place-items-center rounded-l-lg text-slate-500 hover:bg-slate-50 hover:text-slate-900" aria-label="Mois précédent" @click="shiftMonth(-1)">‹</button>
                    <label class="relative flex h-10 min-w-40 cursor-pointer items-center justify-center border-x border-slate-200 px-3 text-sm font-medium text-slate-900 hover:bg-slate-50">
                        {{ monthLabel }}
                        <input v-model="filters.month" type="month" aria-label="Choisir le mois" class="absolute inset-0 cursor-pointer opacity-0" @click="$event.target.showPicker?.()" />
                    </label>
                    <button
                        type="button"
                        class="grid size-10 place-items-center rounded-r-lg text-slate-500 hover:bg-slate-50 hover:text-slate-900 disabled:cursor-not-allowed disabled:opacity-40"
                        aria-label="Mois suivant"
                        :disabled="filters.month >= thisMonth()"
                        @click="shiftMonth(1)"
                    >
                        ›
                    </button>
                </div>
                <select v-if="producers.length" v-model="filters.user_id" :class="[inputClass, 'w-auto min-w-52']" aria-label="Filtrer par producteur">
                    <option value="">Tous les producteurs</option>
                    <option v-for="producer in producers" :key="producer.value" :value="producer.value">{{ producer.label }}</option>
                </select>
                <Link v-if="canWithdraw" :href="route('commissions.wallet')" :class="[primaryButton, 'ml-auto']">Retirer les commissions</Link>
            </div>

            <p v-if="error" class="rounded-xl border border-red-200 bg-red-50 px-5 py-3 text-sm text-red-700" role="alert">{{ error }}</p>

            <div class="space-y-5 transition-opacity" :class="{ 'opacity-50': loading }">
                <!-- Chiffres clés -->
                <dl class="grid grid-cols-2 gap-3 xl:grid-cols-4">
                    <div
                        v-for="metric in metrics"
                        :key="metric.label"
                        class="min-w-0 rounded-xl border p-4"
                        :class="metric.strong ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-200 bg-white'"
                    >
                        <dt class="text-xs font-medium uppercase tracking-wide" :class="metric.strong ? 'text-slate-300' : 'text-slate-500'">{{ metric.label }}</dt>
                        <dd class="mt-1 truncate text-lg font-semibold tabular-nums sm:text-xl" :class="metric.strong ? 'text-white' : 'text-slate-900'">{{ metric.value }}</dd>
                        <dd class="mt-0.5 truncate text-xs" :class="metric.strong ? 'text-slate-300' : 'text-slate-500'">{{ metric.hint }}</dd>
                    </div>
                </dl>

                <div class="flex flex-wrap gap-2" role="tablist" aria-label="Statut des commissions">
                    <button
                        v-for="tab in tabs"
                        :key="tab.value"
                        type="button"
                        role="tab"
                        :aria-selected="filters.status === tab.value"
                        class="inline-flex min-h-[40px] items-center gap-2 rounded-lg px-3 py-2 text-sm font-medium"
                        :class="filters.status === tab.value ? 'bg-slate-900 text-white' : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-50'"
                        @click="filters.status = tab.value"
                    >
                        {{ tab.label }}
                        <span class="rounded-full px-1.5 text-xs tabular-nums" :class="filters.status === tab.value ? 'bg-white/20' : 'bg-slate-100 text-slate-600'">{{ tab.count }}</span>
                    </button>
                </div>

                <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="border-b border-slate-200 bg-slate-50">
                                <tr>
                                    <th class="px-4 py-3 text-left font-medium text-slate-600">Police · souscripteur</th>
                                    <th class="hidden px-4 py-3 text-left font-medium text-slate-600 md:table-cell">Date</th>
                                    <th v-if="producers.length" class="hidden px-4 py-3 text-left font-medium text-slate-600 lg:table-cell">Producteur</th>
                                    <th class="hidden px-4 py-3 text-right font-medium text-slate-600 sm:table-cell">Prime nette de base</th>
                                    <th class="px-4 py-3 text-right font-medium text-slate-600">Commission</th>
                                    <th class="px-4 py-3 text-right font-medium text-slate-600">Net</th>
                                    <th class="px-4 py-3 text-left font-medium text-slate-600">Statut</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="row in commissions.data" :key="row.id" class="border-b border-slate-100 last:border-0 hover:bg-slate-50/50">
                                    <td class="px-4 py-3">
                                        <p class="font-medium text-slate-900">{{ row.policy_number ?? '—' }}</p>
                                        <p class="max-w-64 truncate text-xs text-slate-500">{{ [row.subscriber, typeLabel(row.type), row.company].filter(Boolean).join(' · ') }}</p>
                                    </td>
                                    <td class="hidden px-4 py-3 tabular-nums text-slate-700 md:table-cell">{{ formatDate(row.accrued_at) }}</td>
                                    <td v-if="producers.length" class="hidden px-4 py-3 lg:table-cell" :class="row.producer ? 'text-slate-700' : 'text-slate-400'">{{ row.producer ?? 'Non rattachée' }}</td>
                                    <td class="hidden whitespace-nowrap px-4 py-3 text-right tabular-nums text-slate-700 sm:table-cell">{{ money(row.base_amount) }}</td>
                                    <td class="px-4 py-3 text-right">
                                        <p class="whitespace-nowrap font-medium tabular-nums text-slate-900">{{ money(row.commission_amount) }}</p>
                                        <p class="text-xs tabular-nums text-slate-500">{{ rate(row.rate) }}<template v-if="row.tax_amount"> · taxe {{ money(row.tax_amount) }}</template></p>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right font-semibold tabular-nums text-slate-900">{{ money(row.net_amount) }}</td>
                                    <td class="px-4 py-3">
                                        <span class="inline-block rounded-full px-2.5 py-0.5 text-xs font-medium" :class="STATUS_TONES[row.status] ?? 'bg-slate-100 text-slate-700'">{{ row.status_label }}</span>
                                    </td>
                                </tr>
                                <tr v-if="!commissions.data.length">
                                    <td colspan="7" class="px-4 py-10 text-center">
                                        <p class="text-sm font-medium text-slate-900">Aucune commission en {{ monthLabel.toLowerCase() }}</p>
                                        <p class="mt-1 text-sm text-slate-500">Les commissions apparaissent ici dès que la plateforme ASACI les calcule, après le paiement des contrats et avenants.</p>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <Paginator v-if="commissions.total > 0" :paginator="commissions" :query-params="query" />
                </div>
            </div>
        </div>
    </DashboardLayout>
</template>
