<script setup>
import { computed } from 'vue'
import CalendarEvent from '@/Components/CalendarEvent.vue'
import useCalendar from '@/Composables/useCalendar'
import { groupEventsByDay } from '@/Support/calendarAgenda'
import { t } from '@/Support/i18n'

// SCRUM-521 (UI-12): the calendar below the sm breakpoint -- a plain list of the days that have sessions, each with its
// sessions in time order, so nothing scrolls sideways on a phone. `start`/`end` bound the days listed (the month view
// passes its own month, so the padding days of the weeks around it aren't listed twice).
const props = defineProps({
  events: { type: Array, default: () => [] },
  start: { type: Date, default: null },
  end: { type: Date, default: null },
})

defineEmits(['clicked-event'])

const { toLocalDate, format, isSameDay } = useCalendar()

const days = computed(() => groupEventsByDay(props.events, { toDate: toLocalDate, start: props.start, end: props.end }))

const today = new Date()
</script>

<template>
  <div>
    <ol v-if="days.length" class="space-y-3">
      <li v-for="day in days" :key="day.key">
        <section class="bg-white rounded-lg shadow-sm border border-gray-200 p-3" :aria-labelledby="`agenda-day-${day.key}`">
          <h3 :id="`agenda-day-${day.key}`" class="flex items-baseline gap-2 text-sm font-semibold text-gray-700 mb-2">
            <span>{{ format(day.date, 'EEEE d MMM') }}</span>
            <span
              v-if="isSameDay(day.date, today)"
              class="text-xs font-medium text-blue-700 bg-blue-50 border border-blue-200 rounded px-1.5"
            >{{ t('calendar.today_marker') }}</span>
          </h3>
          <ul class="space-y-2">
            <li v-for="event in day.events" :key="event.id">
              <CalendarEvent :event="event" wide @click="$emit('clicked-event', event)" />
            </li>
          </ul>
        </section>
      </li>
    </ol>
    <p v-else class="bg-white rounded-lg shadow-sm border border-gray-200 p-4 text-center text-sm text-gray-500">{{ t('calendar.empty') }}</p>
  </div>
</template>
