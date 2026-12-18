<script setup>
import { computed, ref, watch } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import FormField from '@/Components/Asaci/FormField.vue';
import IconTabs from '@/Components/IconTabs.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import { route } from '@/route';
import { useConfirm } from '@/Composables/useConfirm';
import { inputClass, primaryButton, secondaryButton, today } from '@/utils/asaci';

/** Véhicule identifié par la plateforme ASACI : immatriculation ou saisie. */
const vehicle = defineModel({ type: Object, default: null });
const props = defineProps({
    companyId: { type: [Number, String], default: '' },
    registration: { type: String, default: '' },
    isBusiness: Boolean,
    references: { type: Object, default: null },
    error: { type: String, default: '' },
});

const TABS = [
    { value: 'find', label: 'Immatriculation', icon: 'search', description: 'Retrouver le véhicule sur ASACI' },
    { value: 'manual', label: 'Saisie manuelle', icon: 'pencil', description: 'Véhicule inconnu de la plateforme' },
];
const tab = ref('find');

const find = useForm({ registration: props.registration, company_id: '' });
const manual = useForm({
    company_id: '',
    registration_number: '',
    chassis_number: '',
    brand_id: '',
    model_id: '',
    model_text: '',
    usage_id: '',
    vehicle_type_id: '',
    gender_id: '',
    vehicle_category_id: '',
    circulation_city_id: '',
    energy_id: '',
    horsepower: '',
    engine_displacement_cc: '',
    number_of_seats: 5,
    payload_tons: 0,
    first_registration_date: '',
    new_value: '',
    market_value: '',
});

watch(() => props.registration, (value) => {
    if (value) find.registration = value;
});

const referencesLoading = ref(false);
const referencesFailed = ref(false);

function loadReferences() {
    referencesLoading.value = true;
    referencesFailed.value = false;
    router.reload({
        only: ['vehicleReferences'],
        onFinish: () => {
            referencesLoading.value = false;
            referencesFailed.value = !props.references;
        },
    });
}

function selectTab(value) {
    tab.value = value;
    if (value === 'manual') {
        manual.registration_number ||= find.registration;
        if (!props.references && !referencesLoading.value) loadReferences();
    }
}

/** Immatriculation inconnue d'ASACI : on passe à la saisie manuelle, immatriculation reprise. */
const unknownRegistration = ref('');

function submit(form, name) {
    form.transform((data) => ({ ...data, company_id: props.companyId })).post(route(name), {
        preserveScroll: true,
        preserveState: true,
        only: ['vehicle', 'errors', 'flash'],
        onSuccess: () => {
            if (form === find) unknownRegistration.value = '';
        },
        onError: (errors) => {
            if (form !== find || !errors.vehicle_unknown) return;
            unknownRegistration.value = find.registration;
            manual.registration_number = find.registration;
            find.clearErrors('vehicle_unknown');
            selectTab('manual');
        },
    });
}

/* Saisie manuelle : l'usage limite les types, puis les genres ; la catégorie en découle selon l'assuré. */
const codeOf = (list, id) => props.references?.[list].find((item) => item.id === id)?.code;
const allowed = computed(() => {
    const usage = codeOf('usages', manual.usage_id);
    const person = props.isBusiness ? 'MORALE' : 'PHYSIQUE';
    return (props.references?.combinations ?? []).filter(
        (item) => item.usage === usage && (item.person_type === null || item.person_type === person),
    );
});
const types = computed(() =>
    (props.references?.types ?? []).filter((type) => allowed.value.some((item) => item.type === type.code)),
);
const genders = computed(() => {
    const type = codeOf('types', manual.vehicle_type_id);
    return (props.references?.genders ?? []).filter((gender) =>
        allowed.value.some((item) => item.type === type && item.gender === gender.code),
    );
});
const category = computed(() => {
    const type = codeOf('types', manual.vehicle_type_id);
    const gender = codeOf('genders', manual.gender_id);
    const code = allowed.value.find((item) => item.type === type && item.gender === gender)?.category;
    return (props.references?.categories ?? []).find((item) => item.code === code) ?? null;
});
const models = computed(() =>
    (props.references?.models ?? []).filter((model) => model.brand_id === manual.brand_id),
);

const isTwoWheeler = computed(() => category.value?.code === '05');
watch(category, (value) => {
    manual.vehicle_category_id = value?.id ?? '';
    // La cylindrée ne vaut que pour un deux-roues (catégorie 05) : elle y est obligatoire.
    if (!isTwoWheeler.value) manual.engine_displacement_cc = '';
});

function setBrand() {
    manual.model_id = '';
    manual.model_text = '';
}
function setUsage() {
    manual.vehicle_type_id = '';
    manual.gender_id = '';
}

const firstError = (form) => form.errors.company_id ?? null;

/* Véhicule créé ici par erreur : supprimé de la plateforme, la saisie reste pour être corrigée. */
const { confirm } = useConfirm();
const deleting = ref(false);
const deleteError = ref('');
async function destroyVehicle() {
    const ok = await confirm({
        title: 'Supprimer le véhicule',
        message: `Le véhicule ${vehicle.value.registration} sera supprimé de la plateforme ASACI. Vous pourrez corriger la saisie et le créer à nouveau.`,
        confirmLabel: 'Supprimer',
        variant: 'danger',
    });
    if (!ok) return;
    deleting.value = true;
    deleteError.value = '';
    router.delete(route('contracts.vehicle.destroy', vehicle.value.asaci_id), {
        preserveScroll: true,
        preserveState: true,
        only: ['errors', 'flash'],
        onSuccess: () => {
            vehicle.value = null;
            selectTab('manual');
        },
        onError: (errors) => (deleteError.value = errors.vehicle_delete ?? 'Suppression impossible.'),
        onFinish: () => (deleting.value = false),
    });
}
</script>

<template>
    <!-- Véhicule reconnu -->
    <div v-if="vehicle" class="space-y-2">
        <div class="flex flex-wrap items-start justify-between gap-3 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3">
            <div class="min-w-0 text-sm">
                <p class="font-semibold text-slate-900">
                    {{ vehicle.make }} {{ vehicle.model }}
                    <span class="ml-2 font-mono font-medium">{{ vehicle.registration }}</span>
                </p>
                <p class="mt-0.5 text-slate-600">
                    {{
                        [
                            vehicle.category_code ? `Catégorie ${vehicle.category_code}` : null,
                            vehicle.usage,
                            vehicle.energy,
                            vehicle.fiscal_power ? `${vehicle.fiscal_power} CV` : null,
                            vehicle.engine_capacity ? `${vehicle.engine_capacity} cm³` : null,
                        ]
                            .filter(Boolean)
                            .join(' · ')
                    }}
                </p>
            </div>
            <div class="flex items-center gap-4">
                <button v-if="vehicle.created" type="button" class="text-sm font-medium text-slate-500 hover:text-red-600" :disabled="deleting" @click="destroyVehicle">
                    {{ deleting ? 'Suppression…' : 'Supprimer' }}
                </button>
                <button type="button" class="text-sm font-medium text-slate-600 hover:text-slate-900" @click="vehicle = null">
                    Changer
                </button>
            </div>
        </div>
        <p v-if="deleteError" class="text-sm text-red-600" role="alert">{{ deleteError }}</p>
    </div>

    <div v-else class="space-y-4">
        <IconTabs :model-value="tab" label="Identification du véhicule" :tabs="TABS" @update:model-value="selectTab" />

        <p v-if="!companyId" class="text-sm text-slate-500">Choisissez d’abord la compagnie.</p>

        <template v-else>
            <div v-if="tab === 'find'">
                <FormField label="Immatriculation" required :error="find.errors.registration ?? firstError(find) ?? ''">
                    <span class="flex gap-2">
                        <input
                            v-model="find.registration"
                            type="text"
                            :class="[inputClass, 'uppercase']"
                            placeholder="AA 123 BB 01"
                            @keydown.enter.prevent="submit(find, 'contracts.vehicle.find')"
                        />
                        <button type="button" :class="[secondaryButton, 'shrink-0']" :disabled="find.processing || !find.registration" @click="submit(find, 'contracts.vehicle.find')">
                            {{ find.processing ? 'Recherche…' : 'Rechercher' }}
                        </button>
                    </span>
                </FormField>
            </div>

            <template v-else>
                <div v-if="unknownRegistration" class="rounded-lg border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-950" role="status">
                    <p>
                        Le véhicule <span class="font-mono font-semibold">{{ unknownRegistration }}</span> n’existe pas encore sur la plateforme ASACI.
                        Créez-le en remplissant le formulaire ci-dessous : il sera enregistré chez ASACI puis repris dans la nouvelle affaire.
                    </p>
                </div>
                <p v-if="referencesLoading" class="text-sm text-slate-500" role="status">Chargement des listes ASACI…</p>
                <div v-else-if="!references" class="flex items-center gap-3 text-sm text-red-600">
                    <template v-if="referencesFailed">
                        Plateforme ASACI indisponible.
                        <button type="button" :class="secondaryButton" @click="loadReferences">Réessayer</button>
                    </template>
                </div>
                <div v-else class="space-y-4">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <FormField label="Immatriculation" required :error="manual.errors.registration_number">
                            <input v-model="manual.registration_number" type="text" :class="[inputClass, 'uppercase']" />
                        </FormField>
                        <FormField label="N° de châssis" :error="manual.errors.chassis_number">
                            <input v-model="manual.chassis_number" type="text" maxlength="17" :class="[inputClass, 'uppercase']" />
                        </FormField>
                        <FormField label="Marque" required :error="manual.errors.brand_id">
                            <SearchableSelect v-model="manual.brand_id" :options="references.brands" @change="setBrand" />
                        </FormField>
                        <FormField label="Modèle" required :error="manual.errors.model_id ?? manual.errors.model_text">
                            <SearchableSelect v-if="models.length" v-model="manual.model_id" :options="models" placeholder="— Autre modèle (saisir) —" />
                            <input
                                v-if="!models.length || !manual.model_id"
                                v-model="manual.model_text"
                                type="text"
                                :class="[inputClass, models.length ? 'mt-2' : '']"
                                placeholder="Nom du modèle"
                                :disabled="!manual.brand_id"
                            />
                        </FormField>
                        <FormField label="Usage" required :error="manual.errors.usage_id">
                            <SearchableSelect v-model="manual.usage_id" :options="references.usages" @change="setUsage" />
                        </FormField>
                        <FormField label="Type" required :error="manual.errors.vehicle_type_id">
                            <SearchableSelect v-model="manual.vehicle_type_id" :options="types" :disabled="!manual.usage_id" @change="manual.gender_id = ''" />
                        </FormField>
                        <FormField label="Genre" required :error="manual.errors.gender_id">
                            <SearchableSelect v-model="manual.gender_id" :options="genders" :disabled="!manual.vehicle_type_id" />
                        </FormField>
                        <FormField label="Catégorie" :error="manual.errors.vehicle_category_id">
                            <input type="text" :class="inputClass" disabled :value="category ? `${category.code} · ${category.name}` : ''" placeholder="Déduite automatiquement" />
                        </FormField>
                        <FormField label="Ville de circulation" required :error="manual.errors.circulation_city_id">
                            <SearchableSelect v-model="manual.circulation_city_id" :options="references.cities" />
                        </FormField>
                        <FormField label="Énergie" required :error="manual.errors.energy_id">
                            <SearchableSelect v-model="manual.energy_id" :options="references.energies" />
                        </FormField>
                        <FormField label="Puissance fiscale (CV)" :error="manual.errors.horsepower">
                            <input v-model="manual.horsepower" type="number" min="1" max="99" :class="inputClass" />
                        </FormField>
                        <FormField v-if="isTwoWheeler" label="Cylindrée (cm³)" required hint="Obligatoire pour un deux-roues." :error="manual.errors.engine_displacement_cc">
                            <input v-model="manual.engine_displacement_cc" type="number" min="1" max="10000" :class="inputClass" />
                        </FormField>
                        <FormField label="1re mise en circulation" required :error="manual.errors.first_registration_date">
                            <input v-model="manual.first_registration_date" type="date" :max="today()" :class="inputClass" />
                        </FormField>
                        <FormField label="Nombre de places" required :error="manual.errors.number_of_seats">
                            <input v-model="manual.number_of_seats" type="number" min="1" max="100" :class="inputClass" />
                        </FormField>
                        <FormField label="Charge utile (tonnes)" required hint="0 pour une voiture." :error="manual.errors.payload_tons">
                            <input v-model="manual.payload_tons" type="number" min="0" max="100" step="0.01" :class="inputClass" />
                        </FormField>
                        <FormField label="Valeur à neuf (FCFA)" required :error="manual.errors.new_value">
                            <input v-model="manual.new_value" type="number" min="1" :class="inputClass" />
                        </FormField>
                        <FormField label="Valeur vénale (FCFA)" :error="manual.errors.market_value">
                            <input v-model="manual.market_value" type="number" min="1" :class="inputClass" />
                        </FormField>
                    </div>
                    <p v-if="manual.errors.vehicle_form || manual.errors.company_id" class="text-sm text-red-600">
                        {{ manual.errors.vehicle_form ?? manual.errors.company_id }}
                    </p>
                    <button type="button" :class="primaryButton" :disabled="manual.processing" @click="submit(manual, 'contracts.vehicle.create')">
                        {{ manual.processing ? 'Enregistrement…' : 'Enregistrer le véhicule' }}
                    </button>
                </div>
            </template>
        </template>
        <p v-if="error" class="text-sm text-red-600">{{ error }}</p>
    </div>
</template>
