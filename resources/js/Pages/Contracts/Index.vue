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
} from '@/utils/contractTypes';
import { contractStatusLabel } from '@/utils/contractStatus';
import { formatDate } from '@/utils/formatDate';
import { expiresSoon } from '@/utils/expiresSoon';
import { useConfirm } from '@/Composables/useConfirm';
import Icon from '@/Components/Icon.vue';
import CompanyLogo from '@/Components/CompanyLogo.vue';
import StatusDot from '@/Components/StatusDot.vue';
import { primaryButton, secondaryButton } from '@/utils/asaci';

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
    { key: 'client', label: 'Client', class: 'w-[26%]' },
    {
        key: 'reference',
        label: 'Référence',
        sortKey: 'reference',
        type: 'link',
        getValue: (row) => contractReference(row),
        href: (row) => route('contracts.show', row.id),
        cellClass: 'font-mono text-xs whitespace-nowrap',
    },
    { key: 'deal_type', label: 'Affaire', getValue: (row) => contractDealTypeLabel(row), cellClass: 'whitespace-nowrap' },
    { key: 'company', label: 'Compagnie' },
    { key: 'period', label: 'Période', sortKey: 'end_date', cellClass: 'whitespace-nowrap' },
    { key: 'created_at', label: 'Créé le', sortKey: 'created_at', getValue: (row) => formatDate(row.created_at), cellClass: 'whitespace-nowrap text-slate-600' },
    {
        key: 'prime_ttc',
        label: 'Prime TTC',
        sortKey: 'total_amount',
        getValue: (row) => {
            const val = primeTtc(row);
            return val > 0 ? Number(val).toLocaleString('fr-FR') : '—';
        },
        class: 'text-right',
        cellClass: 'tabular-nums text-right font-medium [&>span]:text-slate-900',
    },
    { key: 'status', label: 'Statut', sortKey: 'status', class: 'pl-5', cellClass: 'pl-5' },
];

const statusTones = { active: 'ok', validated: 'ok', draft: 'off', suspended: 'wait', cancelled: 'bad', expired: 'off' };

const avatarTones = [
    'bg-violet-100 text-violet-700',
    'bg-pink-100 text-pink-700',
    'bg-sky-100 text-sky-700',
    'bg-amber-100 text-amber-800',
    'bg-emerald-100 text-emerald-700',
    'bg-rose-100 text-rose-700',
    'bg-indigo-100 text-indigo-700',
];
function initials(name) {
    return (name || '?').split(/\s+/).filter(Boolean).slice(0, 2).map((part) => part[0]).join('').toUpperCase();
}
function avatarTone(name) {
    return avatarTones[[...(name || '')].reduce((sum, char) => sum + char.charCodeAt(0), 0) % avatarTones.length];
}
function vehicleLine(row) {
    return [[row.vehicle?.brand?.name, row.vehicle?.model?.name].filter(Boolean).join(' '), row.vehicle?.registration_number]
        .filter(Boolean)
        .join(' · ');
}

const tabs = [
    ['', 'Tous'],
    ['new', 'Nouvelles affaires'],
    ['endorsement', 'Avenants'],
    ['renewal', 'Renouvellements'],
];

const fieldClass =
    'h-9 rounded-[10px] border border-slate-200 bg-white px-3 text-[13px] text-slate-900 placeholder:text-slate-400 focus:border-slate-900 focus:ring-4 focus:ring-slate-900/5 focus:outline-none';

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
                <template #subtitle>
                    {{ (contracts?.total ?? 0).toLocaleString('fr-FR') }} contrat{{ (contracts?.total ?? 0) > 1 ? 's' : '' }}
                    <template v-if="hasActiveFilters"> correspondant aux filtres</template>
                </template>
                <template #actions>
                    <a :href="exportExcelUrl" :class="secondaryButton" target="_blank" rel="noopener noreferrer" download>
                        <Icon name="download" :size="15" />
                        Exporter
                    </a>
                    <Link :href="route('contracts.endorse.select')" :class="secondaryButton">
                        <Icon name="pen" :size="15" />
                        Nouvel avenant
                    </Link>
                    <Link :href="route('contracts.create')" :class="primaryButton">
                        <Icon name="plus" :size="15" :stroke="2" />
                        Nouvelle affaire
                    </Link>
                </template>
            </PageHeader>
        </template>

        <nav aria-label="Type d'affaire" class="mb-4 self-start max-w-full overflow-x-auto">
            <div class="inline-flex p-[3px] rounded-[11px] bg-slate-100">
                <Link
                    v-for="[scope, label] in tabs"
                    :key="scope"
                    :href="scopeTabHref(scope)"
                    class="h-8 px-3 inline-flex items-center rounded-lg text-[13px] whitespace-nowrap transition-colors"
                    :class="
                        dealScope === scope
                            ? 'bg-white text-slate-900 font-medium shadow-[0_1px_2px_rgba(0,0,0,0.08),0_0_0_1px_rgba(0,0,0,0.04)]'
                            : 'text-slate-600 hover:text-slate-900'
                    "
                    :aria-current="dealScope === scope ? 'page' : undefined"
                >
                    {{ label }}
                </Link>
            </div>
        </nav>

        <TableFilters action="/contracts" :reset-href="filtersResetHref" :has-active-filters="hasActiveFilters">
            <label class="relative w-full sm:w-80">
                <span class="sr-only">Rechercher un contrat</span>
                <Icon name="search" :size="15" class="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" />
                <input
                    type="search"
                    name="search"
                    :value="filters?.search"
                    placeholder="Référence, client, compagnie, immatriculation…"
                    :class="[fieldClass, 'w-full pl-9']"
                />
            </label>
            <select name="status" :class="fieldClass" aria-label="Statut">
                <option value="">Tous les statuts</option>
                <option value="draft" :selected="filters?.status === 'draft'">Brouillon</option>
                <option value="validated" :selected="filters?.status === 'validated'">Validé</option>
                <option value="active" :selected="filters?.status === 'active'">Actif</option>
                <option value="cancelled" :selected="filters?.status === 'cancelled'">Annulé</option>
                <option value="suspended" :selected="filters?.status === 'suspended'">Suspendu</option>
                <option value="expired" :selected="filters?.status === 'expired'">Expiré</option>
            </select>
            <div class="flex items-center gap-1.5">
                <input
                    type="date"
                    name="date_from"
                    :value="filters?.date_from"
                    :class="[fieldClass, 'w-full sm:w-[140px]']"
                    aria-label="Créés à partir du"
                />
                <span class="text-slate-400" aria-hidden="true">→</span>
                <input
                    type="date"
                    name="date_to"
                    :value="filters?.date_to"
                    :class="[fieldClass, 'w-full sm:w-[140px]']"
                    aria-label="Créés jusqu'au"
                />
            </div>
            <Link
                v-if="draft_count > 0"
                :href="draftContractsHref"
                class="inline-flex items-center gap-1.5 h-9 px-3 rounded-[10px] bg-amber-50 text-amber-800 text-[13px] font-medium hover:bg-amber-100"
            >
                Brouillons
                <span class="tabular-nums">{{ draft_count }}</span>
            </Link>
            <input type="hidden" name="per_page" :value="contracts?.per_page ?? 25" />
            <input type="hidden" name="sort" :value="filters?.sort ?? 'created_at'" />
            <input type="hidden" name="order" :value="filters?.order ?? 'desc'" />
            <input v-if="scopedDealScopes.includes(dealScope)" type="hidden" name="deal_scope" :value="dealScope" />
        </TableFilters>

        <div class="rounded-2xl bg-white shadow-[0_0_0_1px_var(--color-slate-200)] overflow-hidden">
            <!-- Mobile : une carte par contrat -->
            <ul class="md:hidden divide-y divide-slate-100">
                <li v-for="row in contracts?.data ?? []" :key="row.id" class="p-4">
                    <Link :href="route('contracts.show', row.id)" class="flex items-start gap-3">
                        <span
                            class="w-8 h-8 shrink-0 rounded-full grid place-items-center text-[11px] font-semibold"
                            :class="avatarTone(row.client?.full_name)"
                            >{{ initials(row.client?.full_name) }}</span
                        >
                        <span class="flex-1 min-w-0">
                            <span class="block text-sm font-medium truncate">{{ row.client?.full_name ?? '—' }}</span>
                            <span class="block text-xs text-slate-500 truncate">{{ vehicleLine(row) || '—' }}</span>
                            <span class="mt-1 block font-mono text-xs text-slate-500">{{ contractReference(row) }}</span>
                            <span class="mt-1.5 flex flex-wrap items-center gap-x-3 gap-y-1">
                                <StatusDot :label="statusLabelFor(row.status)" :tone="statusTones[row.status] ?? 'off'" />
                                <span class="text-xs" :class="expiresSoon(row.end_date, row.status) ? 'text-amber-700' : 'text-slate-500'">
                                    → {{ formatDate(row.end_date) }}
                                </span>
                                <span class="text-xs text-slate-500">Créé le {{ formatDate(row.created_at) }}</span>
                            </span>
                        </span>
                        <span class="text-sm font-medium tabular-nums whitespace-nowrap">
                            {{ primeTtc(row) > 0 ? Number(primeTtc(row)).toLocaleString('fr-FR') : '—' }}
                        </span>
                    </Link>
                    <div class="flex flex-wrap gap-1 mt-2 -ml-2">
                        <DataTableAction label="PDF" :href="route('contracts.pdf', row.id)" icon="download" external />
                        <DataTableAction v-if="canRenew(row)" label="Renouveler" :to="route('contracts.renew', row.id)" icon="refresh" />
                        <DataTableAction v-if="canEdit(row)" label="Modifier" :to="route('contracts.edit', row.id)" icon="edit" />
                        <DataTableAction
                            v-if="canCancel(row)"
                            label="Annuler"
                            variant="warning"
                            icon="x"
                            @click="cancel(row, contractReference(row) + ' – ' + (contractTypeLabel(row.contract_type) || '') + ' ' + (row.company?.name || ''))"
                        />
                    </div>
                </li>
                <li v-if="!contracts?.data?.length">
                    <EmptyState
                        title="Aucun contrat"
                        description="Commencez par une nouvelle affaire."
                        cta-label="Nouvelle affaire"
                        :cta-href="route('contracts.create')"
                        icon="credit"
                    />
                </li>
            </ul>

            <!-- Ordinateur : tableau -->
            <div class="hidden md:block">
                <DataTable
                    :data="contracts.data ?? []"
                    :columns="columns"
                    row-key="id"
                    sort-base-url="/contracts"
                    :sort-key="filters?.sort ?? 'created_at'"
                    :sort-order="filters?.order ?? 'desc'"
                    :sort-query-params="queryParams"
                >
                    <template #cell-client="{ row }">
                        <Link :href="route('contracts.show', row.id)" class="flex items-center gap-3 min-w-0">
                            <span
                                class="w-8 h-8 shrink-0 rounded-full grid place-items-center text-[11px] font-semibold"
                                :class="avatarTone(row.client?.full_name)"
                                >{{ initials(row.client?.full_name) }}</span
                            >
                            <span class="min-w-0">
                                <span class="block text-sm font-medium text-slate-900 truncate">{{ row.client?.full_name ?? '—' }}</span>
                                <span class="block text-xs text-slate-500 truncate">{{ vehicleLine(row) || '—' }}</span>
                            </span>
                        </Link>
                    </template>
                    <template #cell-company="{ row }">
                        <span v-if="row.company" class="inline-flex items-center gap-2 max-w-[180px]">
                            <CompanyLogo :name="row.company.name" :logo-url="row.company.logo_url" />
                            <span class="truncate text-slate-700">{{ row.company.name }}</span>
                        </span>
                        <span v-else class="text-slate-400">—</span>
                    </template>
                    <template #cell-period="{ row }">
                        <span class="text-slate-700">{{ formatDate(row.start_date) }}</span>
                        <span class="block text-xs" :class="expiresSoon(row.end_date, row.status) ? 'text-amber-700 font-medium' : 'text-slate-500'">
                            → {{ formatDate(row.end_date) }}<template v-if="expiresSoon(row.end_date, row.status)"> · bientôt</template>
                        </span>
                    </template>
                    <template #cell-status="{ row }">
                        <StatusDot :label="statusLabelFor(row.status)" :tone="statusTones[row.status] ?? 'off'" />
                    </template>
                    <template #actions="{ row }">
                        <DataTableAction label="Télécharger le contrat (PDF)" :href="route('contracts.pdf', row.id)" icon="download" external />
                        <DataTableAction v-if="canRenew(row)" label="Renouveler" :to="route('contracts.renew', row.id)" icon="refresh" />
                        <DataTableAction v-if="canEdit(row)" label="Modifier" :to="route('contracts.edit', row.id)" icon="edit" />
                        <DataTableAction
                            v-if="canCancel(row)"
                            label="Annuler le contrat"
                            variant="warning"
                            icon="x"
                            @click="cancel(row, contractReference(row) + ' – ' + (contractTypeLabel(row.contract_type) || '') + ' ' + (row.company?.name || ''))"
                        />
                    </template>
                    <template #empty>
                        <EmptyState
                            title="Aucun contrat"
                            description="Commencez par une nouvelle affaire."
                            cta-label="Nouvelle affaire"
                            :cta-href="route('contracts.create')"
                            icon="credit"
                        />
                    </template>
                </DataTable>
            </div>
            <Paginator v-if="contracts" :paginator="contracts" :query-params="queryParams" />
        </div>
    </DashboardLayout>
</template>
