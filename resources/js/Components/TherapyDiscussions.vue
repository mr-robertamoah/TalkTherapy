<template>
  <!-- SCRUM-515: a compact card in the page's grid; the discussions wrap into columns instead of scrolling sideways. -->
  <PageSection :title="t('therapy.page.discussions.title')" class="min-w-0">
    <p v-if="loader.show && loader.type == 'discussions'" class="mb-3 text-sm text-gray-600" role="status">
      {{ t('therapy.page.discussions.loading') }}
    </p>
    <template v-if="discussions.data?.length">
      <ul class="grid gap-3 sm:grid-cols-2">
        <li v-for="(item, idx) in discussions.data" :key="item.id ?? idx">
          <DiscussionBadge
            :discussion="item"
            :show-details="true"
            :show-actions="$page.props.auth.user?.id == item.addedby?.userId"
            @onUpdate="(data) => $emit('on-update', data, idx)"
            @onDelete="(data) => $emit('on-delete', data, idx)"
            fill
          class="border border-gray-200"
          />
        </li>
      </ul>
      <div v-if="discussions.page" class="mt-3">
        <SecondaryButton @click="$emit('get-discussions', computedTherapy)">{{ t('therapy.page.discussions.more') }}</SecondaryButton>
      </div>
    </template>
    <div v-else class="space-y-3 text-sm text-gray-600">
      <p>{{ t('therapy.page.discussions.empty') }}</p>
      <!-- SCRUM-525: the next step, when the header offers it to this viewer. -->
      <SecondaryButton v-if="canCreate" @click="$emit('clicked-create-discussion')">{{ t('therapy.page.actions.create_discussion') }}</SecondaryButton>
    </div>
  </PageSection>
</template>

<script setup>
import PageSection from '@/Components/PageSection.vue'
import DiscussionBadge from '@/Components/DiscussionBadge.vue'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import { t } from '@/Support/i18n'

defineProps({
  discussions: { default: () => ({ page: 1, data: [] }) },
  loader: { default: () => ({ show: false, type: '' }) },
  computedTherapy: { default: null },
  canCreate: { type: Boolean, default: false },
})

defineEmits(['get-discussions', 'on-update', 'on-delete', 'clicked-create-discussion'])
</script>
