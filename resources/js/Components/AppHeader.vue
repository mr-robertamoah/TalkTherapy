<script setup>
// SCRUM-590: the app's one header -- every layout renders this (AuthenticatedLayout, and through it AdminLayout and the
// therapy pages; GuestLayout), with only what the visitor can use:
//   - 'app': a signed-in account. The layout fills the slots with its navigation (start, links, end, menu).
//   - 'guest': signed out. Sign in / Register (not the one this page already is), About.
//   - 'suspended': an account that is suspended, or hasn't agreed to the Terms of service yet (SCRUM-586). No navigation
//     into the app: Help and support, and Sign out.
// It starts with the skip link, then the banner landmark (<header>) and its navigation.
import { computed } from 'vue'
import { Link, usePage } from '@inertiajs/vue3'
import ApplicationLogo from '@/Components/ApplicationLogo.vue'
import StyledLink from '@/Components/StyledLink.vue'
import { t } from '@/Support/i18n'

const props = defineProps({
    variant: {
        type: String,
        default: 'app',
        validator: (value) => ['app', 'guest', 'suspended'].includes(value),
    },
    // The id the skip link jumps to (AdminLayout: its own content, past its side menu).
    skipTarget: {
        type: String,
        default: 'main-content',
    },
    // The phone menu button's spoken name, and whether it shows a dot (the app's pending requests).
    menuLabel: {
        type: String,
        default: '',
    },
    menuDot: {
        type: Boolean,
        default: false,
    },
})

// The phone menu (the layout reads it: a full-height chat page lets the open menu be taller than the screen).
const menuOpen = defineModel('menuOpen', { type: Boolean, default: false })

const page = usePage()
// A signed-out visitor, or someone part-way through signing in (verify email, confirm password) -- who gets neither.
const guestLinks = computed(() => {
    if (props.variant !== 'guest' || page.props.auth?.user) return []

    return [
        route().current('login') ? null : { key: 'login', href: route('login'), label: t('layout.nav.guest_login') },
        route().current('register') ? null : { key: 'register', href: route('register'), label: t('layout.nav.guest_register') },
        route().current('about') ? null : { key: 'about', href: route('about'), label: t('layout.nav.guest_about') },
    ].filter(Boolean)
})

// The logo goes home -- for a suspended account, to the one page it can use; for one that hasn't agreed to the Terms of
// service yet (SCRUM-586, the same short list), to agreeing.
const homeHref = computed(() => {
    if (props.variant !== 'suspended') return route('home')

    return page.props.auth?.suspended ? route('suspended.show') : route('terms.accept.show')
})

const plainLink = 'inline-flex min-h-[44px] items-center rounded-md px-2 text-sm font-medium text-gray-700 underline hover:text-gray-900 focus:outline-none focus:ring-2 focus:ring-indigo-500'
</script>

<template>
    <a
        :href="`#${skipTarget}`"
        class="sr-only focus:not-sr-only focus:absolute focus:z-50 focus:m-2 focus:px-4 focus:py-3 focus:bg-white focus:text-gray-900 focus:rounded-md focus:shadow-lg focus:border focus:border-gray-300"
    >{{ t('layout.skip_to_main') }}</a>

    <header class="bg-white border-b border-gray-100 shrink-0">
        <nav :aria-label="t('layout.nav.label')">
            <div class="mx-auto px-4 sm:px-6 lg:px-8">
                <div class="flex flex-wrap justify-between min-h-16 gap-x-4">
                    <div class="flex">
                        <div class="shrink-0 flex items-center">
                            <Link :href="homeHref" :aria-label="t('layout.nav.logo_label')">
                                <ApplicationLogo class="block h-10 w-10 xl:h-12 xl:w-12" />
                            </Link>
                        </div>
                        <slot name="start" />
                    </div>

                    <slot name="links" />

                    <div class="flex items-center">
                        <slot name="end" />

                        <!-- Signed out: on wider screens beside the logo; in the menu on a phone. -->
                        <div v-if="guestLinks.length" class="hidden sm:flex items-center gap-2">
                            <StyledLink v-for="link in guestLinks" :key="link.key" :href="link.href" :text="link.label" />
                        </div>

                        <!-- Suspended: two links, always in view (no menu needed). -->
                        <div v-if="variant === 'suspended'" class="flex items-center gap-1 sm:gap-3">
                            <Link :href="route('support')" :class="plainLink">{{ t('layout.footer.help_center') }}</Link>
                            <Link :href="route('logout')" method="post" as="button" :class="plainLink">{{ t('layout.nav.sign_out') }}</Link>
                        </div>

                        <!-- The phone menu's button. -->
                        <div v-if="variant === 'app' || guestLinks.length" class="-me-2 flex items-center sm:hidden">
                            <button
                                type="button"
                                :aria-label="menuLabel || t('layout.nav.menu')"
                                :aria-expanded="menuOpen ? 'true' : 'false'"
                                class="relative inline-flex min-h-[44px] min-w-[44px] items-center justify-center p-2 rounded-md text-gray-500 hover:text-gray-600 hover:bg-gray-100 focus:outline-none focus:bg-gray-100 focus:text-gray-600 transition duration-150 ease-in-out"
                                @click="menuOpen = !menuOpen"
                            >
                                <svg class="h-6 w-6" stroke="currentColor" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                                    <path v-if="!menuOpen" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16" />
                                    <path v-else stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                                <span v-if="menuDot && !menuOpen" class="absolute top-1 end-1 h-2 w-2 rounded-full bg-red-600" aria-hidden="true"></span>
                            </button>
                        </div>
                    </div>
                </div>
                <slot name="below" />
            </div>
            <slot name="after-bar" />

            <!-- The phone menu. -->
            <div v-show="menuOpen" class="sm:hidden">
                <slot name="menu" />
                <div v-if="guestLinks.length" class="flex flex-col items-center gap-2 pb-3 pt-1">
                    <StyledLink v-for="link in guestLinks" :key="link.key" :href="link.href" :text="link.label" />
                </div>
            </div>
        </nav>
    </header>
</template>
