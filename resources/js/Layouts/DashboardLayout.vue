<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from "vue";
import { Link, usePage, router } from "@inertiajs/vue3";
import SearchModal from "@/Components/SearchModal.vue";
import FlashNotifications from "@/Components/FlashNotifications.vue";
import ConfirmModal from "@/Components/ConfirmModal.vue";
import Icon from "@/Components/Icon.vue";
import SidebarNav from "@/Components/Layout/SidebarNav.vue";
import { useConfirm } from "@/Composables/useConfirm";

const { state: confirmState } = useConfirm();

const page = usePage();
const auth = page.props.auth;
const isRoot = computed(() => !!auth?.user?.is_root);
const appName = computed(() => page.props.app?.name || "Certy");
const organizationName = computed(() => auth?.user?.current_organization?.name || "");

const userMenuOpen = ref(false);
const userMenuRef = ref(null);
const notifMenuOpen = ref(false);
const notifMenuRef = ref(null);
const mobileMenuOpen = ref(false);
const searchOpen = ref(false);
const logoError = ref(false);

const initials = computed(() =>
    (auth?.user?.name || "?")
        .split(" ")
        .filter(Boolean)
        .map((part) => part[0])
        .join("")
        .toUpperCase()
        .slice(0, 2),
);

function closeMenus(event) {
    if (!userMenuRef.value?.contains(event.target)) userMenuOpen.value = false;
    if (!notifMenuRef.value?.contains(event.target)) notifMenuOpen.value = false;
}

function toggleNotifMenu() {
    userMenuOpen.value = false;
    notifMenuOpen.value = !notifMenuOpen.value;
}

function toggleUserMenu() {
    notifMenuOpen.value = false;
    userMenuOpen.value = !userMenuOpen.value;
}

function logout() {
    userMenuOpen.value = false;
    router.post("/logout");
}

function onKeydown(event) {
    if ((event.metaKey || event.ctrlKey) && event.key === "k") {
        event.preventDefault();
        searchOpen.value = true;
    }
    if (event.key === "Escape") {
        searchOpen.value = false;
        mobileMenuOpen.value = false;
        userMenuOpen.value = false;
        notifMenuOpen.value = false;
        if (confirmState?.open) confirmState.resolve?.(false);
    }
}

let removeNavigateListener = null;
onMounted(() => {
    document.addEventListener("click", closeMenus);
    document.addEventListener("keydown", onKeydown);
    removeNavigateListener = router.on("navigate", () => {
        mobileMenuOpen.value = false;
    });
});
onUnmounted(() => {
    document.removeEventListener("click", closeMenus);
    document.removeEventListener("keydown", onKeydown);
    removeNavigateListener?.();
    document.body.style.overflow = "";
});

watch(mobileMenuOpen, (open) => {
    document.body.style.overflow = open ? "hidden" : "";
});

const menuTransition = {
    enterActiveClass: "transition ease-out duration-100",
    enterFromClass: "opacity-0 scale-95",
    enterToClass: "opacity-100 scale-100",
    leaveActiveClass: "transition ease-in duration-75",
    leaveFromClass: "opacity-100 scale-100",
    leaveToClass: "opacity-0 scale-95",
};
</script>

<template>
    <div class="min-h-screen bg-canvas text-slate-900">
        <FlashNotifications />
        <SearchModal :open="searchOpen" @close="searchOpen = false" />
        <ConfirmModal
            :open="confirmState.open"
            :title="confirmState.title"
            :message="confirmState.message"
            :confirm-label="confirmState.confirmLabel"
            :cancel-label="confirmState.cancelLabel"
            :variant="confirmState.variant"
            @confirm="confirmState.resolve?.(true)"
            @cancel="confirmState.resolve?.(false)"
        />

        <!-- Menu latéral (ordinateur) : posé sur le fond, sans bordure -->
        <aside class="hidden lg:flex fixed inset-y-0 left-0 z-40 w-60 flex-col gap-4 px-3 py-4">
            <Link
                href="/dashboard"
                class="flex items-center gap-2.5 p-2 rounded-xl hover:bg-black/[0.04] transition-colors"
                :aria-label="`${appName}, tableau de bord`"
            >
                <img
                    v-if="page.props.app?.logo && !logoError"
                    :src="page.props.app.logo"
                    :alt="appName"
                    class="h-8 w-auto max-w-[150px] object-contain object-left"
                    @error="logoError = true"
                />
                <template v-else>
                    <span class="w-8 h-8 rounded-[9px] bg-slate-900 text-white grid place-items-center shrink-0">
                        <Icon name="shieldCheck" :size="16" :stroke="2" />
                    </span>
                    <span class="min-w-0 leading-tight">
                        <span class="block text-sm font-semibold truncate">{{ appName }}</span>
                        <span v-if="organizationName" class="block text-xs text-slate-500 truncate">{{ organizationName }}</span>
                    </span>
                </template>
            </Link>


            <div class="flex-1 min-h-0 overflow-y-auto -mx-1 px-1 pb-4">
                <SidebarNav />
            </div>
        </aside>

        <!-- Menu mobile -->
        <Teleport to="body">
            <Transition
                enter-active-class="transition ease-out duration-200"
                enter-from-class="opacity-0"
                enter-to-class="opacity-100"
                leave-active-class="transition ease-in duration-150"
                leave-from-class="opacity-100"
                leave-to-class="opacity-0"
            >
                <div
                    v-if="mobileMenuOpen"
                    class="fixed inset-0 z-50 lg:hidden"
                    role="dialog"
                    aria-modal="true"
                    aria-label="Menu de navigation"
                >
                    <div class="absolute inset-0 bg-slate-900/40" @click="mobileMenuOpen = false" />
                    <div class="absolute inset-y-0 left-0 w-72 max-w-[85vw] bg-canvas flex flex-col">
                        <div class="h-14 px-4 flex items-center justify-between shrink-0">
                            <span class="text-sm font-semibold truncate">{{ appName }}</span>
                            <button
                                type="button"
                                class="w-9 h-9 grid place-items-center rounded-lg text-slate-500 hover:bg-black/5"
                                aria-label="Fermer le menu"
                                @click="mobileMenuOpen = false"
                            >
                                <Icon name="close" :size="18" />
                            </button>
                        </div>
                        <div class="flex-1 overflow-y-auto px-3 pb-6">
                            <SidebarNav @navigate="mobileMenuOpen = false" />
                        </div>
                    </div>
                </div>
            </Transition>
        </Teleport>

        <!-- Contenu : un panneau blanc arrondi posé sur le fond -->
        <div class="min-h-screen flex flex-col lg:p-3 lg:pl-60">
            <main
                class="flex-1 min-w-0 flex flex-col bg-white lg:rounded-[20px] lg:shadow-[0_0_0_1px_rgba(0,0,0,0.05),0_1px_3px_rgba(0,0,0,0.04)]"
            >
                <header
                    class="sticky top-0 lg:static z-30 h-14 lg:h-16 shrink-0 flex items-center gap-2 px-3 sm:px-4 lg:px-7 bg-white/90 backdrop-blur lg:bg-transparent border-b border-slate-100 lg:rounded-t-[20px]"
                >
                    <button
                        type="button"
                        class="lg:hidden w-9 h-9 grid place-items-center rounded-lg text-slate-600 hover:bg-slate-100"
                        aria-label="Ouvrir le menu"
                        @click="mobileMenuOpen = true"
                    >
                        <Icon name="menu" :size="20" />
                    </button>
                    <span class="lg:hidden text-sm font-semibold truncate">{{ appName }}</span>

                    <div class="ml-auto flex items-center gap-1.5">
                        <button
                            type="button"
                            class="hidden md:flex items-center gap-2 w-72 h-9 px-3 rounded-[10px] bg-slate-100/70 text-sm text-slate-400 hover:text-slate-600 transition-colors"
                            @click="searchOpen = true"
                        >
                            <Icon name="search" :size="15" />
                            Client, contrat, immatriculation…
                            <kbd class="ml-auto font-sans text-[11px]">⌘K</kbd>
                        </button>
                        <button
                            type="button"
                            class="md:hidden w-9 h-9 grid place-items-center rounded-lg text-slate-500 hover:bg-slate-100"
                            aria-label="Rechercher"
                            @click="searchOpen = true"
                        >
                            <Icon name="search" :size="18" />
                        </button>

                        <div ref="notifMenuRef" class="relative">
                            <button
                                type="button"
                                class="w-9 h-9 grid place-items-center rounded-lg text-slate-500 hover:text-slate-900 hover:bg-slate-100 transition-colors"
                                aria-label="Notifications"
                                :aria-expanded="notifMenuOpen ? 'true' : 'false'"
                                @click.stop="toggleNotifMenu"
                            >
                                <Icon name="bell" :size="18" />
                            </button>
                            <Transition v-bind="menuTransition">
                                <div
                                    v-show="notifMenuOpen"
                                    class="absolute right-0 mt-2 w-80 max-w-[calc(100vw-2rem)] rounded-2xl bg-white shadow-[0_0_0_1px_rgba(0,0,0,0.06),0_12px_32px_-8px_rgba(0,0,0,0.15)] z-50 origin-top-right"
                                >
                                    <p class="px-4 pt-3.5 pb-2 text-sm font-semibold">Notifications</p>
                                    <div class="px-4 pb-8 pt-6 text-center">
                                        <span class="mx-auto mb-3 w-10 h-10 rounded-xl bg-slate-100 text-slate-400 grid place-items-center">
                                            <Icon name="bell" :size="18" />
                                        </span>
                                        <p class="text-sm text-slate-500">Aucune notification pour l'instant.</p>
                                    </div>
                                </div>
                            </Transition>
                        </div>

                        <div ref="userMenuRef" class="relative">
                            <button
                                type="button"
                                class="flex items-center gap-2 h-9 pl-1 pr-1 sm:pr-2 rounded-full hover:bg-slate-100 transition-colors"
                                :aria-expanded="userMenuOpen ? 'true' : 'false'"
                                aria-label="Mon compte"
                                @click.stop="toggleUserMenu"
                            >
                                <span class="w-7 h-7 rounded-full bg-slate-900 text-white text-[11px] font-semibold grid place-items-center">
                                    {{ initials }}
                                </span>
                                <span class="hidden sm:block max-w-[140px] truncate text-sm text-slate-700">{{ auth?.user?.name }}</span>
                                <Icon name="chevronDown" :size="14" class="hidden sm:block text-slate-400" />
                            </button>
                            <Transition v-bind="menuTransition">
                                <div
                                    v-show="userMenuOpen"
                                    class="absolute right-0 mt-2 w-64 max-w-[calc(100vw-2rem)] p-1.5 rounded-2xl bg-white shadow-[0_0_0_1px_rgba(0,0,0,0.06),0_12px_32px_-8px_rgba(0,0,0,0.15)] z-50 origin-top-right"
                                >
                                    <div class="px-3 py-2.5 mb-1 border-b border-slate-100">
                                        <p class="text-sm font-medium truncate">{{ auth?.user?.name }}</p>
                                        <p class="text-xs text-slate-500 truncate">{{ auth?.user?.email }}</p>
                                        <p v-if="organizationName" class="mt-1 text-xs text-slate-500 truncate">{{ organizationName }}</p>
                                    </div>
                                    <Link
                                        v-if="isRoot"
                                        href="/settings/profile"
                                        class="flex items-center gap-2.5 px-3 h-9 rounded-lg text-sm text-slate-700 hover:bg-slate-50"
                                        @click="userMenuOpen = false"
                                    >
                                        <Icon name="user" class="text-slate-400" />
                                        Profil
                                    </Link>
                                    <button
                                        type="button"
                                        class="flex w-full items-center gap-2.5 px-3 h-9 rounded-lg text-sm text-slate-700 hover:bg-slate-50"
                                        @click="logout"
                                    >
                                        <Icon name="logout" class="text-slate-400" />
                                        Déconnexion
                                    </button>
                                </div>
                            </Transition>
                        </div>
                    </div>
                </header>

                <div v-if="$slots.header" class="shrink-0 px-4 sm:px-6 lg:px-7 pt-6 lg:pt-8">
                    <slot name="header" />
                </div>
                <div class="flex-1 min-h-0 min-w-0 flex flex-col px-4 sm:px-6 lg:px-7 pt-6 pb-10 overflow-x-hidden">
                    <slot />
                </div>
            </main>
        </div>
    </div>
</template>
