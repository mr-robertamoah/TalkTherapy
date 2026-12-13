<template>
  <!-- Recent Sessions -->
  <div id="therapy-sessions-id" class="relative"></div>
  <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 mt-6">
    <PageSection title="Most Recent Sessions">
      <div
        v-if="recentSessions?.length"
        class="flex gap-3 items-stretch overflow-x-auto w-full pb-2"
      >
        <SessionBadge
          v-for="(item, idx) in recentSessions"
          :key="idx"
          :session="item"
          :therapy="therapy"
          :listen="false"
          @on-update="(item) => $emit('on-update', item)"
          @on-delete="(item) => $emit('on-delete', item)"
          class="w-[85%] sm:w-[60%] shrink-0 border border-gray-200"
        />
      </div>
      <div v-else class="text-sm text-gray-600">
        no recent sessions
      </div>
    </PageSection>
  </div>

  <!-- Recent Topics -->
  <div id="therapy-topics-id" class="relative"></div>
  <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 mt-6">
    <PageSection title="Most Recent Topics">
      <div
        v-if="recentTopics?.length"
        class="flex gap-3 items-stretch overflow-x-auto w-full pb-2"
      >
        <TopicBadge
          v-for="(item, idx) in recentTopics"
          :key="idx"
          :topic="item"
          :therapy="therapy"
          @on-update="(item) => $emit('on-update', item)"
          @on-delete="(item) => $emit('on-delete', item)"
          class="w-[85%] sm:w-[60%] shrink-0 border border-gray-200"
        />
      </div>
      <div v-else class="text-sm text-gray-600">
        no recent topics
      </div>
    </PageSection>
  </div>
</template>

<script setup>
import PageSection from '@/Components/PageSection.vue'
import SessionBadge from '@/Components/SessionBadge.vue'
import TopicBadge from '@/Components/TopicBadge.vue'

defineProps({
  recentSessions: { default: () => [] },
  recentTopics: { default: () => [] },
  therapy: { default: null },
})

defineEmits(['on-update', 'on-delete'])
</script>
