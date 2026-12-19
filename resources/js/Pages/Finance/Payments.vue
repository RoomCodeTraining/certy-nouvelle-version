<script setup>
import { computed, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Paginator from '@/Components/Paginator.vue';
import { route } from '@/route';
import { formatDate } from '@/utils/formatDate';
import { inputClass, money, secondaryButton } from '@/utils/asaci';

const props = defineProps({
    tab: { type: String, default: 'all' },
    search: { type: String, default: '' },
    summary: { type: Object, required: true },
    payments: { type: Object, required: true },
});

const breadcrumbs = [{ label: 'Finances' }, { label: 'Encaissements' }];

const TABS = [
    { key: 'all', label: 'Tous les paiements', tone: 'bg-slate-400' },
    { key: 'paid', label: 'Reçus', tone: 'bg-emerald-500' },
    { key: 'pending', label: 'Impayés', tone: 'bg-amber-500' },
    { key: 'failed', label: 'Échoués', tone: 'bg-red-500' },
];

const STATUS_TONES = {
    paid: 'bg-emerald-50 text-emerald-700',
    pending: 'bg-amber-50 text-amber-800',
    failed: 'bg-red-50 text-red-700',
    cancelled: 'bg-slate-100 text-slate-600',
};

/* Filtres dans l'URL : onglet et recherche. */
const search = ref(props.search);
const loading = ref(false);
const query = computed(() => Object.fromEntries(Object.entries({ tab: props.tab === 'all' ? '' : props.tab, search: props.search }).filter(([, value]) => value)));

function reload(params) {
    router.get(route('payments.index'), Object.fromEntries(Object.entries(params).filter(([, value]) => value)), {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        onStart: () => (loading.value = true),
        onFinish: () => (loading.value = false),
    });
}

function selectTab(key) {
    reload({ ...query.value, tab: key === 'all' ? '' : key });
}

let timer = null;
watch(search, (value) => {
    clearTimeout(timer);
    timer = setTimeout(() => reload({ ...query.value, search: value.trim() }), 350);
});

/** Date utile selon l'issue : réception, échec ou annulation, sinon envoi du lien. */
function dateOf(row) {
    if (row.status === 'paid') return ['Reçu le', row.paid_at];
    if (row.status === 'failed') return ['Échoué le', row.closed_at];
    if (row.status === 'cancelled') return ['Annulé le', row.closed_at];
    return ['Envoyé le', row.sent_at];
}

const copied = ref(null);
async function copyLink(row) {
    await navigator.clipboard.writeText(row.link);
    copied.value = row.id;
    setTimeout(() => (copied.value = null), 2000);
}
</script>

<template>
    <DashboardLayout>
        <Head title="Encaissements" />

        <template #header>
            <PageHeader :breadcrumbs="breadcrumbs" title="Encaissements">
                <template #subtitle>Liens de paiement ASAPay transmis aux clients, et leur issue.</template>
            </PageHeader>
        </template>

        <!-- Onglets avec totaux -->
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4" role="tablist" aria-label="Statut des paiements">
            <button
                v-for="item in TABS"
                :key="item.key"
                type="button"
                role="tab"
                :aria-selected="tab === item.key"
                class="rounded-2xl bg-white px-[18px] py-4 text-left transition-shadow focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-900"
                :class="tab === item.key ? 'shadow-[0_0_0_2px_var(--color-slate-900)]' : 'shadow-[0_0_0_1px_var(--color-slate-200)] hover:shadow-[0_0_0_1px_var(--color-slate-300)]'"
                @click="selectTab(item.key)"
            >
                <span class="flex items-center gap-2 text-[13px] text-slate-600">
                    <span class="size-2 rounded-full" :class="item.tone" aria-hidden="true" />
                    {{ item.label }}
                </span>
                <span class="mt-2.5 block truncate text-[22px] font-semibold tracking-[-0.03em] tabular-nums text-slate-900">{{ money(summary[item.key]?.amount ?? 0) }}</span>
                <span class="block text-xs tabular-nums text-slate-500">{{ summary[item.key]?.count ?? 0 }} paiement{{ (summary[item.key]?.count ?? 0) > 1 ? 's' : '' }}</span>
            </button>
        </div>

        <div class="mt-5 overflow-hidden rounded-2xl bg-white shadow-[0_0_0_1px_var(--color-slate-200)]" :class="{ 'opacity-60': loading }">
            <div class="border-b border-slate-100 px-4 py-3">
                <input v-model="search" type="search" :class="[inputClass, 'sm:max-w-sm']" placeholder="Client ou référence de la demande…" aria-label="Rechercher un paiement" />
            </div>
            <div class="divide-y divide-slate-100">
                <div v-for="row in payments.data" :key="row.id" class="flex flex-wrap items-center justify-between gap-3 px-5 py-4 hover:bg-slate-50">
                    <Link :href="route('asaci-requests.show', row.request_id)" class="min-w-0 flex-1">
                        <span class="block text-sm font-medium text-slate-900">{{ row.client ?? '—' }}</span>
                        <span class="block text-xs text-slate-500">
                            {{ [row.label, row.company, row.producer].filter(Boolean).join(' · ') }}
                        </span>
                    </Link>
                    <span class="hidden text-right md:block">
                        <span class="block text-xs text-slate-500">{{ dateOf(row)[0] }}</span>
                        <span class="block text-sm tabular-nums text-slate-700">{{ formatDate(dateOf(row)[1]) }}</span>
                    </span>
                    <span class="flex items-center gap-4">
                        <span class="text-sm font-medium tabular-nums text-slate-900">{{ money(row.amount) }}</span>
                        <span class="text-right">
                            <span class="inline-block rounded-full px-2.5 py-0.5 text-xs font-medium" :class="STATUS_TONES[row.status]">{{ row.status_label }}</span>
                            <span v-if="row.asaci_status && row.status === 'failed'" class="block text-xs text-slate-500">ASAPay : {{ row.asaci_status }}</span>
                        </span>
                        <button v-if="row.link" type="button" :class="[secondaryButton, '!min-h-0 px-2.5 py-1 text-xs']" @click="copyLink(row)">
                            {{ copied === row.id ? 'Copié' : 'Copier le lien' }}
                        </button>
                    </span>
                </div>
                <div v-if="!payments.data.length" class="px-5 py-10 text-center">
                    <p class="text-sm font-medium text-slate-900">Aucun paiement</p>
                    <p class="mt-1 text-sm text-slate-500">Un paiement apparaît ici dès que le lien ASAPay est généré pour le client.</p>
                </div>
            </div>
            <Paginator v-if="payments.total > 0" :paginator="payments" :query-params="query" />
        </div>
    </DashboardLayout>
</template>
