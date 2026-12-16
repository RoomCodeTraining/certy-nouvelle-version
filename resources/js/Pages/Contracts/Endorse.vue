<script setup>
import { computed, ref, watch } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import FormField from '@/Components/Asaci/FormField.vue';
import InsuredFields from '@/Components/Asaci/InsuredFields.vue';
import { route } from '@/route';
import { formatDate } from '@/utils/formatDate';
import { cardClass, inputClass, primaryButton, secondaryButton, today } from '@/utils/asaci';

const props = defineProps({
    /* Choix du contrat */
    search: { type: String, default: '' },
    results: { type: Array, default: () => [] },
    /* Avenant sur un contrat */
    contract: { type: Object, default: null },
    types: { type: Array, default: () => [] },
    durations: { type: Array, default: () => [] },
    error: { type: String, default: null },
    initialType: { type: String, default: '' },
    openRequest: { type: Object, default: null },
});

const title = props.initialType === 'renewal' ? 'Renouveler un contrat' : 'Nouvel avenant';
const breadcrumbs = [{ label: 'Contrats', href: '/contracts' }, { label: title }];

const query = ref(props.search);
const searching = ref(false);
function find() {
    router.get(route('contracts.endorse.select'), query.value ? { search: query.value } : {}, {
        preserveState: true,
        replace: true,
        onStart: () => (searching.value = true),
        onFinish: () => (searching.value = false),
    });
}

const attach = useForm({ policy_number: props.contract?.policy_number ?? '' });

function dayAfter(value) {
    const date = new Date(`${value}T12:00:00`);
    date.setDate(date.getDate() + 1);
    return date.toISOString().slice(0, 10);
}
const renewalDate = computed(() => {
    const next = props.contract?.end_date ? dayAfter(props.contract.end_date) : today();
    return next > today() ? next : today();
});

const form = useForm({
    type: props.types.some((item) => item.value === props.initialType) ? props.initialType : '',
    effective_date: today(),
    reason: '',
    new_registration: '',
    card: null,
    mode: 'normal',
    duration_months: 12,
    insured: { type: 'TAPP', last_name: '', first_name: '', phone: '', email: '', id_number: '' },
});

const selected = computed(() => props.types.find((item) => item.value === form.type) ?? null);
const asks = (field) =>
    ({
        effective_date: ['registration_change', 'suspension', 'termination', 'reinstatement', 'renewal'],
        duration_months: ['renewal', 'extension'],
    })[field].includes(form.type);

watch(
    () => form.type,
    (type) => {
        form.clearErrors();
        form.reason = '';
        form.effective_date = type === 'renewal' ? renewalDate.value : today();
    },
    { immediate: true },
);

function submit() {
    form.post(route('contracts.endorse.store', props.contract.id), { preserveScroll: true });
}
</script>

<template>
    <DashboardLayout>
        <template #header>
            <PageHeader :breadcrumbs="breadcrumbs" :title="title" />
        </template>

        <!-- 1. Choix du contrat -->
        <div v-if="!contract" class="max-w-3xl space-y-4">
            <form class="flex gap-2" @submit.prevent="find">
                <input v-model="query" type="search" :class="inputClass" placeholder="N° de police, immatriculation ou client" aria-label="Rechercher un contrat" />
                <button type="submit" :class="primaryButton" :disabled="searching">{{ searching ? 'Recherche…' : 'Rechercher' }}</button>
            </form>
            <div class="rounded-xl border border-slate-200 bg-white divide-y divide-slate-100">
                <Link
                    v-for="item in results"
                    :key="item.id"
                    :href="route('contracts.endorse', item.id)"
                    class="flex flex-wrap items-center justify-between gap-2 px-5 py-3.5 hover:bg-slate-50"
                >
                    <span class="min-w-0">
                        <span class="block text-sm font-medium text-slate-900">
                            {{ item.client?.full_name ?? '—' }}
                            <span class="ml-2 font-mono text-slate-600">{{ item.vehicle?.registration_number }}</span>
                        </span>
                        <span class="block text-xs text-slate-500">{{ item.policy_number ?? item.reference }} · {{ item.company?.name }}</span>
                    </span>
                    <span class="text-xs text-slate-500">Échéance {{ formatDate(item.end_date) }}</span>
                </Link>
                <p v-if="!results.length" class="px-5 py-8 text-center text-sm text-slate-500">Aucun contrat trouvé.</p>
            </div>
        </div>

        <!-- 2. Avenant -->
        <div v-else class="max-w-3xl space-y-5">
            <section :class="[cardClass, 'flex flex-wrap items-center justify-between gap-3']">
                <div class="min-w-0">
                    <p class="text-sm font-semibold text-slate-900">
                        {{ contract.client?.full_name }}
                        <span class="ml-2 font-mono font-medium">{{ contract.vehicle?.registration_number }}</span>
                    </p>
                    <p class="mt-0.5 text-sm text-slate-500">
                        {{ contract.policy_number ?? contract.reference }} · {{ contract.company?.name }} · échéance {{ formatDate(contract.end_date) }}
                        <template v-if="contract.state"> · {{ contract.state }}</template>
                    </p>
                </div>
                <Link :href="route('contracts.endorse.select')" class="text-sm font-medium text-slate-600 hover:text-slate-900">Changer</Link>
            </section>

            <section v-if="openRequest" :class="cardClass">
                <p class="text-sm text-slate-700">Un avenant est déjà en cours sur ce contrat ({{ openRequest.reference }}).</p>
                <Link :href="route('asaci-requests.show', openRequest.id)" :class="[primaryButton, 'mt-4']">Reprendre la demande</Link>
            </section>

            <form v-else-if="!contract.linked" :class="cardClass" @submit.prevent="attach.post(route('contracts.attach', contract.id), { preserveScroll: true })">
                <h2 class="text-sm font-semibold text-slate-900">Rattacher le contrat à ASACI</h2>
                <p class="mt-1 mb-4 text-sm text-slate-600">
                    Ce contrat n’a pas été émis depuis ce parcours. Indiquez son numéro de police ASACI ; s’il n’en a pas,
                    <Link :href="route('contracts.renew', contract.id)" class="font-medium text-slate-900 underline">faites une nouvelle affaire</Link>.
                </p>
                <FormField label="N° de police ASACI" required :error="attach.errors.policy_number">
                    <span class="flex gap-2">
                        <input v-model="attach.policy_number" type="text" :class="inputClass" />
                        <button type="submit" :class="[primaryButton, 'shrink-0']" :disabled="attach.processing">
                            {{ attach.processing ? 'Recherche…' : 'Rattacher' }}
                        </button>
                    </span>
                </FormField>
            </form>

            <section v-else-if="error" :class="cardClass">
                <p class="text-sm text-red-600">{{ error }}</p>
                <Link :href="route('contracts.endorse', contract.id)" :class="[secondaryButton, 'mt-4']">Réessayer</Link>
            </section>

            <section v-else-if="!types.length" :class="cardClass">
                <p class="text-sm text-slate-700">Ce contrat est {{ contract.state }} : aucun avenant n’est possible.</p>
            </section>

            <form v-else :class="[cardClass, 'space-y-4']" @submit.prevent="submit">
                <FormField label="Avenant" required :error="form.errors.type">
                    <select v-model="form.type" :class="inputClass">
                        <option value="" disabled>Choisir…</option>
                        <option v-for="item in types" :key="item.value" :value="item.value">{{ item.label }}</option>
                    </select>
                </FormField>

                <template v-if="selected">
                    <div v-if="form.type === 'registration_change'" class="grid gap-4 sm:grid-cols-2">
                        <FormField label="Nouvelle immatriculation" required :error="form.errors.new_registration">
                            <input v-model="form.new_registration" type="text" :class="[inputClass, 'uppercase']" />
                        </FormField>
                        <FormField label="Nouvelle carte grise" required hint="PDF, JPG ou PNG, 5 Mo maximum." :error="form.errors.card">
                            <input type="file" accept="image/jpeg,image/png,application/pdf" :class="inputClass" @change="form.card = $event.target.files[0] ?? null" />
                        </FormField>
                    </div>

                    <InsuredFields v-if="form.type === 'insured_change'" v-model="form.insured" :errors="form.errors" />

                    <FormField v-if="form.type === 'reinstatement'" label="Échéance" required :error="form.errors.mode">
                        <select v-model="form.mode" :class="inputClass">
                            <option value="normal">Inchangée</option>
                            <option value="extension">Reportée de la durée de suspension</option>
                            <option value="refund">Inchangée, avec ristourne de la période suspendue</option>
                        </select>
                    </FormField>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <FormField v-if="asks('effective_date')" label="Date d’effet" required :error="form.errors.effective_date">
                            <input v-model="form.effective_date" type="date" :class="inputClass" />
                        </FormField>
                        <FormField v-if="asks('duration_months')" label="Durée" required :error="form.errors.duration_months">
                            <select v-model="form.duration_months" :class="inputClass">
                                <option v-for="duration in durations" :key="duration.months" :value="duration.months">{{ duration.label }}</option>
                            </select>
                        </FormField>
                        <FormField v-if="selected.reasons.length" label="Motif" required :error="form.errors.reason">
                            <select v-model="form.reason" :class="inputClass">
                                <option value="" disabled>Choisir…</option>
                                <option v-for="reason in selected.reasons" :key="reason" :value="reason">{{ reason }}</option>
                            </select>
                        </FormField>
                    </div>

                    <p v-if="['suspension', 'cancellation_request'].includes(form.type)" class="text-sm text-amber-700">
                        La plateforme ASACI applique cet avenant dès l’envoi.
                    </p>
                    <div class="flex justify-end">
                        <button type="submit" :class="[primaryButton, 'w-full sm:w-auto']" :disabled="form.processing">
                            {{ form.processing ? 'Envoi en cours…' : ['suspension', 'cancellation_request'].includes(form.type) ? 'Envoyer à ASACI' : 'Calculer la prime' }}
                        </button>
                    </div>
                </template>
            </form>
        </div>
    </DashboardLayout>
</template>
