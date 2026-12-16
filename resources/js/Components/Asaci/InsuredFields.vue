<script setup>
import { computed } from 'vue';
import FormField from '@/Components/Asaci/FormField.vue';
import { inputClass } from '@/utils/asaci';

/** Assuré tel que la plateforme ASACI l'attend : particulier ou entreprise. */
const insured = defineModel({ type: Object, required: true });
const props = defineProps({ errors: { type: Object, default: () => ({}) } });

const isBusiness = computed(() => insured.value.type === 'TAPM');
const error = (field) => props.errors[`insured.${field}`];
</script>

<template>
    <div class="space-y-4">
        <div class="inline-flex rounded-lg border border-slate-200 p-1" role="radiogroup" aria-label="Type d’assuré">
            <button
                v-for="option in [{ value: 'TAPP', label: 'Particulier' }, { value: 'TAPM', label: 'Entreprise' }]"
                :key="option.value"
                type="button"
                role="radio"
                :aria-checked="insured.type === option.value"
                class="px-4 py-1.5 rounded-md text-sm font-medium transition-colors"
                :class="insured.type === option.value ? 'bg-slate-900 text-white' : 'text-slate-600 hover:text-slate-900'"
                @click="insured.type = option.value"
            >
                {{ option.label }}
            </button>
        </div>
        <div class="grid gap-4 sm:grid-cols-2">
            <FormField :label="isBusiness ? 'Raison sociale' : 'Nom'" required :error="error('last_name')">
                <input v-model="insured.last_name" type="text" :class="inputClass" />
            </FormField>
            <FormField v-if="!isBusiness" label="Prénoms" :error="error('first_name')">
                <input v-model="insured.first_name" type="text" :class="inputClass" />
            </FormField>
            <FormField label="Téléphone" required :error="error('phone')">
                <input v-model="insured.phone" type="tel" :class="inputClass" placeholder="07 00 00 00 00" />
            </FormField>
            <FormField label="E-mail" :error="error('email')">
                <input v-model="insured.email" type="email" :class="inputClass" />
            </FormField>
            <FormField :label="isBusiness ? 'N° RCCM' : 'N° de pièce d’identité'" :error="error('id_number')">
                <input v-model="insured.id_number" type="text" :class="inputClass" />
            </FormField>
        </div>
    </div>
</template>
