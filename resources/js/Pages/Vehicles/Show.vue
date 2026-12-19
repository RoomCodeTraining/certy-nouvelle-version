<script setup>
import { computed } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Icon from '@/Components/Icon.vue';
import Avatar from '@/Components/Avatar.vue';
import CompanyLogo from '@/Components/CompanyLogo.vue';
import StatusDot from '@/Components/StatusDot.vue';
import DetailHero from '@/Components/Detail/DetailHero.vue';
import DetailSection from '@/Components/Detail/DetailSection.vue';
import FieldGrid from '@/Components/Detail/FieldGrid.vue';
import CoverageBar from '@/Components/Detail/CoverageBar.vue';
import { route } from '@/route';
import { contractTypeLabel } from '@/utils/contractTypes';
import { contractStatusLabel, contractStatusTone } from '@/utils/contractStatus';
import { formatDate } from '@/utils/formatDate';
import { expiresSoon } from '@/utils/expiresSoon';
import { primaryButton, secondaryButton } from '@/utils/asaci';
import { useConfirm } from '@/Composables/useConfirm';

const props = defineProps({
    vehicle: Object,
});

const fcfa = (value) => `${Number(value ?? 0).toLocaleString('fr-FR')} FCFA`;
const PRICING_TYPES = {
    VP: 'Véhicule particulier',
    TPC: 'Transport pour propre compte',
    TPM: 'Transport public de marchandises',
    TWO_WHEELER: 'Deux-roues',
};

const vehicleName = computed(
    () => [props.vehicle?.brand?.name, props.vehicle?.model?.name].filter(Boolean).join(' ') || 'Véhicule',
);

const breadcrumbs = [
    { label: 'Tableau de bord', href: '/dashboard' },
    { label: 'Véhicules', href: '/vehicles' },
    { label: props.vehicle?.registration_number || vehicleName.value },
];

const contracts = computed(() =>
    [...(props.vehicle?.contracts ?? [])].sort((a, b) => String(b.start_date ?? '').localeCompare(String(a.start_date ?? ''))),
);
/** Contrat en cours (actif ou validé), sinon le plus récent. */
const currentContract = computed(
    () => contracts.value.find((c) => ['active', 'validated'].includes(c.status)) ?? null,
);
const latestContract = computed(() => currentContract.value ?? contracts.value[0] ?? null);

const firstRegistration = computed(() => {
    const v = props.vehicle ?? {};
    if (v.first_registration_date) return formatDate(v.first_registration_date);
    return v.year_of_first_registration ? String(v.year_of_first_registration) : null;
});

const groups = computed(() => {
    const v = props.vehicle ?? {};
    const num = (value, unit = '') => (value != null && value !== '' ? `${value}${unit}` : null);
    return [
        {
            title: 'Identification',
            fields: [
                { key: 'plate', label: 'Immatriculation', value: v.registration_number, mono: true },
                { key: 'card', label: 'N° carte grise', value: v.registration_card_number, mono: true },
                { key: 'chassis', label: 'N° châssis', value: v.chassis_number, mono: true },
                { key: 'first', label: '1re mise en circulation', value: firstRegistration.value },
                { key: 'reference', label: 'Référence', value: v.reference, mono: true },
            ],
        },
        {
            title: 'Technique',
            fields: [
                { key: 'body', label: 'Carrosserie', value: v.body_type },
                { key: 'energy', label: "Source d'énergie", value: v.energy_source?.name },
                { key: 'engine', label: 'Cylindrée', value: num(v.engine_capacity, ' cm³') },
                { key: 'power', label: 'Puissance fiscale', value: num(v.fiscal_power, ' CV') },
                { key: 'seats', label: 'Nombre de places', value: num(v.seat_count) },
                { key: 'payload', label: 'Charge utile', value: num(v.payload_capacity, ' t') },
                { key: 'color', label: 'Couleur', value: v.color?.name },
            ],
        },
        {
            title: 'Classification',
            fields: [
                { key: 'pricing', label: 'Type tarifaire', value: PRICING_TYPES[v.pricing_type] ?? v.pricing_type },
                { key: 'usage', label: 'Usage', value: v.vehicle_usage?.name },
                { key: 'type', label: 'Type', value: v.vehicle_type?.name },
                { key: 'category', label: 'Catégorie', value: v.vehicle_category?.name },
                { key: 'gender', label: 'Genre', value: v.vehicle_gender?.name },
                { key: 'zone', label: 'Zone de circulation', value: v.circulation_zone?.name },
            ],
        },
    ];
});

const newValue = computed(() => (props.vehicle?.new_value != null ? Number(props.vehicle.new_value) : null));
const replacementValue = computed(() =>
    props.vehicle?.replacement_value != null ? Number(props.vehicle.replacement_value) : null,
);
/** Part de la valeur neuve conservée par la valeur de remplacement. */
const keptValue = computed(() =>
    newValue.value > 0 && replacementValue.value != null
        ? Math.min(100, Math.round((replacementValue.value / newValue.value) * 100))
        : null,
);

const { confirm: confirmDialog } = useConfirm();
function destroy() {
    confirmDialog({
        title: 'Supprimer le véhicule',
        message: 'Voulez-vous vraiment supprimer ce véhicule ?',
        confirmLabel: 'Supprimer',
        variant: 'danger',
    }).then((ok) => {
        if (ok) router.delete(route('vehicles.destroy', props.vehicle.id));
    });
}
</script>

<template>
    <DashboardLayout>
        <template #header>
            <PageHeader :breadcrumbs="breadcrumbs" crumbs-only />
        </template>

        <div class="space-y-6">
            <DetailHero :title="vehicleName">
                <template #media>
                    <span class="w-14 h-14 rounded-2xl grid place-items-center bg-slate-900 text-white shadow-[0_2px_6px_rgba(0,0,0,0.15)]">
                        <Icon name="car" :size="26" :stroke="1.5" />
                    </span>
                </template>
                <template #eyebrow>
                    <span
                        class="inline-flex items-center gap-1.5 h-6 px-2 rounded-md bg-white text-xs font-medium text-slate-700 shadow-[0_0_0_1px_var(--color-slate-200)]"
                    >
                        <Icon name="tag" :size="12" class="text-slate-400" />
                        {{ PRICING_TYPES[vehicle.pricing_type] ?? 'Véhicule' }}
                    </span>
                    <StatusDot v-if="currentContract" label="Assuré" tone="ok" />
                    <StatusDot v-else label="Non assuré" tone="wait" />
                </template>
                <template #subtitle>
                    <span
                        v-if="vehicle.registration_number"
                        class="inline-flex items-center h-7 px-2.5 rounded-md border border-slate-300 bg-white font-mono text-[13px] font-semibold text-slate-900 shadow-[0_1px_0_rgba(0,0,0,0.05)]"
                        >{{ vehicle.registration_number }}</span
                    >
                    <span v-if="vehicle.energy_source?.name">{{ vehicle.energy_source.name }}</span>
                    <template v-if="vehicle.color?.name">
                        <span class="text-slate-300" aria-hidden="true">·</span>
                        <span>{{ vehicle.color.name }}</span>
                    </template>
                    <template v-if="firstRegistration">
                        <span class="text-slate-300" aria-hidden="true">·</span>
                        <span>Mise en circulation {{ firstRegistration }}</span>
                    </template>
                </template>
                <template #actions>
                    <Link :href="route('vehicles.edit', vehicle.id)" :class="secondaryButton">
                        <Icon name="pen" :size="15" /> Modifier
                    </Link>
                    <Link :href="`${route('contracts.create')}?vehicle_id=${vehicle.id}`" :class="primaryButton">
                        <Icon name="plus" :size="15" /> Nouveau contrat
                    </Link>
                    <button
                        type="button"
                        class="inline-flex items-center justify-center gap-2 min-h-[38px] px-3 rounded-[10px] text-sm font-medium text-red-600 hover:bg-red-50"
                        @click="destroy"
                    >
                        <Icon name="close" :size="15" /> Supprimer
                    </button>
                </template>
                <template #facts>
                    <div>
                        <dt class="text-xs text-slate-500">Propriétaire</dt>
                        <dd class="mt-1.5">
                            <Link
                                v-if="vehicle.client"
                                :href="route('clients.show', vehicle.client.id)"
                                class="group flex items-center gap-2.5 min-w-0"
                            >
                                <Avatar :name="vehicle.client.full_name" :size="32" />
                                <span class="min-w-0">
                                    <span class="block text-sm font-medium text-slate-900 truncate group-hover:underline">{{
                                        vehicle.client.full_name
                                    }}</span>
                                    <span class="block text-xs text-slate-500 truncate">{{
                                        vehicle.client.phone || vehicle.client.email || vehicle.client.reference
                                    }}</span>
                                </span>
                            </Link>
                            <span v-else class="text-sm text-slate-400">—</span>
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-slate-500">Contrat {{ currentContract ? 'en cours' : 'le plus récent' }}</dt>
                        <dd class="mt-1.5">
                            <Link
                                v-if="latestContract"
                                :href="route('contracts.show', latestContract.id)"
                                class="group flex items-center gap-2.5 min-w-0"
                            >
                                <CompanyLogo :name="latestContract.company?.name ?? ''" :logo-url="latestContract.company?.logo_url" :size="32" />
                                <span class="min-w-0">
                                    <span class="block font-mono text-sm font-medium text-slate-900 truncate group-hover:underline">{{
                                        latestContract.reference
                                    }}</span>
                                    <span class="block text-xs text-slate-500 truncate">{{ latestContract.company?.name }}</span>
                                </span>
                            </Link>
                            <span v-else class="text-sm text-slate-400">Aucun contrat</span>
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-slate-500 mb-1">Couverture</dt>
                        <dd>
                            <CoverageBar
                                v-if="latestContract"
                                :start="latestContract.start_date"
                                :end="latestContract.end_date"
                                :status="latestContract.status"
                            />
                            <span v-else class="text-sm text-slate-400">—</span>
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-slate-500">Contrats</dt>
                        <dd class="mt-1 text-[22px] leading-7 font-semibold tracking-[-0.02em] text-slate-900 tabular-nums">
                            {{ contracts.length }}
                        </dd>
                        <p class="text-xs text-slate-500">
                            {{ contracts.filter((c) => ['active', 'validated'].includes(c.status)).length }} en cours
                        </p>
                    </div>
                </template>
            </DetailHero>

            <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 items-start">
                <div class="lg:col-span-2 space-y-6 min-w-0">
                    <DetailSection title="Fiche technique" icon="gauge">
                        <div class="space-y-5">
                            <div v-for="group in groups" :key="group.title">
                                <h3 class="mb-2 text-xs font-medium text-slate-500">{{ group.title }}</h3>
                                <FieldGrid :fields="group.fields" />
                            </div>
                        </div>
                    </DetailSection>

                    <DetailSection
                        title="Contrats"
                        icon="files"
                        :description="contracts.length ? `${contracts.length} contrat${contracts.length > 1 ? 's' : ''} pour ce véhicule` : ''"
                        :flush="contracts.length > 0"
                    >
                        <div v-if="!contracts.length" class="rounded-xl border border-dashed border-slate-200 px-6 py-8 text-center">
                            <span class="mx-auto w-10 h-10 rounded-full grid place-items-center bg-slate-100 text-slate-500">
                                <Icon name="file" :size="18" />
                            </span>
                            <p class="mt-3 text-sm text-slate-600">Aucun contrat pour ce véhicule.</p>
                            <Link :href="`${route('contracts.create')}?vehicle_id=${vehicle.id}`" :class="primaryButton" class="mt-4">
                                <Icon name="plus" :size="15" /> Créer un contrat
                            </Link>
                        </div>
                        <ul v-else class="divide-y divide-slate-100">
                            <li v-for="c in contracts" :key="c.id" class="flex items-center gap-1 pr-3 sm:pr-4 hover:bg-slate-50/70 transition-colors">
                                <Link :href="route('contracts.show', c.id)" class="group flex flex-1 min-w-0 items-center gap-3 pl-5 sm:pl-6 py-3.5">
                                    <CompanyLogo :name="c.company?.name ?? ''" :logo-url="c.company?.logo_url" :size="34" />
                                    <span class="flex-1 min-w-0">
                                        <span class="flex flex-wrap items-center gap-x-2 gap-y-0.5">
                                            <span class="font-mono text-sm font-medium text-slate-900">{{ c.reference ?? '—' }}</span>
                                            <span class="text-xs text-slate-500">{{ contractTypeLabel(c.contract_type) }}</span>
                                        </span>
                                        <span class="block text-[13px] text-slate-500 truncate">
                                            {{ c.company?.name ?? '—' }} · {{ formatDate(c.start_date) }} →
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
                                </Link>
                                <a
                                    :href="route('contracts.pdf', c.id)"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="w-8 h-8 shrink-0 rounded-lg grid place-items-center text-slate-400 hover:text-slate-900 hover:bg-white"
                                    :aria-label="`PDF du contrat ${c.reference ?? ''}`"
                                >
                                    <Icon name="download" :size="16" />
                                </a>
                                <Link
                                    v-if="c.status !== 'draft' && c.status !== 'cancelled'"
                                    :href="route('contracts.renew', c.id)"
                                    class="w-8 h-8 shrink-0 rounded-lg grid place-items-center text-slate-400 hover:text-slate-900 hover:bg-white"
                                    :aria-label="`Renouveler le contrat ${c.reference ?? ''}`"
                                >
                                    <Icon name="refresh" :size="16" />
                                </Link>
                            </li>
                        </ul>
                    </DetailSection>
                </div>

                <div class="space-y-6 lg:sticky lg:top-6 min-w-0">
                    <DetailSection title="Valeurs" icon="coins">
                        <template v-if="newValue != null || replacementValue != null">
                            <p class="text-xs text-slate-500">Valeur neuve</p>
                            <p class="mt-0.5 text-[26px] leading-8 font-semibold tracking-[-0.03em] text-slate-900 tabular-nums">
                                {{ newValue != null ? newValue.toLocaleString('fr-FR') : '—' }}
                                <span class="text-sm font-medium text-slate-400">FCFA</span>
                            </p>
                            <div v-if="keptValue != null" class="mt-4">
                                <div
                                    class="h-2 rounded-full bg-slate-100 overflow-hidden"
                                    role="img"
                                    :aria-label="`Valeur de remplacement : ${keptValue} % de la valeur neuve`"
                                >
                                    <div class="h-full rounded-full bg-brand-primary" :style="{ width: `${keptValue}%` }" />
                                </div>
                                <p class="mt-1.5 text-xs text-slate-500">{{ keptValue }} % de la valeur neuve</p>
                            </div>
                            <div class="mt-4 pt-4 border-t border-slate-100 flex items-baseline justify-between gap-3 text-sm">
                                <span class="text-slate-600">Valeur de remplacement</span>
                                <span class="font-semibold text-slate-900 tabular-nums">{{
                                    replacementValue != null ? fcfa(replacementValue) : '—'
                                }}</span>
                            </div>
                        </template>
                        <p v-else class="text-sm text-slate-500">
                            Valeurs non renseignées.
                            <Link :href="route('vehicles.edit', vehicle.id)" class="font-medium text-slate-900 hover:underline">Compléter</Link>
                        </p>
                    </DetailSection>

                </div>
            </div>
        </div>
    </DashboardLayout>
</template>
