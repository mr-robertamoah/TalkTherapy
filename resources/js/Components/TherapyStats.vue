<template>
  <!-- SCRUM-515: the "Stats" section's content (the page's disclosure is its card and heading). -->
  <div class="w-full" id="therapy_stats">
    <div class="my-4">
      <ActivityBadge
        :name="'total sessions'"
        :value="therapy.sessionsCreated"
        class="my-2 ml-6 mt-4"
      />
      <ActivityBadge
        :name="'held sessions'"
        :value="therapy.sessionsHeld"
        class="my-2 mt-4"
      />
      <ActivityBadge
        :name="'free sessions held'"
        :value="therapy.freeSessions"
        class="my-2 mt-4 ml-6"
      />
      <ActivityBadge
        :name="'paid sessions held'"
        :value="therapy.paidSessions"
        class="my-2 mt-4"
      />
    </div>
  </div>
</template>

<script setup>
import ActivityBadge from '@/Components/ActivityBadge.vue'

defineProps({
  therapy: { default: null },
})
</script>