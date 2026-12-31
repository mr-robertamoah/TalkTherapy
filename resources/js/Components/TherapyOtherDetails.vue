<template>
  <!-- SCRUM-515: the "Other details" section's content (the page's disclosure is its card and heading).
       SCRUM-606: compact rows, one column on a phone and two from sm; each says "On" or "Off" in words, not only by
       colour (so the old colour legend is gone). -->
  <div class="w-full" id="therapy_other_details">
    <h4 class="mb-2 text-sm font-semibold text-gray-900">{{ t('therapy.page.settings.title') }}</h4>

    <ul class="grid grid-cols-1 gap-2 sm:grid-cols-2 sm:gap-3">
      <li
        v-for="setting in settings"
        :key="setting.key"
        class="flex min-w-0 items-center justify-between gap-3 rounded-md border border-gray-200 bg-white px-3 py-2 sm:px-4 sm:py-3"
      >
        <div class="min-w-0">
          <span class="block text-sm font-medium text-gray-800">{{ setting.label }}</span>
          <span class="block text-xs text-gray-500 sm:text-sm">{{ setting.hint }}</span>
        </div>
        <span
          class="inline-flex shrink-0 items-center gap-1.5 rounded-full px-2 py-0.5 text-xs font-semibold"
          :class="setting.on ? 'bg-green-50 text-green-800' : 'bg-gray-100 text-gray-700'"
        >
          <span class="h-2 w-2 rounded-full" :class="setting.on ? 'bg-green-600' : 'bg-gray-400'" aria-hidden="true"></span>
          {{ setting.on ? t('therapy.page.settings.on') : t('therapy.page.settings.off') }}
        </span>
      </li>
    </ul>
  </div>
</template>

<script setup>
import { computed } from 'vue'
import { t } from '@/Support/i18n'

const props = defineProps({
  therapy: { default: null },
  therapyType: { type: String, default: 'individual' },
})

const settings = computed(() => {
  const group = props.therapyType === 'group'
  const list = [
    { key: 'anonymous', label: t('therapy.page.settings.anonymous'), hint: t('therapy.page.settings.anonymous_hint'), on: !!props.therapy?.anonymous },
    { key: 'in_person', label: t('therapy.page.settings.in_person'), hint: t('therapy.page.settings.in_person_hint'), on: !!props.therapy?.allowInPerson },
    { key: 'public', label: t('therapy.page.settings.public'), hint: t('therapy.page.settings.public_hint'), on: !!props.therapy?.public },
  ]
  if (group) list.push({ key: 'open_join', label: t('therapy.page.settings.open_join'), hint: t('therapy.page.settings.open_join_hint'), on: !!props.therapy?.allowAnyone })

  return list
})
</script>
