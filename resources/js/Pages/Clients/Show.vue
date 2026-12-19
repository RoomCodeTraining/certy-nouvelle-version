<script setup>
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Icon from '@/Components/Icon.vue';
import Avatar from '@/Components/Avatar.vue';
import CompanyLogo from '@/Components/CompanyLogo.vue';
import StatusDot from '@/Components/StatusDot.vue';
import DetailHero from '@/Components/Detail/DetailHero.vue';
import DetailSection from '@/Components/Detail/DetailSection.vue';
import { route } from '@/route';
import { contractTypeLabel } from '@/utils/contractTypes';
import { contractStatusLabel, contractStatusTone } from '@/utils/contractStatus';
import { formatDate } from '@/utils/formatDate';
import { daysUntilExpiry, expiresSoon } from '@/utils/expiresSoon';
import { primaryButton, secondaryButton } from '@/utils/asaci';

const props = defineProps({
    client: Object,
});

const breadcrumbs = [
    { label: 'Tableau de bord', href: '/dashboard' },
    { label: 'Clients', href: '/clients' },
    { label: props.client?.full_name ?? 'Fiche client' },
];

const fcfa = (value) => `${Number(value ?? 0).toLocaleString('fr-FR')} FCFA`;

const typeAssureLabel = computed(() => {
    const t = props.client?.type_assure;
    if (t === 'TAPP') return 'Personne physique';
    if (t === 'TAPM') return 'Personne morale';
    return null;
});

const vehicles = computed(() => props.client?.vehicles ?? []);
const contracts = computed(() =>
    [...(props.client?.contracts ?? [])].sort((a, b) => String(b.start_date ?? '').localeCompare(String(a.start_date ?? ''))),
);
const liveContracts = computed(() => contracts.value.filter((c) => ['active', 'validated'].includes(c.status)));
const totalPremiums = computed(() =>
    contracts.value.filter((c) => c.status !== 'cancelled').reduce((sum, c) => sum + Number(c.total_amount ?? 0), 0),
);
/** Prochaine échéance parmi les contrats en cours. */
const nextExpiry = computed(() => {
    const upcoming = liveContracts.value
        .map((c) => ({ contract: c, days: daysUntilExpiry(c.end_date) }))
        .filter((item) => item.days != null && item.days >= 0)
        .sort((a, b) => a.days - b.days);
    return upcoming[0] ?? null;
});

function contractsForVehicle(vehicleId) {
    return contracts.value.filter((c) => c.vehicle_id === vehicleId);
}
/** Contrat le plus pertinent d'un véhicule : en cours d'abord, sinon le plus récent. */
function currentContract(vehicleId) {
    const list = contractsForVehicle(vehicleId);
    return list.find((c) => ['active', 'validated'].includes(c.status)) ?? list[0] ?? null;
}
function vehicleName(v) {
    return [v?.brand?.name, v?.model?.name].filter(Boolean).join(' ') || 'Véhicule';
}

const contactItems = computed(() => {
    const c = props.client ?? {};
    return [
        { icon: 'phone', label: 'Téléphone', value: c.phone, href: c.phone ? `tel:${c.phone.replace(/\s+/g, '')}` : null },
        { icon: 'mail', label: 'E-mail', value: c.email, href: c.email ? `mailto:${c.email}` : null },
        { icon: 'mapPin', label: 'Adresse', value: c.address },
        { icon: 'mail', label: 'Adresse postale', value: c.postal_address },
        { icon: 'briefcase', label: 'Profession', value: c.profession?.name },
        { icon: 'user', label: 'Type assuré', value: typeAssureLabel.value },
    ];
});
const filledContacts = computed(() => contactItems.value.filter((item) => item.value));
const missingContacts = computed(() => contactItems.value.filter((item) => !item.value));
</script>

<template>
    <DashboardLayout>
        <template #header>
            <PageHeader :breadcrumbs="breadcrumbs" crumbs-only />
        </template>

        <div class="space-y-6">
            <DetailHero :title="client?.full_name ?? 'Fiche client'">
                <template #media>
                    <Avatar :name="client?.full_name" :size="56" />
                </template>
                <template #eyebrow>
                    <span
                        class="inline-flex items-center gap-1.5 h-6 px-2 rounded-md bg-white text-xs font-medium text-slate-700 shadow-[0_0_0_1px_var(--color-slate-200)]"
                    >
                        <Icon name="user" :size="12" class="text-slate-400" /> Client
                    </span>
                    <span v-if="client?.reference" class="font-mono text-xs text-slate-500">{{ client.reference }}</span>
                    <StatusDot v-if="liveContracts.length" label="Assuré en cours" tone="ok" />
                    <StatusDot v-else-if="contracts.length" label="Aucun contrat en cours" tone="off" />
                </template>
                <template #subtitle>
                    <span v-if="client?.profession?.name">{{ client.profession.name }}</span>
                    <span v-if="client?.profession?.name && typeAssureLabel" class="text-slate-300" aria-hidden="true">·</span>
                    <span v-if="typeAssureLabel">{{ typeAssureLabel }}</span>
                    <span v-if="!client?.profession?.name && !typeAssureLabel && client?.created_at" class="text-slate-500">
                        Client depuis le {{ formatDate(client.created_at) }}
                    </span>
                </template>
                <template #actions>
                    <Link :href="route('clients.edit', client.id)" :class="secondaryButton">
                        <Icon name="pen" :size="15" /> Modifier
                    </Link>
                    <Link :href="route('vehicles.create.for_client', client.id)" :class="secondaryButton">
                        <Icon name="car" :size="15" /> Ajouter un véhicule
                    </Link>
                    <Link :href="route('contracts.create')" :class="primaryButton">
                        <Icon name="plus" :size="15" /> Nouvelle affaire
                    </Link>
                </template>
                <template #facts>
                    <div>
                        <dt class="text-xs text-slate-500">Contrats en cours</dt>
                        <dd class="mt-1 text-[22px] leading-7 font-semibold tracking-[-0.02em] text-slate-900 tabular-nums">
                            {{ liveContracts.length }}
                            <span class="text-sm font-medium text-slate-400">/ {{ contracts.length }}</span>
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-slate-500">Véhicules</dt>
                        <dd class="mt-1 text-[22px] leading-7 font-semibold tracking-[-0.02em] text-slate-900 tabular-nums">
                            {{ vehicles.length }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-slate-500">Primes cumulées</dt>
                        <dd class="mt-1 text-[22px] leading-7 font-semibold tracking-[-0.02em] text-slate-900 tabular-nums">
                            {{ totalPremiums.toLocaleString('fr-FR') }}
                            <span class="text-sm font-medium text-slate-400">FCFA</span>
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-slate-500">Prochaine échéance</dt>
                        <dd v-if="nextExpiry" class="mt-1">
                            <Link
                                :href="route('contracts.show', nextExpiry.contract.id)"
                                class="text-[22px] leading-7 font-semibold tracking-[-0.02em] tabular-nums hover:underline"
                                :class="nextExpiry.days <= 30 ? 'text-amber-700' : 'text-slate-900'"
                            >
                                {{ formatDate(nextExpiry.contract.end_date) }}
                            </Link>
                            <p class="text-xs" :class="nextExpiry.days <= 30 ? 'text-amber-700' : 'text-slate-500'">
                                {{ nextExpiry.days === 0 ? "Aujourd'hui" : `Dans ${nextExpiry.days} j` }}
                            </p>
                        </dd>
                        <dd v-else class="mt-1 text-[22px] leading-7 font-semibold text-slate-300">—</dd>
                    </div>
                </template>
            </DetailHero>

            <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 items-start">
                <div class="lg:col-span-2 space-y-6 min-w-0">
                    <!-- Véhicules -->
                    <DetailSection
                        title="Véhicules"
                        icon="car"
                        :description="vehicles.length ? `${vehicles.length} véhicule${vehicles.length > 1 ? 's' : ''} au nom du client` : ''"
                    >
                        <template #actions>
                            <Link
                                :href="route('vehicles.create.for_client', client.id)"
                                class="inline-flex items-center gap-1.5 text-sm font-medium text-slate-600 hover:text-slate-900"
                            >
                                <Icon name="plus" :size="15" /> Ajouter
                            </Link>
                        </template>
                        <div v-if="!vehicles.length" class="rounded-xl border border-dashed border-slate-200 px-6 py-8 text-center">
                            <span class="mx-auto w-10 h-10 rounded-full grid place-items-center bg-slate-100 text-slate-500">
                                <Icon name="car" :size="18" />
                            </span>
                            <p class="mt-3 text-sm text-slate-600">Aucun véhicule enregistré pour ce client.</p>
                            <Link :href="route('vehicles.create.for_client', client.id)" :class="secondaryButton" class="mt-4">
                                <Icon name="plus" :size="15" /> Ajouter un véhicule
                            </Link>
                        </div>
                        <div v-else class="grid sm:grid-cols-2 gap-3">
                            <Link
                                v-for="v in vehicles"
                                :key="v.id"
                                :href="route('vehicles.show', v.id)"
                                class="group rounded-xl p-4 shadow-[inset_0_0_0_1px_var(--color-slate-200)] hover:bg-slate-50/70 transition-colors"
                            >
                                <div class="flex items-center gap-3">
                                    <span class="w-10 h-10 shrink-0 rounded-full grid place-items-center bg-slate-900 text-white">
                                        <Icon name="car" :size="18" />
                                    </span>
                                    <div class="min-w-0 flex-1">
                                        <p class="text-[15px] font-semibold text-slate-900 truncate">{{ vehicleName(v) }}</p>
                                        <p class="text-xs text-slate-500 truncate">
                                            {{ v.energy_source?.name ?? 'Énergie non renseignée' }}
                                        </p>
                                    </div>
                                    <Icon name="chevronRight" :size="16" class="text-slate-300 group-hover:text-slate-900" />
                                </div>
                                <div class="mt-3 flex items-center justify-between gap-2">
                                    <span
                                        v-if="v.registration_number"
                                        class="inline-flex items-center h-6 px-2 rounded-md border border-slate-300 bg-white font-mono text-xs font-medium text-slate-800 shadow-[0_1px_0_rgba(0,0,0,0.04)]"
                                        >{{ v.registration_number }}</span
                                    >
                                    <span v-else class="text-xs text-slate-400">Sans immatriculation</span>
                                    <StatusDot
                                        v-if="currentContract(v.id)"
                                        :label="contractStatusLabel(currentContract(v.id).status)"
                                        :tone="contractStatusTone(currentContract(v.id).status)"
                                    />
                                    <span v-else class="text-xs text-slate-400">Non assuré</span>
                                </div>
                            </Link>
                        </div>
                    </DetailSection>

                    <!-- Contrats -->
                    <DetailSection
                        title="Contrats"
                        icon="files"
                        :description="contracts.length ? `${contracts.length} contrat${contracts.length > 1 ? 's' : ''}, du plus récent au plus ancien` : ''"
                        :flush="contracts.length > 0"
                    >
                        <p v-if="!contracts.length" class="text-sm text-slate-500">
                            Aucun contrat. Les contrats apparaissent ici une fois créés pour un véhicule de ce client.
                        </p>
                        <ul v-else class="divide-y divide-slate-100">
                            <li v-for="c in contracts" :key="c.id">
                                <Link
                                    :href="route('contracts.show', c.id)"
                                    class="group flex items-center gap-3 px-5 sm:px-6 py-3.5 hover:bg-slate-50/70 transition-colors"
                                >
                                    <CompanyLogo :name="c.company?.name ?? ''" :logo-url="c.company?.logo_url" :size="34" />
                                    <span class="flex-1 min-w-0">
                                        <span class="flex flex-wrap items-center gap-x-2 gap-y-0.5">
                                            <span class="font-mono text-sm font-medium text-slate-900">{{ c.reference ?? '—' }}</span>
                                            <span class="text-xs text-slate-500">{{ contractTypeLabel(c.contract_type) }}</span>
                                        </span>
                                        <span class="block text-[13px] text-slate-500 truncate">
                                            {{ vehicleName(c.vehicle) }}
                                            <template v-if="c.vehicle?.registration_number"> · {{ c.vehicle.registration_number }}</template>
                                            · {{ formatDate(c.start_date) }} →
                                            <span :class="expiresSoon(c.end_date, c.status) ? 'text-amber-700 font-medium' : ''">{{
                                                formatDate(c.end_date)
                                            }}</span>
                                        </span>
                                    </span>
                                    <span class="hidden sm:flex flex-col items-end gap-0.5 shrink-0">
                                        <span class="text-sm font-medium text-slate-900 tabular-nums">{{
                                            c.total_amount != null ? fcfa(c.total_amount) : '—'
                                        }}</span>
                                        <StatusDot :label="contractStatusLabel(c.status)" :tone="contractStatusTone(c.status)" />
                                    </span>
                                    <Icon name="chevronRight" :size="16" class="text-slate-300 group-hover:text-slate-900" />
                                </Link>
                            </li>
                        </ul>
                    </DetailSection>
                </div>

                <!-- Coordonnées -->
                <div class="space-y-6 lg:sticky lg:top-6 min-w-0">
                    <DetailSection title="Coordonnées" icon="user">
                        <ul v-if="filledContacts.length" class="space-y-3.5">
                            <li v-for="item in filledContacts" :key="item.label" class="flex items-start gap-3">
                                <span
                                    class="w-8 h-8 shrink-0 rounded-full grid place-items-center bg-slate-50 text-slate-500 shadow-[inset_0_0_0_1px_var(--color-slate-200)]"
                                >
                                    <Icon :name="item.icon" :size="14" />
                                </span>
                                <div class="min-w-0">
                                    <p class="text-xs text-slate-500">{{ item.label }}</p>
                                    <a
                                        v-if="item.href"
                                        :href="item.href"
                                        class="text-sm font-medium text-slate-900 hover:underline break-words"
                                        >{{ item.value }}</a
                                    >
                                    <p v-else class="text-sm font-medium text-slate-900 break-words">{{ item.value }}</p>
                                </div>
                            </li>
                        </ul>
                        <p
                            v-if="missingContacts.length"
                            class="text-xs text-slate-400 leading-relaxed"
                            :class="filledContacts.length ? 'mt-4 pt-4 border-t border-slate-100' : ''"
                        >
                            <span class="font-medium text-slate-500">Non renseigné&nbsp;:</span>
                            {{ missingContacts.map((item) => item.label).join(' · ') }}
                        </p>
                        <p v-if="client?.updated_at" class="mt-4 text-xs text-slate-400">
                            Fiche mise à jour le {{ formatDate(client.updated_at) }}
                        </p>
                    </DetailSection>
                </div>
            </div>
        </div>
    </DashboardLayout>
</template>
