<script setup>
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import { Link } from '@inertiajs/vue3';
import LocaleOfferBar from '@/Components/LocaleOfferBar.vue';
import PaymentsSimulatedBanner from '@/Components/PaymentsSimulatedBanner.vue';
import ContactUsModal from '@/Components/ContactUsModal.vue';
import { ref } from 'vue';
import { t } from '@/Support/i18n';

const year = new Date().getFullYear();

// SCRUM-583 (SCRUM-560 M5): "Contact us" from the sign-in and sign-up pages too -- the same dialog as AuthenticatedLayout.
const showContact = ref(false);
</script>

<template>
    <!-- SCRUM-485: the one-time offer to switch to the browser's language sits at the top, inside the full-height
         column (so the page doesn't grow by its height); the centred area below fills the rest -- the same layout as
         before when the bar is hidden. -->
    <div class="min-h-screen flex flex-col bg-gray-100">
        <!-- SCRUM-561: payments are simulated on this server (a testing server) -- every page says so. -->
        <PaymentsSimulatedBanner />
        <LocaleOfferBar />
        <main id="main-content" tabindex="-1" class="flex-1 flex flex-col sm:justify-center items-center pt-6 sm:pt-0 focus:outline-none">
            <div>
                <Link href="/">
                    <ApplicationLogo class="w-36 h-36 fill-current" />
                </Link>
            </div>

            <div
                class="w-full sm:max-w-md mt-6 px-6 py-4 bg-white shadow-md overflow-hidden sm:rounded-lg"
            >
                <slot />
            </div>
        </main>
        <!-- SCRUM-528: a small footer so the Privacy page is reachable before signing in or up (SCRUM-583: and help). -->
        <footer class="px-4 py-6 text-center text-sm text-gray-600">
            <nav :aria-label="t('layout.footer.quick_links')">
                <ul class="flex flex-wrap justify-center gap-x-6 gap-y-2">
                    <li><Link href="/" class="underline hover:text-gray-900 rounded-md focus:outline-none focus:ring-2 focus:ring-indigo-500">{{ t('layout.footer.home') }}</Link></li>
                    <li><Link :href="route('about')" class="underline hover:text-gray-900 rounded-md focus:outline-none focus:ring-2 focus:ring-indigo-500">{{ t('layout.footer.about') }}</Link></li>
                    <li><Link :href="route('privacy')" class="underline hover:text-gray-900 rounded-md focus:outline-none focus:ring-2 focus:ring-indigo-500">{{ t('layout.footer.privacy') }}</Link></li>
                    <li><Link :href="route('support')" class="underline hover:text-gray-900 rounded-md focus:outline-none focus:ring-2 focus:ring-indigo-500">{{ t('layout.footer.help_center') }}</Link></li>
                    <li><button type="button" class="underline hover:text-gray-900 rounded-md focus:outline-none focus:ring-2 focus:ring-indigo-500" @click="showContact = true">{{ t('layout.footer.contact_us') }}</button></li>
                </ul>
            </nav>
            <p class="mt-3 text-xs">{{ t('layout.footer.copyright', { year }) }}</p>
        </footer>
    </div>

    <ContactUsModal :show="showContact" @close-modal="showContact = false" />
</template>
