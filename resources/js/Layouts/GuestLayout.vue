<script setup>
import AppHeader from '@/Components/AppHeader.vue';
import Footer from '@/Components/Footer.vue';
import LocaleOfferBar from '@/Components/LocaleOfferBar.vue';
import PaymentsSimulatedBanner from '@/Components/PaymentsSimulatedBanner.vue';
import ContactUsModal from '@/Components/ContactUsModal.vue';
import { ref } from 'vue';

// SCRUM-583 (SCRUM-560 M5): "Contact us" from the sign-in and sign-up pages too -- the same dialog as AuthenticatedLayout.
const showContact = ref(false);
// SCRUM-590: the shared header's phone menu (sign in / register / About).
const menuOpen = ref(false);
</script>

<template>
    <!-- SCRUM-590: the app's shared header and footer (their signed-out variants), around the sign-in pages' card.
         SCRUM-485: the one-time offer to switch to the browser's language sits under the header, inside the full-height
         column (so the page doesn't grow by its height); the centred area below fills the rest. -->
    <div class="min-h-screen flex flex-col bg-gray-100">
        <AppHeader v-model:menu-open="menuOpen" variant="guest" />
        <!-- SCRUM-561: payments are simulated on this server (a testing server) -- every page says so. -->
        <PaymentsSimulatedBanner />
        <LocaleOfferBar />
        <main id="main-content" tabindex="-1" class="flex-1 flex flex-col sm:justify-center items-center px-4 py-6 sm:px-0 sm:py-10 focus:outline-none">
            <div class="w-full sm:max-w-md px-6 py-4 bg-white shadow-md overflow-hidden rounded-lg">
                <slot />
            </div>
        </main>
        <!-- SCRUM-528/583: Privacy, help and "Contact us" are reachable before signing in or up. -->
        <Footer variant="guest" @contact-us="showContact = true" />
    </div>

    <ContactUsModal :show="showContact" @close-modal="showContact = false" />
</template>
