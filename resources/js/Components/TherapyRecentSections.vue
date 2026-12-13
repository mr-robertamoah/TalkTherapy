<template>
  <!-- SCRUM-515: compact cards in the page's grid (side by side from lg), each a plain list -- no sideways scrolling.
       Each session's "show details" opens it. -->
  <PageSection id="therapy-sessions-id" :title="t('therapy.page.sessions.title')" class="min-w-0">
    <ul v-if="recentSessions?.length" class="space-y-3">
      <li v-for="(item, idx) in recentSessions" :key="item.id ?? idx">
        <SessionBadge
          :session="item"
          :therapy="therapy"
          :listen="false"
          @on-update="(item) => $emit('on-update', item)"
          @on-delete="(item) => $emit('on-delete', item)"
          class="w-full border border-gray-200"
        />
      </li>
    </ul>
    <p v-else class="text-sm text-gray-600">{{ t('therapy.page.sessions.empty') }}</p>
  </PageSection>

  <PageSection id="therapy-topics-id" :title="t('therapy.page.topics.title')" class="min-w-0">
    <ul v-if="recentTopics?.length" class="space-y-3">
      <li v-for="(item, idx) in recentTopics" :key="item.id ?? idx">
        <TopicBadge
          :topic="item"
          :therapy="therapy"
          @on-update="(item) => $emit('on-update', item)"
          @on-delete="(item) => $emit('on-delete', item)"
          class="w-full border border-gray-200"
        />
      </li>
    </ul>
    <p v-else class="text-sm text-gray-600">{{ t('therapy.page.topics.empty') }}</p>
  </PageSection>
</template>

<script setup>
import PageSection from '@/Components/PageSection.vue'
import SessionBadge from '@/Components/SessionBadge.vue'
import TopicBadge from '@/Components/TopicBadge.vue'
import { t } from '@/Support/i18n'

defineProps({
  recentSessions: { default: () => [] },
  recentTopics: { default: () => [] },
  therapy: { default: null },
})

defineEmits(['on-update', 'on-delete'])
</script>
