<script setup>
import { computed } from 'vue';
import { useForm, usePage } from '@inertiajs/vue3';
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import FormField from '@/Components/Asaci/FormField.vue';
import { formatDate } from '@/utils/formatDate';
import { cardClass, inputClass, primaryButton } from '@/utils/asaci';

const props = defineProps({ connection: { type: Object, default: null } });

const breadcrumbs = [{ label: 'Paramètres' }, { label: 'Connexion ASACI' }];
const form = useForm({
    mode: props.connection?.mode ?? 'api_key',
    base_url: props.connection?.base_url ?? '',
    workspace: props.connection?.workspace ?? '',
    broker_code: props.connection?.broker_code ?? '',
    api_key: props.connection?.api_key ?? '',
    api_secret: '',
    email: props.connection?.email ?? '',
    password: '',
});
const keepsSecret = computed(() => props.connection?.mode === form.mode);
const connectionError = computed(() => form.errors.connection ?? usePage().props.errors?.connection);

function submit() {
    form.put('/settings/asaci', { preserveScroll: true, onSuccess: () => form.reset('api_secret', 'password') });
}
</script>

<template>
    <DashboardLayout>
        <template #header>
            <PageHeader :breadcrumbs="breadcrumbs" title="Connexion ASACI" />
        </template>

        <form :class="[cardClass, 'max-w-2xl space-y-4']" @submit.prevent="submit">
            <p class="text-sm text-slate-600">
                Accès du cabinet à la plateforme ASACI, utilisé par tous les collaborateurs pour les nouvelles affaires et les avenants.
                <template v-if="connection"> Dernière mise à jour le {{ formatDate(connection.connected_at) }}<template v-if="connection.connected_by"> par {{ connection.connected_by }}</template>.</template>
            </p>
            <div class="grid gap-4 sm:grid-cols-2">
                <FormField label="Mode" required :error="form.errors.mode">
                    <select v-model="form.mode" :class="inputClass">
                        <option value="api_key">Clé d’API (production)</option>
                        <option value="account">Compte prestataire (recette)</option>
                    </select>
                </FormField>
                <FormField label="Adresse" required :error="form.errors.base_url">
                    <input v-model="form.base_url" type="url" :class="inputClass" placeholder="https://" />
                </FormField>
                <FormField label="Espace de travail" required :error="form.errors.workspace">
                    <input v-model="form.workspace" type="text" :class="inputClass" />
                </FormField>
                <FormField label="Code courtier" :required="form.mode === 'api_key'" :error="form.errors.broker_code">
                    <input v-model="form.broker_code" type="text" :class="inputClass" />
                </FormField>
                <template v-if="form.mode === 'api_key'">
                    <FormField label="Clé d’API" required :error="form.errors.api_key">
                        <input v-model="form.api_key" type="text" autocomplete="off" :class="inputClass" />
                    </FormField>
                    <FormField label="Secret de signature" :required="!keepsSecret" :hint="keepsSecret ? 'Laissez vide pour garder l’actuel.' : ''" :error="form.errors.api_secret">
                        <input v-model="form.api_secret" type="password" autocomplete="new-password" :class="inputClass" />
                    </FormField>
                </template>
                <template v-else>
                    <FormField label="E-mail" required :error="form.errors.email">
                        <input v-model="form.email" type="email" autocomplete="off" :class="inputClass" />
                    </FormField>
                    <FormField label="Mot de passe" :required="!keepsSecret" :hint="keepsSecret ? 'Laissez vide pour garder l’actuel.' : ''" :error="form.errors.password">
                        <input v-model="form.password" type="password" autocomplete="new-password" :class="inputClass" />
                    </FormField>
                </template>
            </div>
            <p v-if="connectionError" class="text-sm text-red-600" role="alert">{{ connectionError }}</p>
            <div class="flex justify-end">
                <button type="submit" :class="primaryButton" :disabled="form.processing">{{ form.processing ? 'Vérification…' : 'Vérifier et enregistrer' }}</button>
            </div>
        </form>
    </DashboardLayout>
</template>
