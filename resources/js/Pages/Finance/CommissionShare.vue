<script setup>
import { computed } from 'vue';
import { Head } from '@inertiajs/vue3';
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import MonthPicker, { monthLabel } from '@/Components/MonthPicker.vue';
import PageHeader from '@/Components/PageHeader.vue';
import { useListFilters } from '@/Composables/useListFilters';
import { route } from '@/route';
import { formatDate } from '@/utils/formatDate';
import { money } from '@/utils/asaci';

/**
 * Part des commissions ASACI, aux taux fixés par l'administrateur principal.
 * office : prime, commission et part du bureau, répartie entre ses producteurs (administrateur représentation).
 * producer : commission générée par le producteur et sa part.
 */
const props = defineProps({
    month: { type: String, required: true },
    mode: { type: String, required: true },
    office: { type: Object, required: true },
    rate: { type: Number, default: null },
    totals: { type: Object, required: true },
    producers: { type: Array, default: () => [] },
    commissions: { type: Array, default: () => [] },
    error: { type: String, default: null },
});

const { filters, loading } = useListFilters(route('commissions.share'), { month: props.month });

const isOffice = computed(() => props.mode === 'office');
const title = computed(() => (isOffice.value ? 'Commissions du bureau' : 'Ma part des commissions'));
const breadcrumbs = computed(() => [{ label: 'Finances' }, { label: title.value }]);
const period = computed(() => monthLabel(filters.month).toLowerCase());
const percent = (value) => (value == null ? 'Non fixé' : `${Number(value).toLocaleString('fr-FR', { maximumFractionDigits: 2 })} %`);
const operations = (count) => `${count} opération${count > 1 ? 's' : ''}`;

const metrics = computed(() =>
    isOffice.value
        ? [
              { label: 'Prime nette générée', value: money(props.totals.base), hint: operations(props.totals.count) },
              { label: 'Commission générée', value: money(props.totals.commission), hint: 'Sur les affaires du bureau' },
              { label: 'Taux du bureau', value: percent(props.office.rate), hint: 'Fixé par l’administrateur principal' },
              { label: 'Part du bureau', value: money(props.totals.office_share), hint: `Dont ${money(props.totals.allocated)} aux producteurs`, strong: true },
          ]
        : [
              { label: 'Commission générée', value: money(props.totals.commission), hint: operations(props.totals.count) },
              { label: 'Votre taux', value: percent(props.office.rate == null || props.rate == null ? null : props.totals.effective_rate), hint: 'De la commission générée' },
              { label: 'Votre part', value: money(props.totals.share), hint: `Sur ${period.value}`, strong: true },
          ],
);

// Taux manquant : la part reste à 0 tant que l'administrateur principal ne l'a pas fixé.
const missingRate = computed(() => props.office.rate == null || (!isOffice.value && props.rate == null));
</script>

<template>
    <DashboardLayout>
        <Head :title="title" />

        <template #header>
            <PageHeader :breadcrumbs="breadcrumbs" :title="title">
                <template #subtitle>
                    {{ isOffice ? `Prime et commissions générées par le bureau ${office.name}, et la part qui lui revient.` : 'Commissions générées par vos affaires et la part qui vous revient.' }}
                </template>
            </PageHeader>
        </template>

        <div class="space-y-5">
            <MonthPicker v-model="filters.month" />

            <p v-if="error" class="rounded-xl border border-red-200 bg-red-50 px-5 py-3 text-sm text-red-700" role="alert">{{ error }}</p>
            <p v-else-if="missingRate" class="rounded-xl border border-amber-200 bg-amber-50 px-5 py-3 text-sm text-amber-900" role="status">
                {{ isOffice ? 'Le taux du bureau' : 'Votre taux' }} n’est pas encore fixé par l’administrateur principal : la part reste à 0 en attendant.
            </p>

            <div class="space-y-5 transition-opacity" :class="{ 'opacity-50': loading }">
                <dl class="grid grid-cols-2 gap-3" :class="isOffice ? 'xl:grid-cols-4' : 'xl:grid-cols-3'">
                    <div v-for="metric in metrics" :key="metric.label" class="min-w-0 rounded-xl border p-4" :class="metric.strong ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-200 bg-white'">
                        <dt class="text-xs font-medium uppercase tracking-wide" :class="metric.strong ? 'text-slate-300' : 'text-slate-500'">{{ metric.label }}</dt>
                        <dd class="mt-1 truncate text-lg font-semibold tabular-nums sm:text-xl" :class="metric.strong ? 'text-white' : 'text-slate-900'">{{ metric.value }}</dd>
                        <dd class="mt-0.5 truncate text-xs" :class="metric.strong ? 'text-slate-300' : 'text-slate-500'">{{ metric.hint }}</dd>
                    </div>
                </dl>

                <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
                    <div class="overflow-x-auto">
                        <table v-if="isOffice" class="w-full text-sm">
                            <thead class="border-b border-slate-200 bg-slate-50">
                                <tr>
                                    <th class="px-4 py-3 text-left font-medium text-slate-600">Producteur</th>
                                    <th class="hidden px-4 py-3 text-right font-medium text-slate-600 sm:table-cell">Prime nette</th>
                                    <th class="px-4 py-3 text-right font-medium text-slate-600">Commission générée</th>
                                    <th class="hidden px-4 py-3 text-right font-medium text-slate-600 md:table-cell">Taux</th>
                                    <th class="px-4 py-3 text-right font-medium text-slate-600">Part</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="row in producers" :key="row.user_id" class="border-b border-slate-100 last:border-0 hover:bg-slate-50/50">
                                    <td class="px-4 py-3">
                                        <p class="font-medium text-slate-900">{{ row.name }}</p>
                                        <p class="text-xs text-slate-500">{{ operations(row.count) }}</p>
                                    </td>
                                    <td class="hidden whitespace-nowrap px-4 py-3 text-right tabular-nums text-slate-700 sm:table-cell">{{ money(row.base) }}</td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums text-slate-900">{{ money(row.commission) }}</td>
                                    <td class="hidden px-4 py-3 text-right tabular-nums md:table-cell" :class="row.rate == null ? 'text-slate-400' : 'text-slate-700'">{{ percent(row.rate) }}</td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right font-semibold tabular-nums text-slate-900">{{ money(row.share) }}</td>
                                </tr>
                                <tr v-if="!producers.length">
                                    <td colspan="5" class="px-4 py-10 text-center">
                                        <p class="text-sm font-medium text-slate-900">Aucune commission en {{ period }}</p>
                                        <p class="mt-1 text-sm text-slate-500">Les commissions des producteurs du bureau apparaissent ici dès que la plateforme ASACI les calcule.</p>
                                    </td>
                                </tr>
                            </tbody>
                        </table>

                        <table v-else class="w-full text-sm">
                            <thead class="border-b border-slate-200 bg-slate-50">
                                <tr>
                                    <th class="px-4 py-3 text-left font-medium text-slate-600">Police · souscripteur</th>
                                    <th class="hidden px-4 py-3 text-left font-medium text-slate-600 md:table-cell">Date</th>
                                    <th class="px-4 py-3 text-right font-medium text-slate-600">Commission générée</th>
                                    <th class="px-4 py-3 text-right font-medium text-slate-600">Votre part</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="row in commissions" :key="row.id" class="border-b border-slate-100 last:border-0 hover:bg-slate-50/50">
                                    <td class="px-4 py-3">
                                        <p class="font-medium text-slate-900">{{ row.policy_number ?? '—' }}</p>
                                        <p class="max-w-64 truncate text-xs text-slate-500">{{ row.subscriber || '—' }}</p>
                                    </td>
                                    <td class="hidden px-4 py-3 tabular-nums text-slate-700 md:table-cell">{{ formatDate(row.accrued_at) }}</td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums text-slate-900">{{ money(row.commission) }}</td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right font-semibold tabular-nums text-slate-900">{{ money(row.share) }}</td>
                                </tr>
                                <tr v-if="!commissions.length">
                                    <td colspan="4" class="px-4 py-10 text-center">
                                        <p class="text-sm font-medium text-slate-900">Aucune commission en {{ period }}</p>
                                        <p class="mt-1 text-sm text-slate-500">Vos commissions apparaissent ici dès que la plateforme ASACI les calcule, après le paiement de vos contrats et avenants.</p>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </DashboardLayout>
</template>
