<script setup>
// The person's own memberships. SCRUM-535: on each, "Let <organisation> see my name on what it pays for" -- off by
// default; while it's off the organisation's payment records say "Member". Turning it off takes effect at once, page
// and downloads alike. Never named for an anonymous therapy or group, whatever this says. Turning it on needs an active
// membership of an organisation that still exists, and an adult (canShareName); while it's on it can always be turned
// off. Answers go in the section's one status line (no flash), so this section has no alerts to pass up.
import { ref } from 'vue';
import PageSection from '@/Components/PageSection.vue';
import { t } from '@/Support/i18n';

const props = defineProps({
    initialMemberships: {
        type: Object,
        required: true,
    },
})

const memberships = ref([...props.initialMemberships.data])
const nextPageUrl = ref(props.initialMemberships.links?.next ?? null)
const loadingMore = ref(false)
const savingId = ref(null)
const notice = ref({ text: '', error: false })

// OrganizationMemberStatusEnum only has ACTIVE/ENDED -- a membership is active immediately on
// creation (CreateOrganizationMemberAction), there's no PENDING affiliation state to distinguish
// here (unlike the counsellor-compensation case, membership itself is never gated on billing
// config being set).
function statusLabel(membership) {
    return membership.status === 'ACTIVE' ? t('organizations.mine.memberships.active') : t('organizations.mine.memberships.ended')
}

function billingSummary(membership) {
    const billingConfig = membership.billingConfig
    if (!billingConfig) return t('organizations.mine.memberships.no_billing')
    if (billingConfig.mode === 'RETAINER') return t('organizations.mine.memberships.retainer')
    return billingConfig.per === 'PER_THERAPY'
        ? t('organizations.mine.memberships.pay_per_therapy')
        : t('organizations.mine.memberships.pay_per_session')
}

function isDeleted(membership) {
    return !!membership.organization?.deleted
}

function orgName(membership) {
    return isDeleted(membership) ? t('organizations.mine.memberships.deleted_organization') : membership.organization?.name
}

function showsNameSharing(membership) {
    return membership.nameSharedWithOrganization || membership.canShareName
}

function nameSharingLabel(membership) {
    return isDeleted(membership)
        ? t('organizations.mine.name_sharing.label_deleted')
        : t('organizations.mine.name_sharing.label', { name: orgName(membership) })
}

// A minor's active membership says why there is no box (only adults can be named).
function showsMinorNote(membership) {
    return !showsNameSharing(membership) && membership.nameSharingMinor && membership.status === 'ACTIVE' && !isDeleted(membership)
}

async function setNameSharing(membership, event) {
    const box = event.target
    const share = box.checked
    savingId.value = membership.id
    notice.value = { text: '', error: false }
    try {
        const res = await axios.post(route('organization_members.name_sharing', { organizationMemberId: membership.id }), { share })
        const updated = res.data.membership
        memberships.value = memberships.value.map((item) => (item.id === updated.id ? { ...item, ...updated } : item))
        notice.value = {
            text: share
                ? t('organizations.mine.name_sharing.turned_on', { name: orgName(membership) })
                : t('organizations.mine.name_sharing.turned_off', { name: orgName(membership) }),
            error: false,
        }
    } catch (err) {
        // Refused: the box goes back to what is saved.
        box.checked = !!membership.nameSharedWithOrganization
        const status = err?.response?.status
        notice.value = {
            text: status === 429
                ? t('organizations.mine.name_sharing.too_many')
                : ([404, 422].includes(status) && err.response.data?.message) || t('organizations.mine.name_sharing.failed'),
            error: true,
        }
    } finally {
        savingId.value = null
    }
}

async function loadMore() {
    if (!nextPageUrl.value) return

    loadingMore.value = true
    await axios.get(nextPageUrl.value)
        .then((res) => {
            memberships.value = [...memberships.value, ...res.data.data]
            nextPageUrl.value = res.data.links?.next ?? null
        })
        .finally(() => {
            loadingMore.value = false
        })
}
</script>

<template>
    <PageSection :title="t('organizations.mine.memberships.title')">
        <p class="mb-4 text-sm text-gray-600">{{ t('organizations.mine.memberships.intro') }}</p>

        <p class="text-sm" :class="notice.error ? 'text-red-700' : 'text-green-800'" role="status" aria-live="polite">{{ notice.text }}</p>

        <div v-if="!memberships.length" class="text-center py-8 text-gray-500">{{ t('organizations.mine.memberships.empty') }}</div>

        <template v-else>
            <ul class="divide-y divide-gray-100">
                <li v-for="membership in memberships" :key="membership.id" class="py-3 text-sm space-y-2">
                    <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                        <span class="font-medium text-gray-900">{{ orgName(membership) }}</span>
                        <span class="text-gray-600">{{ statusLabel(membership) }} · {{ billingSummary(membership) }}</span>
                    </div>

                    <div v-if="showsNameSharing(membership)" class="flex items-start gap-2">
                        <input
                            :id="`name-sharing-${membership.id}`"
                            type="checkbox"
                            class="mt-0.5 rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500"
                            :checked="!!membership.nameSharedWithOrganization"
                            :disabled="savingId === membership.id"
                            :aria-describedby="`name-sharing-help-${membership.id}`"
                            @change="setNameSharing(membership, $event)"
                        />
                        <div>
                            <label :for="`name-sharing-${membership.id}`" class="text-gray-900">{{ nameSharingLabel(membership) }}</label>
                            <p :id="`name-sharing-help-${membership.id}`" class="text-xs text-gray-500">
                                {{ t('organizations.mine.name_sharing.help') }}
                            </p>
                        </div>
                    </div>

                    <p v-else-if="showsMinorNote(membership)" class="text-xs text-gray-500">{{ t('organizations.mine.name_sharing.minor_note') }}</p>
                </li>
            </ul>

            <div v-if="nextPageUrl" class="text-center mt-4">
                <button type="button" @click="loadMore" :disabled="loadingMore" class="text-sm text-blue-600 hover:underline">
                    {{ loadingMore ? t('organizations.loading') : t('organizations.mine.load_more') }}
                </button>
            </div>
        </template>
    </PageSection>
</template>
