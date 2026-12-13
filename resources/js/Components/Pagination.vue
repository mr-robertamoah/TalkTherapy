<script setup>
// Takes a Laravel paginator's own `meta` object (current_page/last_page/links, from
// `$resource->response()->getData(true)`) and just renders it -- no page-tracking state of its
// own, so it works identically regardless of how the parent fetches each page.
// SCRUM-527: a <nav> landmark with a list, the current page marked (aria-current), each target at least 44px, and no
// v-html: the paginator's labels are read as plain text (Support/pagination.js), "previous" and "next" worded here.
import { computed } from 'vue'
import { paginationItems } from '@/Support/pagination'
import { t } from '@/Support/i18n'

const props = defineProps({
    meta: {
        type: Object,
        required: true,
    },
    // The landmark's name, when a page has more than one list (e.g. "Payout history pages").
    label: {
        type: String,
        default: '',
    },
})

const emit = defineEmits(['navigate'])

const items = computed(() => paginationItems(props.meta?.links))

function text(item) {
    if (item.kind === 'previous') return t('ui.pagination.previous')
    if (item.kind === 'next') return t('ui.pagination.next')

    return item.label
}

function spoken(item) {
    if (item.kind === 'page' && item.page) return t('ui.pagination.page', { page: item.page })

    return undefined
}
</script>

<template>
    <nav v-if="meta.last_page > 1" :aria-label="label || t('ui.pagination.label')" class="mt-4">
        <ul class="flex items-center justify-center flex-wrap gap-1">
            <li v-for="item in items" :key="item.key">
                <span
                    v-if="item.kind === 'gap'"
                    aria-hidden="true"
                    class="inline-flex items-center justify-center min-w-[44px] min-h-[44px] text-sm text-gray-500"
                >{{ item.label }}</span>
                <button
                    v-else
                    type="button"
                    :disabled="!item.url || item.active"
                    :aria-current="item.active ? 'page' : undefined"
                    :aria-label="spoken(item)"
                    @click="() => emit('navigate', item.url)"
                    class="inline-flex items-center justify-center min-w-[44px] min-h-[44px] px-3 text-sm rounded-md border transition ease-in-out duration-150 focus:outline-none focus:ring-2 focus:ring-gray-500 focus:ring-offset-1"
                    :class="item.active
                        ? 'bg-gray-800 text-white border-gray-800 cursor-default'
                        : (item.url ? 'bg-white text-gray-700 border-gray-300 hover:bg-gray-50' : 'bg-gray-50 text-gray-400 border-gray-200 cursor-not-allowed')"
                >{{ text(item) }}</button>
            </li>
        </ul>
    </nav>
</template>
