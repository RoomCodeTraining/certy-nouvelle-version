<script setup>
import { ref } from "vue";
import { Link, usePage } from "@inertiajs/vue3";
import FlashNotifications from "@/Components/FlashNotifications.vue";
import Icon from "@/Components/Icon.vue";

const page = usePage();
const appName = page.props.app?.name || "Certy";
const appLogo = page.props.app?.logo;
const logoError = ref(false);

const steps = ["Prime ASACI", "Paiement ASAPay", "Contrat émis"];
</script>

<template>
    <div class="min-h-screen flex bg-white">
        <FlashNotifications />

        <!-- Formulaire -->
        <section class="flex-1 min-w-0 min-h-screen flex flex-col px-6 sm:px-12 py-8 lg:max-w-[46%]">
            <Link href="/login" class="inline-flex items-center gap-2.5 self-start" :aria-label="appName">
                <img
                    v-if="appLogo && !logoError"
                    :src="appLogo"
                    :alt="appName"
                    class="h-9 w-auto max-w-[160px] object-contain object-left"
                    @error="logoError = true"
                />
                <template v-else>
                    <span class="w-[34px] h-[34px] rounded-[10px] bg-slate-900 text-white grid place-items-center">
                        <Icon name="shieldCheck" :size="17" :stroke="2" />
                    </span>
                    <span class="text-base font-semibold tracking-tight">{{ appName }}</span>
                </template>
            </Link>

            <div class="flex-1 flex items-center justify-center py-14">
                <div class="w-full max-w-[380px]">
                    <slot />
                </div>
            </div>

            <footer class="flex flex-wrap justify-between gap-3 text-xs text-slate-500">
                <span>© {{ new Date().getFullYear() }} {{ appName }}</span>
                <span class="inline-flex items-center gap-2">
                    <span class="w-2 h-2 rounded-full bg-brand-primary ring-[3px] ring-brand-primary/15" aria-hidden="true" />
                    Connecté à la plateforme ASACI
                </span>
            </footer>
        </section>

        <!-- Présentation : panneau sombre aux couleurs du cabinet, avec un aperçu du tableau de bord -->
        <aside class="hidden lg:flex flex-1 min-w-0 p-3" aria-label="Présentation">
            <div class="relative flex-1 overflow-hidden rounded-3xl bg-[#0c110f]">
                <div
                    class="absolute inset-0 opacity-60"
                    style="background: radial-gradient(120% 80% at 100% 0%, rgb(var(--color-brand-primary)) 0%, transparent 55%)"
                    aria-hidden="true"
                />
                <div
                    class="absolute inset-0 opacity-25"
                    style="background: radial-gradient(90% 60% at 0% 100%, rgb(var(--color-brand-primary)) 0%, transparent 60%)"
                    aria-hidden="true"
                />
                <div
                    class="absolute inset-0"
                    style="
                        background-image: linear-gradient(rgb(255 255 255 / 0.045) 1px, transparent 1px),
                            linear-gradient(90deg, rgb(255 255 255 / 0.045) 1px, transparent 1px);
                        background-size: 56px 56px;
                        mask-image: radial-gradient(80% 70% at 50% 30%, #000 20%, transparent 80%);
                    "
                    aria-hidden="true"
                />

                <div class="relative px-12 xl:px-16 pt-14 xl:pt-16 text-white">
                    <h2 class="max-w-xl text-4xl xl:text-[44px] leading-[1.04] font-semibold tracking-[-0.045em]">
                        Du devis à l'attestation,<br />
                        <span class="text-white/50">sans quitter {{ appName }}.</span>
                    </h2>
                    <ol class="mt-8 flex flex-wrap items-center gap-3.5">
                        <template v-for="(step, index) in steps" :key="step">
                            <li v-if="index > 0" class="w-7 h-px bg-white/25" aria-hidden="true" />
                            <li class="flex items-center gap-2.5">
                                <span
                                    class="w-6 h-6 rounded-full bg-white/10 ring-1 ring-inset ring-white/15 grid place-items-center text-xs font-semibold"
                                    >{{ index + 1 }}</span
                                >
                                <span class="text-sm text-white/85">{{ step }}</span>
                            </li>
                        </template>
                    </ol>
                </div>

                <img
                    src="/apercu-tableau-de-bord.jpg"
                    alt=""
                    class="absolute left-12 xl:left-16 top-[300px] w-[900px] max-w-none rounded-[14px] ring-1 ring-white/15 shadow-[0_0_0_8px_rgba(255,255,255,0.05),0_40px_80px_-20px_rgba(0,0,0,0.6)]"
                />
            </div>
        </aside>
    </div>
</template>
