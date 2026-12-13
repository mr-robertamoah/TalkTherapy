<template>
  <!-- SCRUM-515: compact cards in the page's grid (side by side from lg), each a plain list -- no sideways scrolling.
       Each session's "show details" opens it. -->
  <!-- Each with the guided tour's empty anchor (it mounts into its target) just before it; one grid cell each. -->
  <div class="min-w-0">
  <div id="therapy-sessions-id" class="relative"></div>
  <PageSection :title="t('therapy.page.sessions.title')">
    <ul v-if="recentSessions?.length" class="space-y-3">
      <li v-for="(item, idx) in recentSessions" :key="item.id ?? idx">
        <SessionBadge
          :session="item"
          :therapy="therapy"
          :therapy-type="therapyType"
          :listen="false"
          @on-update="(item) => $emit('on-update', item)"
          @on-delete="(item) => $emit('on-delete', item)"
          fill
          class="border border-gray-200"
        />
      </li>
    </ul>
    <div v-else class="space-y-3 text-sm text-gray-600">
      <p>{{ t('therapy.page.sessions.empty') }}</p>
      <!-- SCRUM-525: the next step the header offers this viewer, if any. -->
      <SecondaryButton v-if="emptyActions.session === 'create_session'" @click="$emit('clicked-create-session')">{{ t('therapy.page.actions.create_session') }}</SecondaryButton>
      <SecondaryButton v-else-if="emptyActions.session === 'propose_time'" @click="$emit('clicked-propose-schedule')">{{ t('therapy.page.actions.propose_time') }}</SecondaryButton>
    </div>
  </PageSection>
  </div>

  <div class="min-w-0">
  <div id="therapy-topics-id" class="relative"></div>
  <PageSection :title="t('therapy.page.topics.title')">
    <ul v-if="recentTopics?.length" class="space-y-3">
      <li v-for="(item, idx) in recentTopics" :key="item.id ?? idx">
        <TopicBadge
          :topic="item"
          :therapy="therapy"
          @on-update="(item) => $emit('on-update', item)"
          @on-delete="(item) => $emit('on-delete', item)"
          fill
          class="border border-gray-200"
        />
      </li>
    </ul>
    <div v-else class="space-y-3 text-sm text-gray-600">
      <p>{{ t('therapy.page.topics.empty') }}</p>
      <template v-if="emptyActions.topic === 'open_chat'">
        <p>{{ t('therapy.page.topics.empty_hint') }}</p>
        <SecondaryButton @click="$emit('clicked-go-to-chat')">{{ t('therapy.page.actions.open_chat') }}</SecondaryButton>
      </template>
    </div>
  </PageSection>
  </div>
</template>

<script setup>
import PageSection from '@/Components/PageSection.vue'
import SessionBadge from '@/Components/SessionBadge.vue'
import TopicBadge from '@/Components/TopicBadge.vue'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import { t } from '@/Support/i18n'

defineProps({
  recentSessions: { default: () => [] },
  recentTopics: { default: () => [] },
  therapy: { default: null },
  therapyType: { type: String, default: 'individual' },
  // SCRUM-525: Support/therapyActions.js emptyListActions -- what an empty card offers.
  emptyActions: { default: () => ({ session: null, topic: null, discussion: null }) },
})

defineEmits(['on-update', 'on-delete', 'clicked-create-session', 'clicked-propose-schedule', 'clicked-go-to-chat'])
</script>
