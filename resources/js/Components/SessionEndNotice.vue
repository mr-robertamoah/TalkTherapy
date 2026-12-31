<script setup>
// SCRUM-558: one line under a session waiting for its end to be confirmed -- an administrator is deciding it, or when it
// is confirmed automatically unless someone confirms it or raises a concern (Support/sessionStatus.js sessionEndNotice).
// In the viewer's own time, with its zone named. Solid, wraps at 390px; nothing when there is nothing to say.
import { computed } from 'vue'
import { t } from '@/Support/i18n'
import useFormat from '@/Composables/useFormat'
import { sessionEndNotice } from '@/Support/sessionStatus'

const props = defineProps({
    session: { type: Object, default: null },
})

const { formatDateTime } = useFormat()

const notice = computed(() => sessionEndNotice(props.session))
const text = computed(() => {
    if (notice.value?.kind === 'review') return t('sessions.end_notice.review')
    if (notice.value?.kind === 'due') return t('sessions.end_notice.due')
    if (notice.value?.kind === 'deadline') {
        const date = formatDateTime(notice.value.at, {
            weekday: 'short', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit', timeZoneName: 'short',
        })

        return t('sessions.end_notice.deadline', { date })
    }

    return ''
})
</script>

<template>
    <p
        v-if="text"
        class="mt-2 break-words rounded-md border px-2 py-1 text-xs"
        :class="notice.kind === 'review' ? 'border-indigo-200 bg-indigo-50 text-indigo-900' : 'border-amber-200 bg-amber-50 text-amber-900'"
    >{{ text }}</p>
</template>
