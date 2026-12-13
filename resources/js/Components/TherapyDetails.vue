<template>
  <!-- SCRUM-515: the "Details" section's content (the page's disclosure is its card and heading). -->
  <div class="w-full" id="therapy_details">
    
    <!-- Main Details Grid -->
    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4 mb-6">
      <div class="bg-gray-50 p-4 rounded-lg border border-gray-200">
        <span class="text-sm font-medium text-gray-600">Payment Type</span>
        <p class="text-lg font-semibold text-gray-800 capitalize mt-1">{{ therapy.paymentType }}</p>
        <!-- SCRUM-180: only ever sent to its client. -->
        <SponsoredBadge v-if="therapy.sponsor" :sponsor="therapy.sponsor" class="mt-2" />
      </div>
      
      <div class="bg-gray-50 p-4 rounded-lg border border-gray-200">
        <span class="text-sm font-medium text-gray-600">Session Type</span>
        <p class="text-lg font-semibold text-gray-800 capitalize mt-1">{{ therapy.sessionType }}</p>
      </div>
      
      <div class="bg-gray-50 p-4 rounded-lg border border-gray-200">
        <span class="text-sm font-medium text-gray-600">Status</span>
        <p class="text-lg font-semibold text-gray-800 capitalize mt-1">{{ therapy.statusLabel ?? therapy.status }}</p>
      </div>
      
      <!-- Group therapy specific details -->
      <template v-if="therapyType === 'group'">
        <div class="bg-gray-50 p-4 rounded-lg border border-gray-200">
          <span class="text-sm font-medium text-gray-600">Max Sessions</span>
          <p class="text-lg font-semibold text-gray-800 mt-1">{{ therapy.maxSessions }}</p>
        </div>
        
        <div class="bg-gray-50 p-4 rounded-lg border border-gray-200">
          <span class="text-sm font-medium text-gray-600">Max Users</span>
          <p class="text-lg font-semibold text-gray-800 mt-1">{{ therapy.maxUsers }}</p>
        </div>
        
        <div class="bg-gray-50 p-4 rounded-lg border border-gray-200">
          <span class="text-sm font-medium text-gray-600">Max Counsellors</span>
          <p class="text-lg font-semibold text-gray-800 mt-1">{{ therapy.maxCounsellors }}</p>
        </div>
      </template>
    </div>

    <!-- Cases Section -->
    <div>
      <h4 class="text-base font-semibold text-gray-900 mb-3">Therapy Cases</h4>

      <div class="flex flex-wrap gap-3">
        <template v-if="therapy.cases?.length">
          <div
            v-for="l in therapy.cases"
            :key="l.id"
            :title="l.about ?? ''"
            class="bg-white px-4 py-3 rounded-lg border border-gray-200"
          >
            <span class="text-gray-700 font-medium capitalize">{{ l.name }}</span>
            <p v-if="l.about" class="text-sm text-gray-500 mt-1">{{ l.about }}</p>
          </div>
        </template>
        <div v-else class="w-full text-sm text-gray-500">
          No therapy cases have been added yet.
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import NameAndValue from '@/Components/NameAndValue.vue'
import SponsoredBadge from '@/Components/SponsoredBadge.vue'

defineProps({
  therapy: { default: null },
  therapyType: { type: String, default: 'individual' },
})
</script>