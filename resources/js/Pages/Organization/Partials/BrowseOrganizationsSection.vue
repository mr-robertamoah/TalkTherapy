<script setup>
// The browse lists on My Organizations: verified organisations to apply to -- as a counsellor (`as="counsellor"`,
// TT-6.5b, providers) or as a member (`as="member"`, SCRUM-169/TT-6.5c2, consumers open to self-applications).
// SCRUM-520: one component for both (they were two near-copies, both titled "Browse Organizations"), each with its own
// title, and a search by name (?search= on organizations.index -- the lists are paginated, so it's the server's).
// useAlert() is deliberately non-singleton -- only the parent MyOrganizations.vue mounts an <Alert>. Emit up instead.
// 'applied' (SCRUM-415): the parent reloads the pending-applications list to show the new application.
import { computed, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import PageSection from '@/Components/PageSection.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import { t } from '@/Support/i18n';

const props = defineProps({
    // counsellor | member
    as: {
        type: String,
        required: true,
        validator: (value) => ['counsellor', 'member'].includes(value),
    },
})

const emit = defineEmits(['alert', 'applied'])

const SEARCH_DELAY_MS = 300

const searchId = `organization-search-${useId()}`
const forMember = computed(() => props.as === 'member')
const organizations = ref([])
const nextPageUrl = ref(null)
const loading = ref(false)
const loadingMore = ref(false)
const applyingId = ref(null)
const search = ref('')
// The search the list on screen is for (the empty-state wording names it).
const shownSearch = ref('')
let timer = null
// Only the latest search's answer is shown, whichever arrives last.
let latest = 0

// selfApplyEnabled isn't a directory query param (only isProvider/isConsumer/search are) -- filtered client-side so an
// organisation with self-apply off is never shown to a member with a doomed apply button; the backend's
// EnsureOrganizationCanReceiveMemberApplicationsAction still enforces this too.
const shown = computed(() => (forMember.value ? organizations.value.filter((organization) => organization.selfApplyEnabled) : organizations.value))

async function load() {
    const ticket = ++latest
    const term = search.value.trim()
    loading.value = true

    const params = { [forMember.value ? 'isConsumer' : 'isProvider']: true, ...(term ? { search: term } : {}) }

    await axios.get(route('organizations.index', params))
        .then((res) => {
            if (ticket !== latest) return
            organizations.value = [...res.data.data]
            nextPageUrl.value = res.data.links?.next ?? null
            shownSearch.value = term
        })
        .finally(() => {
            if (ticket === latest) loading.value = false
        })
}

watch(search, () => {
    clearTimeout(timer)
    timer = setTimeout(load, SEARCH_DELAY_MS)
})

async function loadMore() {
    if (!nextPageUrl.value) return

    loadingMore.value = true
    await axios.get(nextPageUrl.value)
        .then((res) => {
            organizations.value = [...organizations.value, ...res.data.data]
            nextPageUrl.value = res.data.links?.next ?? null
        })
        .finally(() => {
            loadingMore.value = false
        })
}

async function apply(organization) {
    applyingId.value = organization.id
    const url = forMember.value
        ? route('organizations.members.apply', { organizationId: organization.id })
        : route('organizations.counsellors.apply', { organizationId: organization.id })

    await axios.post(url)
        .then(() => {
            emit('alert', { type: 'success', message: t('organizations.mine.applied', { name: organization.name }) })
            emit('applied')
        })
        .catch((err) => {
            emit('alert', { type: 'failed', message: err.response?.data?.message ?? t('organizations.mine.apply_failed') })
        })
    applyingId.value = null
}

onMounted(load)
onBeforeUnmount(() => clearTimeout(timer))
</script>

<template>
    <PageSection :title="forMember ? t('organizations.mine.browse_consumer_title') : t('organizations.mine.browse_provider_title')">
        <p class="mb-4 text-sm text-gray-600">{{ forMember ? t('organizations.mine.browse_consumer_intro') : t('organizations.mine.browse_provider_intro') }}</p>

        <form role="search" class="mb-4 max-w-sm" @submit.prevent="load">
            <InputLabel :for="searchId" :value="t('organizations.mine.search_label')" />
            <TextInput :id="searchId" v-model="search" type="search" class="mt-1 block w-full" maxlength="100" :placeholder="t('organizations.mine.search_placeholder')" />
        </form>

        <div v-if="loading" class="text-center py-8 text-gray-500" role="status">{{ t('organizations.loading') }}</div>
        <div v-else-if="!shown.length" class="text-center py-8 text-gray-500" role="status">
            {{ shownSearch ? t('organizations.mine.no_matches', { search: shownSearch }) : (forMember ? t('organizations.mine.browse_consumer_empty') : t('organizations.mine.browse_provider_empty')) }}
        </div>

        <div v-else class="space-y-3">
            <div v-for="organization in shown" :key="organization.id" class="border border-gray-200 rounded-lg p-4 flex flex-wrap items-center justify-between gap-3">
                <div class="min-w-0">
                    <div class="text-sm font-semibold text-gray-900 break-words">{{ organization.name }}</div>
                    <div v-if="organization.description" class="text-xs text-gray-600 mt-1">{{ organization.description }}</div>
                </div>
                <PrimaryButton
                    :busy="applyingId === organization.id"
                    :aria-label="t('organizations.mine.apply_to', { name: organization.name })"
                    @click="() => apply(organization)"
                >{{ t('organizations.mine.apply') }}</PrimaryButton>
            </div>

            <div v-if="nextPageUrl" class="text-center mt-4">
                <button type="button" :disabled="loadingMore" class="min-h-[44px] px-2 text-sm text-blue-600 hover:underline" @click="loadMore">
                    {{ loadingMore ? t('organizations.loading') : t('organizations.mine.load_more') }}
                </button>
            </div>
        </div>
    </PageSection>
</template>
