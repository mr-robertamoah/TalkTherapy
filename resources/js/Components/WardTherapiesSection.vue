<script setup>
// SCRUM-524: a guardian's wards' therapies and groups on the guardian hub, from the same endpoints (and so the same
// queries and resources) the Therapies page's ward section uses -- api.therapies.ward and api.group.therapies.ward --
// so a guardian sees exactly what they saw there, no more. Each group keeps its video consent button (SCRUM-313).
import { onMounted, reactive, ref } from 'vue'
import axios from 'axios'
import MiniTherapyComponent from '@/Components/MiniTherapyComponent.vue'
import MiniGroupTherapyComponent from '@/Components/MiniGroupTherapyComponent.vue'
import GroupVideoConsentModal from '@/Components/GroupVideoConsentModal.vue'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import { t } from '@/Support/i18n'

// One paged list per kind: page is the next page to fetch, 0 once the last one is in.
function pagedList(routeName) {
    const list = reactive({ items: [], page: 1, loading: false, failed: false })

    list.load = async () => {
        if (!list.page || list.loading) return
        list.loading = true
        list.failed = false
        try {
            const res = await axios.get(route(routeName, { page: list.page }))
            list.items = list.page === 1 ? [...res.data.data] : [...list.items, ...res.data.data]
            list.page = res.data?.links?.next ? list.page + 1 : 0
        } catch {
            list.failed = true
        } finally {
            list.loading = false
        }
    }

    return list
}

const lists = [
    { key: 'individual', title: () => t('guardian.therapies.individual'), empty: () => t('guardian.therapies.empty_individual'), list: pagedList('api.therapies.ward') },
    { key: 'groups', title: () => t('guardian.therapies.groups'), empty: () => t('guardian.therapies.empty_groups'), list: pagedList('api.group.therapies.ward') },
]

const videoConsentGroup = ref(null)

onMounted(() => lists.forEach(({ list }) => list.load()))
</script>

<template>
    <div class="space-y-6">
        <div v-for="kind in lists" :key="kind.key">
            <h4 class="text-base font-medium text-gray-900">{{ kind.title() }}</h4>

            <p v-if="kind.list.loading && !kind.list.items.length" class="mt-2 text-sm text-gray-600" role="status">{{ t('guardian.therapies.loading') }}</p>
            <div v-else-if="kind.list.failed && !kind.list.items.length" class="mt-2 text-sm text-gray-700" role="alert">
                {{ t('guardian.therapies.load_failed') }}
                <SecondaryButton class="ms-2" type="button" @click="kind.list.load">{{ t('guardian.therapies.try_again') }}</SecondaryButton>
            </div>
            <p v-else-if="!kind.list.items.length" class="mt-2 text-sm text-gray-600">{{ kind.empty() }}</p>

            <div v-else class="mt-2 pb-2 overflow-x-auto flex gap-4 items-stretch">
                <template v-if="kind.key === 'individual'">
                    <MiniTherapyComponent
                        v-for="therapy in kind.list.items"
                        :key="therapy.id"
                        :therapy="therapy"
                        class="w-[280px] sm:w-[320px] shrink-0"
                    />
                </template>
                <template v-else>
                    <div v-for="group in kind.list.items" :key="group.id" class="w-[280px] sm:w-[320px] shrink-0">
                        <MiniGroupTherapyComponent :groupTherapy="group" />
                        <div class="mt-2 text-center">
                            <button
                                type="button"
                                class="min-h-[44px] px-2 text-sm font-medium text-orange-700 hover:underline focus:outline-none focus:ring-2 focus:ring-indigo-500 rounded"
                                :aria-label="t('guardian.therapies.video_consent_label', { name: group.name })"
                                @click="videoConsentGroup = group"
                            >{{ t('guardian.therapies.video_consent') }}</button>
                        </div>
                    </div>
                </template>
                <div v-if="kind.list.page" class="flex shrink-0 items-center">
                    <SecondaryButton type="button" :busy="kind.list.loading" @click="kind.list.load">{{ t('guardian.therapies.load_more') }}</SecondaryButton>
                </div>
            </div>
        </div>

        <GroupVideoConsentModal
            :show="!!videoConsentGroup"
            :group-therapy="videoConsentGroup"
            @close="videoConsentGroup = null"
        />
    </div>
</template>
