<script setup>
import { computed } from 'vue'
import useCalendar from '@/Composables/useCalendar'
import { t } from '@/Support/i18n'

// SCRUM-213/TT-2.6b: drill-through only, deliberately no session-mutation actions here (accept/
// reject/end/etc. already live on the underlying Therapy/GroupTherapy page) -- mirrors
// SessionBadge.vue's status color/label conventions at a smaller, calendar-cell-appropriate scale.
// SCRUM-521 (UI-12): a real button (Tab, Enter/Space), named with its time, session, therapy, kind and status; opens
// that session (Calendar.vue). `wide` is the phone agenda's full-width row.
const props = defineProps({
  event: { required: true },
  wide: { type: Boolean, default: false },
})

defineEmits(['click'])

const { toLocalDate, format } = useCalendar()

function getStatusColor(status) {
  const colors = {
    PENDING: 'bg-yellow-500',
    IN_SESSION: 'bg-green-500',
    IN_SESSION_CONFIRMATION: 'bg-blue-500',
    HELD: 'bg-gray-500',
    HELD_CONFIRMATION: 'bg-purple-500',
    FAILED: 'bg-red-500',
    ABANDONED: 'bg-orange-500',
  }
  return colors[status] || 'bg-gray-500'
}

const statusLabel = computed(() => ({
  PENDING: t('calendar.status.pending'),
  IN_SESSION: t('calendar.status.in_session'),
  IN_SESSION_CONFIRMATION: t('calendar.status.in_session_confirmation'),
  HELD: t('calendar.status.held'),
  HELD_CONFIRMATION: t('calendar.status.held_confirmation'),
  FAILED: t('calendar.status.failed'),
  ABANDONED: t('calendar.status.abandoned'),
}[props.event.status] ?? ''))

const typeLabel = computed(() => (props.event.forType === 'group' ? t('calendar.event.group') : t('calendar.event.individual')))

const startTimeLabel = computed(() => {
  const date = toLocalDate(props.event.startTime)
  return date ? format(date, 'h:mm a') : ''
})

const accessibleName = computed(() => t('calendar.event.label', {
  time: startTimeLabel.value,
  name: props.event.name ?? '',
  therapy: props.event.for?.name ?? '',
  type: typeLabel.value,
  status: statusLabel.value,
}))
</script>

<template>
  <button
    type="button"
    @click="$emit('click', event)"
    class="block w-full min-w-0 text-left rounded select-none hover:opacity-80 transition-opacity duration-150 focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-indigo-500"
    :class="[getStatusColor(event.status), wide ? 'p-2.5 text-sm' : 'p-1.5 text-xs']"
    :aria-label="accessibleName"
    :title="accessibleName"
  >
    <span class="flex items-center justify-between gap-1 text-white">
      <span class="font-semibold shrink-0">{{ startTimeLabel }}</span>
      <span
        class="text-[10px] uppercase tracking-wide px-1 rounded shrink-0"
        :class="event.forType === 'group' ? 'bg-white text-gray-900' : 'bg-gray-900 text-white'"
      >{{ typeLabel }}</span>
    </span>
    <span class="block text-white truncate">{{ event.name }}</span>
    <span class="block text-white/80 truncate" :class="wide ? 'text-xs' : 'text-[11px]'">{{ event.for?.name }}</span>
  </button>
</template>
