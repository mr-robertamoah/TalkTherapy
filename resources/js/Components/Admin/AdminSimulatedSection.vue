<script setup>
// SCRUM-569 (SCRUM-561 M7): the admin finance pages' "Simulated" section -- records made while payments were simulated
// on this server, shown apart from (after) the real ones and never added to their figures. One heading style on every
// page (overview, payouts, refund requests, organisation billing): a solid violet panel with a dashed border and the
// SimulatedBadge, the hue the badge already uses, so it never reads as a status. The page's own lists go in the slot.
import SimulatedBadge from '@/Components/SimulatedBadge.vue'

defineProps({
    // The id of the heading, for aria-labelledby (unique on the page).
    id: { type: String, required: true },
    title: { type: String, default: 'Simulated' },
    // What the section holds, and that no real money moved.
    intro: { type: String, required: true },
    // The heading's level, to fit the page's outline ('h2' or 'h3').
    heading: { type: String, default: 'h2' },
})
</script>

<template>
    <section :aria-labelledby="id" class="space-y-4">
        <div class="rounded-lg border border-dashed border-violet-400 bg-violet-50 p-4 text-violet-900">
            <component :is="heading" :id="id" class="flex flex-wrap items-center gap-2 text-lg font-semibold">
                {{ title }}
                <SimulatedBadge />
            </component>
            <p class="mt-1 text-sm">{{ intro }}</p>
        </div>
        <slot />
    </section>
</template>
