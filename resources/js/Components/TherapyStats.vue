<template>
  <Card as="section" class="w-full" id="therapy_stats">
    <h2 class="text-lg font-medium text-gray-900">Stats</h2>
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
  </Card>
</template>

<script setup>
import ActivityBadge from '@/Components/ActivityBadge.vue'
import Card from '@/Components/Card.vue'

defineProps({
  therapy: { default: null },
})
</script>