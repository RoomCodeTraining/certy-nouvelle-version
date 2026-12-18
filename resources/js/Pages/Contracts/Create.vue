<script setup>
import { computed, watch } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import FormField from '@/Components/Asaci/FormField.vue';
import InsuredFields from '@/Components/Asaci/InsuredFields.vue';
import VehiclePicker from '@/Components/Asaci/VehiclePicker.vue';
import { route } from '@/route';
import { cardClass, expiryDate, inputClass, primaryButton, secondaryButton, today } from '@/utils/asaci';

const props = defineProps({
    platform: { type: Object, required: true },
    clients: { type: Array, default: () => [] },
    initial: { type: Object, default: () => ({}) },
    vehicle: { type: Object, default: null },
    vehicleReferences: { type: Object, default: null },
});

const title = props.initial.parent ? 'Renouveler un contrat' : 'Nouvelle affaire';
const breadcrumbs = [{ label: 'Contrats', href: '/contracts' }, { label: title }];
const canConnect = computed(() => usePage().props.auth?.user?.can_manage_asaci_connection === true);

const companies = computed(() => props.platform.companies);
const durations = computed(() => props.platform.durations);
const parentCompany = companies.value.find((company) => company.id === props.initial.parent?.company_id);

/** Demande à corriger : sa saisie est reprise telle quelle. */
const draft = props.initial.draft;

const form = useForm({
    company_id: draft?.company_id ?? parentCompany?.id ?? (companies.value.length === 1 ? companies.value[0].id : ''),
    effective_date: draft?.effective_date ?? props.initial.parent?.effective_date ?? today(),
    duration_months: draft?.duration_months ?? (durations.value.find((item) => item.months === 12) ?? durations.value[0])?.months ?? '',
    parent_id: props.initial.parent?.id ?? null,
    replaces: draft?.id ?? null,
    client_id: '',
    insured: { type: 'TAPP', last_name: '', first_name: '', phone: '', email: '', id_number: '', ...draft?.insured },
    vehicle: draft?.vehicle ?? null,
    next: 'simulation',
});

const expiry = computed(() => expiryDate(form.effective_date, form.duration_months));

const client = computed(() => props.clients.find((item) => item.id === form.client_id));
const plate = computed(() => props.initial.registration ?? (client.value?.vehicles?.length === 1 ? client.value.vehicles[0].registration_number : '') ?? '');

/** Un client existant pré-remplit l'assuré ; le premier mot de son nom est repris comme nom de famille. */
function selectClient() {
    const selected = client.value;
    if (!selected) {
        Object.assign(form.insured, { last_name: '', first_name: '', phone: '', email: '' });
        return;
    }
    const isBusiness = selected.type_assure === 'TAPM';
    const [first, ...rest] = (selected.full_name ?? '').trim().split(/\s+/);
    Object.assign(form.insured, {
        type: isBusiness ? 'TAPM' : 'TAPP',
        last_name: isBusiness ? selected.full_name : (first ?? ''),
        first_name: isBusiness ? '' : rest.join(' '),
        phone: selected.phone ?? '',
        email: selected.email ?? '',
    });
}

if (props.clients.some((item) => item.id === props.initial.client_id)) {
    form.client_id = props.initial.client_id;
    if (!draft) selectClient();
}

watch(() => props.vehicle, (value) => {
    if (value) {
        form.vehicle = value;
        form.clearErrors('vehicle.asaci_id');
    }
});

/** Après le véhicule : simuler les garanties, ou créer directement la proposition à valider. */
function submit(next = 'simulation') {
    form.next = next;
    form.post(route('contracts.store'), { preserveScroll: true });
}
</script>

<template>
    <DashboardLayout>
        <template #header>
            <PageHeader :breadcrumbs="breadcrumbs" :title="title" />
        </template>

        <section v-if="!platform.connected || platform.error" :class="[cardClass, 'max-w-3xl']">
            <h2 class="text-sm font-semibold text-slate-900">
                {{ platform.connected ? 'Plateforme ASACI indisponible' : 'Connexion ASACI à configurer' }}
            </h2>
            <p class="mt-1 text-sm text-slate-600">
                {{
                    platform.error ??
                    (canConnect
                        ? 'Renseignez les accès ASACI du cabinet pour produire.'
                        : 'Demandez à l’administrateur du cabinet de renseigner les accès ASACI.')
                }}
            </p>
            <Link v-if="!platform.connected && canConnect" :href="route('settings.asaci')" :class="[primaryButton, 'mt-4']">
                Configurer la connexion
            </Link>
            <Link v-else-if="platform.connected" :href="route('contracts.create')" :class="[secondaryButton, 'mt-4']">Réessayer</Link>
        </section>

        <form v-else class="max-w-3xl space-y-5" @submit.prevent="submit()">
            <section :class="cardClass">
                <h2 class="mb-4 text-sm font-semibold text-slate-900">1. Compagnie et période</h2>
                <div class="grid gap-4 sm:grid-cols-3">
                    <FormField label="Compagnie" required :error="form.errors.company_id" class="sm:col-span-3">
                        <select v-model="form.company_id" :class="inputClass">
                            <option value="" disabled>Choisir…</option>
                            <option v-for="company in companies" :key="company.id" :value="company.id">{{ company.name }}</option>
                        </select>
                    </FormField>
                    <FormField label="Date d’effet" required :error="form.errors.effective_date">
                        <input v-model="form.effective_date" type="date" :min="today()" :class="inputClass" />
                    </FormField>
                    <FormField label="Durée" required :error="form.errors.duration_months">
                        <select v-model="form.duration_months" :class="inputClass">
                            <option v-for="duration in durations" :key="duration.months" :value="duration.months">{{ duration.label }}</option>
                        </select>
                    </FormField>
                    <FormField label="Date d’échéance" hint="Calculée d’après la date d’effet et la durée.">
                        <input :value="expiry" type="date" disabled :class="inputClass" />
                    </FormField>
                </div>
            </section>

            <section :class="cardClass">
                <h2 class="mb-4 text-sm font-semibold text-slate-900">2. Assuré</h2>
                <div class="space-y-4">
                    <FormField label="Client" :error="form.errors.client_id">
                        <SearchableSelect
                            v-model="form.client_id"
                            :options="clients"
                            label-key="full_name"
                            placeholder="Nouveau client"
                            search-placeholder="Rechercher un client…"
                            @change="selectClient"
                        />
                    </FormField>
                    <InsuredFields v-model="form.insured" :errors="form.errors" />
                </div>
            </section>

            <section :class="cardClass">
                <h2 class="mb-4 text-sm font-semibold text-slate-900">3. Véhicule</h2>
                <VehiclePicker
                    v-model="form.vehicle"
                    :company-id="form.company_id"
                    :registration="plate"
                    :is-business="form.insured.type === 'TAPM'"
                    :references="vehicleReferences"
                    :error="form.errors['vehicle.asaci_id']"
                />
            </section>

            <div class="flex flex-wrap items-center justify-end gap-3">
                <p v-if="!form.vehicle" class="mr-auto text-sm text-slate-500">Identifiez le véhicule pour continuer.</p>
                <p v-else class="mr-auto hidden text-sm text-slate-500 lg:block">La prime est calculée par ASACI dans les deux cas.</p>
                <button type="button" :class="[secondaryButton, 'w-full sm:w-auto']" :disabled="form.processing || !form.vehicle" @click="submit('simulation')">
                    {{ form.processing && form.next === 'simulation' ? 'Calcul de la prime…' : 'Faire une simulation' }}
                </button>
                <button type="button" :class="[primaryButton, 'w-full sm:w-auto']" :disabled="form.processing || !form.vehicle" @click="submit('proposal')">
                    {{ form.processing && form.next === 'proposal' ? 'Création de la proposition…' : 'Créer la proposition' }}
                </button>
            </div>
        </form>
    </DashboardLayout>
</template>
