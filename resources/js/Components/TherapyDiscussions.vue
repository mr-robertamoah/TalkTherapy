<template>
  <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 mt-6">
    <PageSection title="Discussions">
      <div
        v-if="loader.show && loader.type == 'discussions'"
        class="text-center text-sm w-full my-4 text-green-600 bg-green-200"
      >
        getting discussions
      </div>
      <div
        class="flex gap-3 items-stretch overflow-x-auto w-full pb-2"
      >
        <template v-if="discussions.data?.length">
          <DiscussionBadge
            v-for="(item, idx) in discussions.data"
            :key="idx"
            :discussion="item"
            :show-details="true"
            :show-actions="$page.props.auth.user?.id == item.addedby?.userId"
            @onUpdate="(data) => $emit('on-update', data, idx)"
            @onDelete="(data) => $emit('on-delete', data, idx)"
            class="w-[85%] sm:w-[60%] shrink-0 border border-gray-200"
          />

          <div
            title="get more discussions"
            @click="$emit('get-discussions', computedTherapy)"
            v-if="discussions.page"
            class="cursor-pointer p-2 text-gray-600 font-bold"
          >
            ...
          </div>
        </template>
        <div v-else class="text-sm text-gray-600">
          no discussions
        </div>
      </div>
    </PageSection>
  </div>
</template>

<script setup>
import PageSection from '@/Components/PageSection.vue'
import DiscussionBadge from '@/Components/DiscussionBadge.vue'

defineProps({
  discussions: { default: () => ({ page: 1, data: [] }) },
  loader: { default: () => ({ show: false, type: '' }) },
  computedTherapy: { default: null },
})

defineEmits(['get-discussions', 'on-update', 'on-delete'])
</script>