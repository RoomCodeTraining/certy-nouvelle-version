<script setup>
import { computed } from 'vue';
import FormField from '@/Components/Asaci/FormField.vue';
import { inputClass } from '@/utils/asaci';

/**
 * Formule et garanties optionnelles proposées par la compagnie pour le véhicule.
 * choice (formula, damage, ipt, ic, assistance) : objet réactif du parent, modifié sur place.
 */
const props = defineProps({
    choice: { type: Object, required: true },
    options: { type: Object, required: true },
    errors: { type: Object, default: () => ({}) },
    idPrefix: { type: String, default: 'cover' },
});

const hasBase = computed(() => props.options.formulas.some((item) => item.code === 'BASE'));
const formulas = computed(() => [
    ...(hasBase.value ? [] : [{ code: null, label: 'Responsabilité civile', description: 'Garanties obligatoires.' }]),
    ...props.options.formulas,
]);
const multiple = computed(() => props.options.groups.filter((group) => group.multiple));
const single = computed(() => props.options.groups.filter((group) => !group.multiple));
</script>

<template>
    <fieldset>
        <legend class="mb-2 text-sm font-medium text-slate-700">Formule</legend>
        <div class="grid gap-2 sm:grid-cols-2">
            <label
                v-for="formula in formulas"
                :key="formula.code ?? 'base'"
                class="flex cursor-pointer items-start gap-3 rounded-lg border px-3 py-2.5"
                :class="props.choice.formula === formula.code ? 'border-slate-900 bg-slate-50' : 'border-slate-200 hover:bg-slate-50'"
            >
                <input v-model="props.choice.formula" type="radio" :name="`${idPrefix}_formula`" :value="formula.code" class="mt-0.5 accent-slate-900" />
                <span class="min-w-0">
                    <span class="block text-sm font-medium text-slate-900">{{ formula.label }}</span>
                    <span v-if="formula.description" class="block text-xs text-slate-500">{{ formula.description }}</span>
                </span>
            </label>
        </div>
        <p v-if="errors.formula" class="mt-1 text-sm text-red-600">{{ errors.formula }}</p>
    </fieldset>

    <fieldset v-for="group in multiple" :key="group.key">
        <legend class="mb-2 text-sm font-medium text-slate-700">{{ group.label }}</legend>
        <div class="grid gap-x-4 gap-y-2 sm:grid-cols-2">
            <label v-for="option in group.options" :key="option.code" class="flex cursor-pointer items-center gap-2.5 text-sm text-slate-700">
                <input v-model="props.choice[group.key]" type="checkbox" :value="option.code" class="accent-slate-900" />
                {{ option.label }}
            </label>
        </div>
    </fieldset>

    <div v-if="single.length" class="grid gap-4 sm:grid-cols-2">
        <FormField v-for="group in single" :key="group.key" :label="group.label" :error="errors[group.key]">
            <select v-model="props.choice[group.key]" :class="inputClass">
                <option :value="null">Aucune</option>
                <option v-for="option in group.options" :key="option.code" :value="option.code">{{ option.label }}</option>
            </select>
        </FormField>
    </div>
</template>
