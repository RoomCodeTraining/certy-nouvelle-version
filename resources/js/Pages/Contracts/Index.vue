<script setup>
import { Link, router } from '@inertiajs/vue3';
import { computed } from 'vue';
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import DataTable from '@/Components/DataTable.vue';
import DataTableAction from '@/Components/DataTableAction.vue';
import TableFilters from '@/Components/TableFilters.vue';
import Paginator from '@/Components/Paginator.vue';
import EmptyState from '@/Components/EmptyState.vue';
import { route } from '@/route';
import {
    contractTypeLabel,
    contractDealTypeLabel,
    contractDealTypeBadgeClass,
} from '@/utils/contractTypes';
import { contractStatusLabel, contractStatusBadgeClass } from '@/utils/contractStatus';
import { formatDate } from '@/utils/formatDate';
import { expiresSoon } from '@/utils/expiresSoon';
import { useConfirm } from '@/Composables/useConfirm';

const props = defineProps({
    contracts: Object,
    filters: Object,
    draft_count: { type: Number, default: 0 },
});

const breadcrumbs = [
    { label: 'Tableau de bord', href: '/dashboard' },
    { label: 'Contrats' },
];

/** Référence contrat : CA- + 11 caractères alphanumériques majuscules. */
function contractReference(row) {
    return row.reference ?? '—';
}

/** Montants par garantie (rc, dr, tp, optionnelles) */
function getGuaranteeAmounts(row) {
    const amounts = [];
    const rc = Number(row.rc_amount ?? 0);
    const dr = Number(row.defence_appeal_amount ?? 0);
    const tp = Number(row.person_transport_amount ?? 0);
    if (rc > 0) amounts.push(rc);
    if (dr > 0) amounts.push(dr);
    if (tp > 0) amounts.push(tp);
    const optional = row.metadata?.optional_guarantees ?? [];
    let optSum = 0;
    optional.forEach((g) => {
        const amt = Number(g?.amount ?? 0);
        if (amt > 0) { amounts.push(amt); optSum += amt; }
    });
    const optTotal = Number(row.optional_guarantees_amount ?? 0);
    if (optTotal > 0 && optSum === 0) amounts.push(optTotal);
    else if (optTotal > optSum) amounts.push(optTotal - optSum);
    return amounts;
}

/** Montant réduit pour une garantie (chaque réduction s'applique à chaque garantie) */
function amountAfterReduction(amount, totalGuarantees, row) {
    if (totalGuarantees <= 0) return amount;
    const totalPct = Number(row.reduction_bns ?? 0) + Number(row.reduction_on_commission ?? 0)
        + Number(row.reduction_on_profession_percent ?? 0);
    const profFixed = Number(row.reduction_on_profession_amount_stored ?? row.reduction_on_profession_amount ?? 0);
    let reduced = amount;
    if (totalPct > 0) reduced = Math.max(0, amount - Math.round((amount * totalPct) / 100));
    if (profFixed > 0) {
        const share = Math.round((amount / totalGuarantees) * profFixed);
        reduced = Math.max(0, reduced - share);
    }
    return reduced;
}

/** Prime nette : backend (aligné fiche/PDF) ou calcul frontend */
function primeNette(row) {
    const fromBackend = row.prime_nette;
    if (fromBackend != null && Number(fromBackend) >= 0) return Number(fromBackend);
    const amounts = getGuaranteeAmounts(row);
    const total = amounts.reduce((s, a) => s + a, 0);
    if (total <= 0) return null;
    const sum = amounts.reduce((s, a) => s + amountAfterReduction(a, total, row), 0);
    return sum > 0 ? sum : null;
}

/** Prime TTC : backend (aligné fiche/PDF) ou calcul frontend */
function primeTtc(row) {
    const fromBackend = row.prime_ttc ?? row.total_amount;
    if (fromBackend != null && Number(fromBackend) > 0) return Number(fromBackend);
    const pn = primeNette(row) ?? 0;
    const reductionOther = Number(row.reduction_amount ?? 0);
    const montantApresReduction = Math.max(0, pn - reductionOther);
    const taxesAmount = Math.round((montantApresReduction + (row.accessory_amount ?? 0)) * 0.145);
    return montantApresReduction
        + (row.accessory_amount ?? 0)
        + taxesAmount
        + (row.fga_amount ?? 0)
        + (row.cedeao_amount ?? 0)
        + (row.cp_amount ?? 0);
}

const columns = [
    { key: 'created_at', label: 'Date de création', sortKey: 'created_at', getValue: (row) => formatDate(row.created_at) },
    {
        key: 'reference',
        label: 'Référence',
        sortKey: 'reference',
        type: 'link',
        getValue: (row) => contractReference(row),
        href: (row) => route('contracts.show', row.id),
    },
    {
        key: 'deal_type',
        label: 'Affaire',
        type: 'badge',
        getValue: (row) => contractDealTypeLabel(row),
        getBadgeClass: (row) => contractDealTypeBadgeClass(row),
        cellClass: 'whitespace-nowrap',
    },
    {
        key: 'vehicle',
        label: 'Véhicule',
        getValue: (row) => row.vehicle?.registration_number
            ?? [row.vehicle?.brand?.name, row.vehicle?.model?.name].filter(Boolean).join(' ')
            ?? '—',
    },
    { key: 'owner', label: 'Propriétaire', getValue: (row) => row.client?.owner?.name ?? '—' },
    { key: 'contract_type', label: 'Type', getValue: (row) => contractTypeLabel(row.contract_type) },
    { key: 'start_date', label: 'Date début', sortKey: 'start_date', getValue: (row) => formatDate(row.start_date) },
    { key: 'end_date', label: 'Date fin', sortKey: 'end_date', getValue: (row) => {
        const d = formatDate(row.end_date);
        return expiresSoon(row.end_date, row.status) ? `${d} (proche)` : d;
    }},
    {
        key: 'prime_ttc',
        label: 'Prime TTC',
        sortKey: 'total_amount',
        getValue: (row) => {
            const val = primeTtc(row);
            return val > 0 ? Number(val).toLocaleString('fr-FR') + ' FCFA' : '—';
        },
        class: 'text-right',
        cellClass: 'tabular-nums text-right',
    },
    {
        key: 'status',
        label: 'Statut',
        sortKey: 'status',
        type: 'badge',
        getValue: (row) => contractStatusLabel(row.status),
        getBadgeClass: (row) => contractStatusBadgeClass(row.status),
    },
];

const dealScope = computed(() => props.filters?.deal_scope ?? '');

const scopedDealScopes = ['new', 'endorsement', 'renewal'];

const listTitle = computed(() => {
    if (dealScope.value === 'new') {
        return 'Contrats · Nouvelles affaires';
    }
    if (dealScope.value === 'endorsement') {
        return 'Contrats · Avenants';
    }
    if (dealScope.value === 'renewal') {
        return 'Contrats · Renouvellements';
    }
    return 'Contrats';
});

/** Onglets : préserve tri / pagination courants. */
function scopeTabHref(scope) {
    const p = new URLSearchParams();
    if (scope === 'new' || scope === 'endorsement' || scope === 'renewal') {
        p.set('deal_scope', scope);
    }
    if (props.filters?.sort) {
        p.set('sort', props.filters.sort);
    }
    if (props.filters?.order) {
        p.set('order', props.filters.order);
    }
    if (props.contracts?.per_page) {
        p.set('per_page', String(props.contracts.per_page));
    }
    const qs = p.toString();
    return qs ? `/contracts?${qs}` : '/contracts';
}

const filtersResetHref = computed(() => {
    const ds = dealScope.value;
    if (scopedDealScopes.includes(ds)) {
        return `/contracts?deal_scope=${ds}`;
    }
    return '/contracts';
});

const draftContractsHref = computed(() => {
    const p = new URLSearchParams();
    p.set('status', 'draft');
    if (scopedDealScopes.includes(dealScope.value)) {
        p.set('deal_scope', dealScope.value);
    }
    return `${route('contracts.index')}?${p.toString()}`;
});

const queryParams = computed(() => {
    const q = {
        search: props.filters?.search ?? '',
        status: props.filters?.status ?? '',
        per_page: props.contracts?.per_page ?? 25,
        date_from: props.filters?.date_from ?? '',
        date_to: props.filters?.date_to ?? '',
        sort: props.filters?.sort ?? 'created_at',
        order: props.filters?.order ?? 'desc',
    };
    if (scopedDealScopes.includes(dealScope.value)) {
        q.deal_scope = dealScope.value;
    }
    return q;
});

/** URL d'export Excel avec les filtres courants (sans per_page). */
const exportExcelUrl = computed(() => {
    const base = route('contracts.export');
    const params = new URLSearchParams();
    if (props.filters?.search) params.set('search', props.filters.search);
    if (props.filters?.status) params.set('status', props.filters.status);
    if (props.filters?.deal_scope) params.set('deal_scope', props.filters.deal_scope);
    if (props.filters?.date_from) params.set('date_from', props.filters.date_from);
    if (props.filters?.date_to) params.set('date_to', props.filters.date_to);
    const qs = params.toString();
    return qs ? `${base}?${qs}` : base;
});

const hasActiveFilters = computed(() => !!(
    props.filters?.search || props.filters?.status || props.filters?.date_from || props.filters?.date_to
));

function statusLabelFor(status) {
    return contractStatusLabel(status);
}
function canEdit(row) {
    return row.status === 'draft';
}
/** Un avenant ne se renouvelle pas : c'est son contrat d'origine qui se renouvelle. */
function canRenew(row) {
    return row.status !== 'draft' && !row.endorsement_type;
}
function canCancel(row) {
    return !row.asaci_id && ['draft', 'validated', 'active'].includes(row.status);
}
const { confirm: confirmDialog } = useConfirm();
function cancel(contract, label) {
    confirmDialog({
        title: 'Annuler le contrat',
        message: `Voulez-vous annuler le contrat « ${label} » ? Cette action est irréversible et changera le statut en « Annulé ».`,
        confirmLabel: 'Annuler le contrat',
        variant: 'danger',
    }).then((ok) => {
        if (ok) router.post(route('contracts.cancel', contract.id));
    });
}
</script>

<template>
    <DashboardLayout>
        <template #header>
            <PageHeader :breadcrumbs="breadcrumbs" :title="listTitle">
                <template #actions>
                    <a
                        :href="exportExcelUrl"
                        class="inline-flex items-center justify-center gap-2 w-full sm:w-auto min-h-[44px] sm:min-h-0 px-4 py-3 sm:py-2 rounded-xl sm:rounded-lg border border-slate-200 text-slate-700 text-sm font-medium hover:bg-slate-50"
                        target="_blank"
                        rel="noopener noreferrer"
                        download
                    >
                        Exporter Excel
                    </a>
                    <Link
                        :href="route('contracts.endorse.select')"
                        class="inline-flex items-center justify-center w-full sm:w-auto min-h-[44px] sm:min-h-0 px-4 py-3 sm:py-2 rounded-xl sm:rounded-lg border border-slate-200 text-slate-700 text-sm font-medium hover:bg-slate-50"
                    >
                        Nouvel avenant
                    </Link>
                    <Link
                        :href="route('contracts.create')"
                        class="inline-flex items-center justify-center w-full sm:w-auto min-h-[44px] sm:min-h-0 px-4 py-3 sm:py-2 bg-slate-900 text-white text-sm font-medium rounded-xl sm:rounded-lg hover:bg-slate-800"
                    >
                        Nouvelle affaire
                    </Link>
                </template>
            </PageHeader>
        </template>

        <div class="flex flex-wrap gap-2 mb-4">
            <Link
                :href="scopeTabHref('')"
                class="inline-flex items-center justify-center min-h-[40px] px-3 py-2 rounded-lg text-sm font-medium transition-colors"
                :class="
                    dealScope === ''
                        ? 'bg-slate-900 text-white'
                        : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-50'
                "
            >
                Tous les contrats
            </Link>
            <Link
                :href="scopeTabHref('new')"
                class="inline-flex items-center justify-center min-h-[40px] px-3 py-2 rounded-lg text-sm font-medium transition-colors"
                :class="
                    dealScope === 'new'
                        ? 'bg-slate-900 text-white'
                        : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-50'
                "
            >
                Nouvelles affaires
            </Link>
            <Link
                :href="scopeTabHref('endorsement')"
                class="inline-flex items-center justify-center min-h-[40px] px-3 py-2 rounded-lg text-sm font-medium transition-colors"
                :class="
                    dealScope === 'endorsement'
                        ? 'bg-slate-900 text-white'
                        : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-50'
                "
            >
                Avenants
            </Link>
            <Link
                :href="scopeTabHref('renewal')"
                class="inline-flex items-center justify-center min-h-[40px] px-3 py-2 rounded-lg text-sm font-medium transition-colors"
                :class="
                    dealScope === 'renewal'
                        ? 'bg-slate-900 text-white'
                        : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-50'
                "
            >
                Renouvellements
            </Link>
        </div>

        <TableFilters
            action="/contracts"
            :reset-href="filtersResetHref"
            :has-active-filters="hasActiveFilters"
        >
            <input
                type="search"
                name="search"
                :value="filters?.search"
                placeholder="Rechercher (réf., type, client, compagnie, immat)..."
                class="rounded-lg border border-slate-200 px-3 py-2 text-sm w-full sm:w-72 focus:border-slate-400 focus:ring-1 focus:ring-slate-400 focus:outline-none"
            />
            <Link
                v-if="draft_count > 0"
                :href="draftContractsHref"
                class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg border border-amber-200 bg-amber-50 text-amber-800 text-sm font-medium hover:bg-amber-100"
            >
                Brouillons ({{ draft_count }})
            </Link>
            <select name="status" class="rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-slate-400 focus:ring-1 focus:ring-slate-400 focus:outline-none">
                <option value="">Tous les statuts</option>
                <option value="draft" :selected="filters?.status === 'draft'">Brouillon</option>
                <option value="validated" :selected="filters?.status === 'validated'">Validé</option>
                <option value="active" :selected="filters?.status === 'active'">Actif</option>
                <option value="cancelled" :selected="filters?.status === 'cancelled'">Annulé</option>
                <option value="suspended" :selected="filters?.status === 'suspended'">Suspendu</option>
                <option value="expired" :selected="filters?.status === 'expired'">Expiré</option>
            </select>
            <div class="flex items-center gap-2">
                <label class="text-sm text-slate-600 whitespace-nowrap">Période</label>
                <input
                    type="date"
                    name="date_from"
                    :value="filters?.date_from"
                    placeholder="Du"
                    class="rounded-lg border border-slate-200 px-3 py-2 text-sm w-full sm:w-36 focus:border-slate-400 focus:ring-1 focus:ring-slate-400 focus:outline-none"
                    title="Date de début de période"
                />
                <span class="text-slate-400">→</span>
                <input
                    type="date"
                    name="date_to"
                    :value="filters?.date_to"
                    placeholder="Au"
                    class="rounded-lg border border-slate-200 px-3 py-2 text-sm w-full sm:w-36 focus:border-slate-400 focus:ring-1 focus:ring-slate-400 focus:outline-none"
                    title="Date de fin de période"
                />
            </div>
            <input type="hidden" name="per_page" :value="contracts?.per_page ?? 25" />
            <input type="hidden" name="sort" :value="filters?.sort ?? 'created_at'" />
            <input type="hidden" name="order" :value="filters?.order ?? 'desc'" />
            <input
                v-if="scopedDealScopes.includes(dealScope)"
                type="hidden"
                name="deal_scope"
                :value="dealScope"
            />
        </TableFilters>

        <div class="rounded-xl border border-slate-200 bg-white overflow-hidden">
            <!-- Mobile : liste en cartes -->
            <div class="md:hidden divide-y divide-slate-100">
                <div
                    v-for="row in (contracts?.data ?? [])"
                    :key="row.id"
                    :class="['p-4', expiresSoon(row.end_date, row.status) ? 'bg-amber-50/80 border-l-4 border-amber-400' : '']"
                >
                    <Link :href="route('contracts.show', row.id)" class="block active:bg-slate-50/80 rounded-lg -m-2 p-2 transition-colors">
                        <div class="flex items-start justify-between gap-2">
                            <p class="font-mono text-sm font-medium text-slate-900">{{ contractReference(row) }}</p>
                            <span
                                class="inline-flex shrink-0 items-center rounded-full px-2.5 py-0.5 text-xs font-medium whitespace-nowrap"
                                :class="contractDealTypeBadgeClass(row)"
                            >
                                {{ contractDealTypeLabel(row) }}
                            </span>
                        </div>
                        <p class="text-sm text-slate-700 mt-0.5">{{ contractTypeLabel(row.contract_type) }}</p>
                        <p class="text-xs text-slate-500 mt-1">{{ row.vehicle?.registration_number || [row.vehicle?.brand?.name, row.vehicle?.model?.name].filter(Boolean).join(' ') || '—' }}</p>
                        <p v-if="row.client?.owner?.name" class="text-xs text-slate-500 mt-0.5">Propriétaire : {{ row.client.owner.name }}</p>
                        <p class="text-xs text-slate-500 mt-0.5">
                            {{ formatDate(row.start_date) }} → {{ formatDate(row.end_date) }}
                            <span v-if="expiresSoon(row.end_date, row.status)" class="ml-1 inline-flex px-1.5 py-0.5 rounded text-amber-700 bg-amber-200/80 text-xs font-medium">Échéance proche</span>
                        </p>
                        <div class="flex items-center justify-between gap-2 mt-2">
                            <span
                                class="inline-flex px-2.5 py-0.5 rounded-full text-xs font-medium"
                                :class="contractStatusBadgeClass(row.status)"
                            >
                                {{ statusLabelFor(row.status) }}
                            </span>
                            <div class="text-right text-sm tabular-nums">
                                <div v-if="primeNette(row) != null" class="text-slate-600">
                                    Nette : {{ Number(primeNette(row)).toLocaleString('fr-FR') }} FCFA
                                </div>
                                <div class="font-medium text-slate-900">
                                    {{ primeTtc(row) > 0 ? Number(primeTtc(row)).toLocaleString('fr-FR') + ' FCFA (TTC)' : '—' }}
                                </div>
                            </div>
                        </div>
                    </Link>
                    <div class="flex flex-wrap gap-2 mt-2 pt-2 border-t border-slate-100">
                        <DataTableAction label="Voir" :to="route('contracts.show', row.id)" icon="eye" />
                        <DataTableAction label="PDF" :href="route('contracts.pdf', row.id)" icon="download" external />
                        <DataTableAction v-if="canRenew(row)" label="Renouveler" :to="route('contracts.renew', row.id)" icon="refresh" />
                        <DataTableAction v-if="canEdit(row)" label="Modifier" :to="route('contracts.edit', row.id)" icon="edit" />
                        <DataTableAction
                            v-if="canCancel(row)"
                            label="Annuler"
                            variant="warning"
                            icon="x"
                            @click="cancel(row, (contractReference(row) + ' – ' + (contractTypeLabel(row.contract_type) || '') + ' ' + (row.company?.name || '')))"
                        />
                    </div>
                </div>
                <EmptyState
                    v-if="!(contracts?.data?.length)"
                    title="Aucun contrat"
                    description="Commencez par une nouvelle affaire."
                    cta-label="Créer un contrat"
                    :cta-href="route('contracts.create')"
                    icon="credit"
                />
            </div>

            <!-- Desktop : tableau -->
            <div class="hidden md:block overflow-hidden">
                <DataTable
                    :data="contracts.data ?? []"
                    :columns="columns"
                    row-key="id"
                    :row-class="(row) => expiresSoon(row.end_date, row.status) ? 'bg-amber-50/80' : ''"
                    sort-base-url="/contracts"
                    :sort-key="filters?.sort ?? 'created_at'"
                    :sort-order="filters?.order ?? 'desc'"
                    :sort-query-params="queryParams"
                >
                    <template #actions="{ row }">
                        <DataTableAction label="Voir le détail" :to="route('contracts.show', row.id)" icon="eye" />
                        <DataTableAction label="Télécharger le contrat (PDF)" :href="route('contracts.pdf', row.id)" icon="download" external />
                        <DataTableAction v-if="canRenew(row)" label="Renouveler" :to="route('contracts.renew', row.id)" icon="refresh" />
                        <DataTableAction v-if="canEdit(row)" label="Modifier" :to="route('contracts.edit', row.id)" icon="edit" />
                        <DataTableAction
                            v-if="canCancel(row)"
                            label="Annuler le contrat"
                            variant="warning"
                            icon="x"
                            @click="cancel(row, (contractReference(row) + ' – ' + (contractTypeLabel(row.contract_type) || '') + ' ' + (row.company?.name || '')))"
                        />
                    </template>
                    <template #empty>
                        <EmptyState
                            title="Aucun contrat"
                            description="Commencez par une nouvelle affaire."
                            cta-label="Créer un contrat"
                            :cta-href="route('contracts.create')"
                            icon="credit"
                        />
                    </template>
                </DataTable>
            </div>
            <Paginator
                v-if="contracts"
                :paginator="contracts"
                :query-params="queryParams"
            />
        </div>
    </DashboardLayout>
</template>
