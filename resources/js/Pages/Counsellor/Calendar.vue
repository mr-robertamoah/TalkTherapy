<script setup>
import { ref, computed, watch } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import Card from '@/Components/Card.vue'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import CalendarWeekView from '@/Components/CalendarWeekView.vue'
import CalendarMonthView from '@/Components/CalendarMonthView.vue'
import CalendarAgendaView from '@/Components/CalendarAgendaView.vue'
import useCalendar from '@/Composables/useCalendar'
import useAlert from '@/Composables/useAlert'
import Alert from '@/Components/Alert.vue'
import { calendarEventTarget, filterCalendarSessions } from '@/Support/calendarAgenda'
import { t } from '@/Support/i18n'

// SCRUM-213/TT-2.6b: fetches its own range-scoped data client-side (no session data is passed as
// an Inertia prop) -- matches this feature's own "never the counsellor's entire session history
// in one payload" requirement. Drill-through only: clicking an event navigates to the underlying
// Therapy/GroupTherapy page, where the real session actions (accept/reject/counter-offer/end/etc.)
// already live -- no session-mutation action exists on this page.
// SCRUM-521 (UI-12): below sm the calendar is an agenda list (CalendarAgendaView), the grids from sm up; the arrows and
// filters are named; an event opens its session (the therapy page with ?session=<id>, see useLinkedSession).
const {
  weekRange, monthRange, daysInRange, toApiDate, addWeeks, addMonths, format, toLocalDate,
} = useCalendar()
const { alertData, setFailedAlertData, clearAlertData } = useAlert()

const viewMode = ref('week')
const anchorDate = ref(new Date())
const sessions = ref([])
const loading = ref(false)
const typeFilter = ref('all')
const timeFilter = ref('all')

const viewItems = computed(() => [
  { id: 'week', name: t('calendar.views.week') },
  { id: 'month', name: t('calendar.views.month') },
])

const previousLabel = computed(() => (viewMode.value === 'week' ? t('calendar.nav.previous_week') : t('calendar.nav.previous_month')))
const nextLabel = computed(() => (viewMode.value === 'week' ? t('calendar.nav.next_week') : t('calendar.nav.next_month')))

// The phone agenda lists only the month's own days in the month view (the grid shows the padding days dimmed).
const agendaStart = computed(() => (viewMode.value === 'month' ? new Date(anchorDate.value.getFullYear(), anchorDate.value.getMonth(), 1) : null))
const agendaEnd = computed(() => (viewMode.value === 'month' ? new Date(anchorDate.value.getFullYear(), anchorDate.value.getMonth() + 1, 0) : null))

const currentRange = computed(() => (
  viewMode.value === 'week' ? weekRange(anchorDate.value) : monthRange(anchorDate.value)
))

const days = computed(() => daysInRange(currentRange.value.start, currentRange.value.end))

const rangeLabel = computed(() => {
  if (viewMode.value === 'month') return format(anchorDate.value, 'MMMM yyyy')
  return `${format(currentRange.value.start, 'd MMM')} – ${format(currentRange.value.end, 'd MMM yyyy')}`
})

const filteredSessions = computed(() => filterCalendarSessions(sessions.value, {
  type: typeFilter.value,
  time: timeFilter.value,
  toDate: toLocalDate,
}))

async function fetchSessions() {
  loading.value = true

  await axios.get(route('api.sessions.calendar', {
    startDate: toApiDate(currentRange.value.start),
    endDate: toApiDate(currentRange.value.end),
  }))
    .then((res) => {
      sessions.value = res.data.sessions
    })
    .catch((err) => {
      console.log(err)
      setFailedAlertData({
        message: err.response?.data?.message ?? t('calendar.load_failed'),
      })
    })

  loading.value = false
}

watch(currentRange, fetchSessions, { immediate: true })

function goToPrevious() {
  anchorDate.value = viewMode.value === 'week' ? addWeeks(anchorDate.value, -1) : addMonths(anchorDate.value, -1)
}

function goToNext() {
  anchorDate.value = viewMode.value === 'week' ? addWeeks(anchorDate.value, 1) : addMonths(anchorDate.value, 1)
}

function goToToday() {
  anchorDate.value = new Date()
}

function clickedEvent(session) {
  const target = calendarEventTarget(session)
  if (target) router.get(route(...target))
}
</script>

<template>
  <Head :title="t('calendar.title')" />

  <AuthenticatedLayout>
    <template #header>
      <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ t('calendar.title') }}</h2>
    </template>

    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 mt-6 space-y-4">
      <Card class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end sm:justify-between">
        <div class="flex flex-wrap items-center gap-2" role="group" :aria-label="t('calendar.nav.label')">
          <SecondaryButton :aria-label="previousLabel" :title="previousLabel" @click="goToPrevious"><span aria-hidden="true">&larr;</span></SecondaryButton>
          <SecondaryButton @click="goToToday">{{ t('calendar.nav.today') }}</SecondaryButton>
          <SecondaryButton :aria-label="nextLabel" :title="nextLabel" @click="goToNext"><span aria-hidden="true">&rarr;</span></SecondaryButton>
          <div class="text-gray-700 font-semibold ml-1" aria-live="polite">{{ rangeLabel }}</div>
        </div>

        <div class="grid grid-cols-2 gap-2 sm:flex sm:flex-wrap sm:items-end">
          <div class="col-span-2 flex rounded-lg overflow-hidden border border-gray-200 sm:col-span-1 self-end" role="group" :aria-label="t('calendar.views.label')">
            <button
              v-for="item in viewItems"
              :key="item.id"
              type="button"
              @click="viewMode = item.id"
              :aria-pressed="viewMode === item.id"
              class="flex-1 min-h-[44px] py-1.5 px-3 text-sm capitalize transition-colors duration-150 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-indigo-500"
              :class="viewMode === item.id ? 'bg-gray-700 text-white' : 'text-gray-600 hover:bg-gray-100'"
            >{{ item.name }}</button>
          </div>

          <div class="min-w-0">
            <label for="calendar-type-filter" class="block text-xs font-medium text-gray-600 mb-1">{{ t('calendar.filters.type') }}</label>
            <select id="calendar-type-filter" v-model="typeFilter" class="w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm text-sm">
              <option value="all">{{ t('calendar.filters.type_all') }}</option>
              <option value="individual">{{ t('calendar.filters.type_individual') }}</option>
              <option value="group">{{ t('calendar.filters.type_group') }}</option>
            </select>
          </div>
          <div class="min-w-0">
            <label for="calendar-time-filter" class="block text-xs font-medium text-gray-600 mb-1">{{ t('calendar.filters.time') }}</label>
            <select id="calendar-time-filter" v-model="timeFilter" class="w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm text-sm">
              <option value="all">{{ t('calendar.filters.time_all') }}</option>
              <option value="upcoming">{{ t('calendar.filters.time_upcoming') }}</option>
              <option value="past">{{ t('calendar.filters.time_past') }}</option>
            </select>
          </div>
        </div>
      </Card>

      <div v-if="loading" class="text-center text-sm text-gray-500 py-8" role="status">{{ t('calendar.loading') }}</div>

      <template v-else>
        <!-- Phones: the agenda (it has its own empty message). -->
        <CalendarAgendaView
          class="sm:hidden"
          :events="filteredSessions"
          :start="agendaStart"
          :end="agendaEnd"
          @clicked-event="clickedEvent"
        />

        <!-- From sm up: the week or month grid. -->
        <div class="hidden sm:block space-y-4">
          <Card v-if="!filteredSessions.length" class="text-center text-sm text-gray-500">
            {{ t('calendar.empty') }}
          </Card>

          <CalendarWeekView
            v-if="viewMode === 'week'"
            :days="days"
            :events="filteredSessions"
            @clicked-event="clickedEvent"
          />
          <CalendarMonthView
            v-else
            :days="days"
            :events="filteredSessions"
            :current-month="anchorDate"
            @clicked-event="clickedEvent"
          />
        </div>
      </template>
    </div>

    <Alert
      :show="alertData.show"
      :type="alertData.type"
      :message="alertData.message"
      :time="alertData.time"
      @close="clearAlertData"
    />
  </AuthenticatedLayout>
</template>
