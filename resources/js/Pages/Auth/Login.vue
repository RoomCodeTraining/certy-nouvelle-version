<script setup>
import { ref } from "vue";
import { useForm } from "@inertiajs/vue3";
import AuthLayout from "@/Layouts/AuthLayout.vue";
import Icon from "@/Components/Icon.vue";

const form = useForm({
    email: "",
    password: "",
    remember: false,
});

const showPassword = ref(false);

const fieldClass = (error) => [
    "flex items-center gap-2.5 h-12 pl-3.5 pr-1.5 rounded-xl bg-white transition-shadow",
    error
        ? "shadow-[0_0_0_1.5px_var(--color-red-500)]"
        : "shadow-[0_0_0_1px_var(--color-slate-200),0_1px_2px_rgba(0,0,0,0.03)] focus-within:shadow-[0_0_0_1.5px_rgb(var(--color-brand-primary)),0_0_0_5px_rgb(var(--color-brand-primary)/0.12)]",
];
const inputClass =
    "flex-1 min-w-0 h-full bg-transparent border-0 p-0 text-[15px] text-slate-900 placeholder:text-slate-400 focus:outline-none focus:ring-0";
</script>

<template>
    <AuthLayout>
        <h1 class="text-[34px] leading-tight font-semibold tracking-[-0.045em]">Bon retour.</h1>
        <p class="mt-2.5 text-[15px] text-slate-600">Connectez-vous à l'espace de votre cabinet.</p>

        <form class="mt-9 flex flex-col gap-5" @submit.prevent="form.post('/login')">
            <div>
                <label for="email" class="block mb-2 text-[13px] font-medium text-slate-700">E-mail professionnel</label>
                <div :class="fieldClass(form.errors.email)">
                    <Icon name="mail" :size="17" class="text-slate-400" />
                    <input
                        id="email"
                        v-model="form.email"
                        type="email"
                        required
                        autofocus
                        autocomplete="username"
                        placeholder="vous@cabinet.com"
                        :class="inputClass"
                        :aria-invalid="form.errors.email ? 'true' : undefined"
                        :aria-describedby="form.errors.email ? 'email-error' : undefined"
                    />
                </div>
                <p v-if="form.errors.email" id="email-error" class="mt-1.5 text-sm text-red-600">{{ form.errors.email }}</p>
            </div>

            <div>
                <label for="password" class="block mb-2 text-[13px] font-medium text-slate-700">Mot de passe</label>
                <div :class="fieldClass(form.errors.password)">
                    <Icon name="lock" :size="17" class="text-slate-400" />
                    <input
                        id="password"
                        v-model="form.password"
                        :type="showPassword ? 'text' : 'password'"
                        required
                        autocomplete="current-password"
                        :class="inputClass"
                        :aria-invalid="form.errors.password ? 'true' : undefined"
                        :aria-describedby="form.errors.password ? 'password-error' : undefined"
                    />
                    <button
                        type="button"
                        class="w-9 h-9 grid place-items-center rounded-lg text-slate-400 hover:text-slate-700 hover:bg-slate-50"
                        :aria-label="showPassword ? 'Masquer le mot de passe' : 'Afficher le mot de passe'"
                        :aria-pressed="showPassword ? 'true' : 'false'"
                        @click="showPassword = !showPassword"
                    >
                        <Icon :name="showPassword ? 'eyeOff' : 'eye'" :size="17" />
                    </button>
                </div>
                <p v-if="form.errors.password" id="password-error" class="mt-1.5 text-sm text-red-600">{{ form.errors.password }}</p>
            </div>

            <button
                type="submit"
                class="mt-2 h-[50px] inline-flex items-center justify-center gap-2.5 rounded-xl bg-slate-900 text-white text-[15px] font-medium shadow-[0_1px_2px_rgba(0,0,0,0.2),inset_0_1px_0_rgba(255,255,255,0.12)] hover:bg-slate-800 disabled:opacity-60 disabled:cursor-not-allowed transition-colors"
                :disabled="form.processing"
            >
                {{ form.processing ? "Connexion…" : "Se connecter" }}
                <Icon v-if="!form.processing" name="arrowRight" :stroke="2" />
            </button>
        </form>

        <div class="mt-7 pt-6 border-t border-slate-100 flex gap-3">
            <span class="w-8 h-8 shrink-0 rounded-[9px] bg-slate-100 text-slate-500 grid place-items-center">
                <Icon name="user" />
            </span>
            <p class="text-[13px] leading-relaxed text-slate-600">
                <span class="font-medium text-slate-900">Pas encore d'accès ?</span><br />
                L'administrateur de votre cabinet crée votre compte.
            </p>
        </div>
    </AuthLayout>
</template>
