<script setup>
// SCRUM-501 (TT-4.43c): the counsellor dashboard's "Open to offers" -- private therapies whose clients asked counsellors
// to offer help (GetTherapiesOpenToOffersAction). The first page comes with the dashboard; "Show more" loads the next
// pages from counsellor.open_to_offers with the same seed, so the order stays put. Only shown while the counsellor may
// take on clients (the dashboard sends null otherwise).
import { ref } from 'vue'
import axios from 'axios'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import OfferPreviewCard from '@/Components/OpenToOffers/OfferPreviewCard.vue'
import { t, tChoice } from '@/Support/i18n'

const props = defineProps({
    // { total, seed, hasMore, items }
    section: { type: Object, required: true },
})

const items = ref([...props.section.items])
const page = ref(1)
const hasMore = ref(!!props.section.hasMore)
const loading = ref(false)
const failed = ref(false)

async function loadMore() {
    loading.value = true
    failed.value = false
    await axios.get(route('counsellor.open_to_offers', { seed: props.section.seed, page: page.value + 1 }))
        .then((res) => {
            const known = new Set(items.value.map((item) => item.id))
            items.value = [...items.value, ...res.data.data.filter((item) => !known.has(item.id))]
            page.value = res.data.meta.current_page
            hasMore.value = res.data.meta.current_page < res.data.meta.last_page
        })
        .catch(() => { failed.value = true })
        .finally(() => { loading.value = false })
}
</script>

<template>
    <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm sm:p-5" aria-labelledby="open-to-offers">
        <div class="flex items-baseline justify-between gap-2">
            <h3 id="open-to-offers" class="text-base font-semibold text-gray-900">{{ t('offers.list.title') }}</h3>
            <span v-if="section.total" class="text-sm text-gray-600">{{ tChoice('offers.list.count', section.total, { count: section.total }) }}</span>
        </div>
        <p class="mt-1 text-sm text-gray-600">{{ t('offers.list.intro') }}</p>
        <p v-if="!items.length" class="mt-3 text-sm text-gray-600">{{ t('offers.list.empty') }}</p>
        <div v-else class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
            <OfferPreviewCard v-for="item in items" :key="item.id" :therapy="item" />
        </div>
        <div v-if="hasMore" class="mt-4 text-center">
            <SecondaryButton type="button" :disabled="loading" @click="loadMore">{{ loading ? t('offers.list.loading') : t('offers.list.more') }}</SecondaryButton>
        </div>
        <p v-if="failed" class="mt-2 text-center text-sm text-red-700" role="alert">{{ t('offers.list.failed') }}</p>
    </section>
</template>
