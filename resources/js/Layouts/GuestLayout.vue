<script setup>
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import { Link } from '@inertiajs/vue3';
import LocaleOfferBar from '@/Components/LocaleOfferBar.vue';
</script>

<template>
    <!-- SCRUM-485: the one-time offer to switch to the browser's language sits at the top, inside the full-height
         column (so the page doesn't grow by its height); the centred area below fills the rest -- the same layout as
         before when the bar is hidden. -->
    <div class="min-h-screen flex flex-col bg-gray-100">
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
    </div>
</template>
