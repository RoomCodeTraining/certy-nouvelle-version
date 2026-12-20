<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import MonthPicker from '@/Components/MonthPicker.vue';
import PageHeader from '@/Components/PageHeader.vue';
import { useListFilters } from '@/Composables/useListFilters';
import { route } from '@/route';
import { inputClass, money, primaryButton, secondaryButton } from '@/utils/asaci';

/**
 * Taux de rétrocession (administrateur principal) : part de la commission ASACI accordée à chaque bureau, puis part
 * de celle du bureau accordée à chacun de ses utilisateurs. Les montants sont ceux du mois choisi.
 */
const props = defineProps({
    month: { type: String, required: true },
    offices: { type: Array, default: () => [] },
    totals: { type: Object, required: true },
    error: { type: String, default: null },
});

const breadcrumbs = [{ label: 'Finances' }, { label: 'Taux de rétrocession' }];
const { filters, loading } = useListFilters(route('commissions.rates'), { month: props.month });

/* Taux en cours de saisie, par ligne (« office:<clé> » ou « user:<id> ») ------------- */
const drafts = reactive({});
const errors = reactive({});
const saving = ref(null);

const asDraft = (rate) => (rate == null ? '' : String(rate));
watch(
    () => props.offices,
    (offices) => {
        for (const office of offices) {
            drafts[`office:${office.key}`] = asDraft(office.rate);
            for (const user of office.users) drafts[`user:${user.id}`] = asDraft(user.rate);
        }
    },
    { immediate: true },
);

const changed = (key, saved) => String(drafts[key] ?? '').trim() !== asDraft(saved);

function save(key, url, payload) {
    const value = String(drafts[key] ?? '').trim().replace(',', '.');
    saving.value = key;
    router.put(url, { ...payload, rate: value === '' ? null : value }, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => delete errors[key],
        onError: (failure) => (errors[key] = failure.rate ?? Object.values(failure)[0]),
        onFinish: () => (saving.value = null),
    });
}
const saveOffice = (office) => save(`office:${office.key}`, route('commissions.rates.office'), { office: office.key });
const saveUser = (user) => save(`user:${user.id}`, route('commissions.rates.user', user.id), {});

const percent = (value) => `${Number(value ?? 0).toLocaleString('fr-FR', { maximumFractionDigits: 2 })} %`;

const metrics = computed(() => [
    { label: 'Commissions du cabinet', value: money(props.totals.commission), hint: 'Calculées par la plateforme ASACI' },
    { label: 'Rétrocédé aux bureaux', value: money(props.totals.shared), hint: 'Aux taux ci-dessous', strong: true },
    {
        label: 'Non rattachées',
        value: money(props.totals.unattributed),
        hint: `${props.totals.unattributed_count} commission${props.totals.unattributed_count > 1 ? 's' : ''} sans producteur dans l’application`,
    },
]);
</script>

<template>
    <DashboardLayout>
        <Head title="Taux de rétrocession" />

        <template #header>
            <PageHeader :breadcrumbs="breadcrumbs" title="Taux de rétrocession">
                <template #subtitle>Fixez la part de la commission ASACI de chaque bureau, puis la part de chaque utilisateur sur celle de son bureau.</template>
            </PageHeader>
        </template>

        <div class="space-y-5">
            <MonthPicker v-model="filters.month" />

            <p v-if="error" class="rounded-xl border border-red-200 bg-red-50 px-5 py-3 text-sm text-red-700" role="alert">{{ error }}</p>

            <div class="space-y-5 transition-opacity" :class="{ 'opacity-50': loading }">
                <dl class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                    <div v-for="metric in metrics" :key="metric.label" class="min-w-0 rounded-xl border p-4" :class="metric.strong ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-200 bg-white'">
                        <dt class="text-xs font-medium uppercase tracking-wide" :class="metric.strong ? 'text-slate-300' : 'text-slate-500'">{{ metric.label }}</dt>
                        <dd class="mt-1 truncate text-lg font-semibold tabular-nums sm:text-xl" :class="metric.strong ? 'text-white' : 'text-slate-900'">{{ metric.value }}</dd>
                        <dd class="mt-0.5 truncate text-xs" :class="metric.strong ? 'text-slate-300' : 'text-slate-500'">{{ metric.hint }}</dd>
                    </div>
                </dl>

                <p v-if="!offices.length" class="rounded-xl border border-slate-200 bg-white px-5 py-10 text-center text-sm text-slate-500">
                    Les bureaux apparaissent ici dès que leurs utilisateurs se sont connectés à l’application.
                </p>

                <section v-for="office in offices" :key="office.key" class="overflow-hidden rounded-xl border border-slate-200 bg-white">
                    <!-- Bureau : ce qu'il a généré et son taux -->
                    <div class="flex flex-wrap items-end gap-x-6 gap-y-3 border-b border-slate-200 bg-slate-50 px-4 py-4">
                        <div class="min-w-0 flex-1">
                            <h2 class="font-semibold text-slate-900">{{ office.key === '' ? office.name : `Bureau ${office.name}` }}</h2>
                            <p class="mt-1 text-xs tabular-nums text-slate-500">
                                Prime nette {{ money(office.base) }} · commission {{ money(office.commission) }} · part du bureau
                                <span class="font-semibold text-slate-900">{{ money(office.share) }}</span>
                            </p>
                        </div>
                        <form class="flex items-end gap-2" novalidate @submit.prevent="saveOffice(office)">
                            <label class="block w-36">
                                <span class="mb-1 block text-xs font-medium text-slate-600">Taux du bureau (%)</span>
                                <input v-model="drafts[`office:${office.key}`]" type="text" inputmode="decimal" placeholder="Non fixé" :class="[inputClass, 'text-right tabular-nums']" />
                            </label>
                            <button v-if="changed(`office:${office.key}`, office.rate)" type="submit" :class="primaryButton" :disabled="saving === `office:${office.key}`">Enregistrer</button>
                        </form>
                        <p v-if="errors[`office:${office.key}`]" class="w-full text-right text-xs text-red-600" role="alert">{{ errors[`office:${office.key}`] }}</p>
                    </div>

                    <p v-if="office.allocated_rate > 100" class="border-b border-amber-200 bg-amber-50 px-4 py-2 text-xs text-amber-900" role="status">
                        Les taux des utilisateurs totalisent {{ percent(office.allocated_rate) }} : plus que la part du bureau.
                    </p>

                    <!-- Utilisateurs du bureau : leur part sur celle du bureau -->
                    <ul class="divide-y divide-slate-100">
                        <li v-for="user in office.users" :key="user.id" class="flex flex-wrap items-center gap-x-6 gap-y-2 px-4 py-3">
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-medium text-slate-900">{{ user.name }}</p>
                                <p class="text-xs tabular-nums text-slate-500">
                                    Commission générée {{ money(user.commission) }} · part <span class="font-medium text-slate-900">{{ money(user.share) }}</span>
                                </p>
                            </div>
                            <form class="flex items-center gap-2" novalidate @submit.prevent="saveUser(user)">
                                <input v-model="drafts[`user:${user.id}`]" type="text" inputmode="decimal" placeholder="Non fixé" :aria-label="`Taux de ${user.name} (%)`" :class="[inputClass, 'w-36 text-right tabular-nums']" />
                                <button v-if="changed(`user:${user.id}`, user.rate)" type="submit" :class="secondaryButton" :disabled="saving === `user:${user.id}`">Enregistrer</button>
                            </form>
                            <p v-if="errors[`user:${user.id}`]" class="w-full text-right text-xs text-red-600" role="alert">{{ errors[`user:${user.id}`] }}</p>
                        </li>
                        <li v-if="!office.users.length" class="px-4 py-3 text-sm text-slate-500">Aucun utilisateur dans ce bureau.</li>
                    </ul>
                </section>
            </div>
        </div>
    </DashboardLayout>
</template>
