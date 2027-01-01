<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3'
import { computed } from 'vue'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import InputError from '@/Components/InputError.vue'
import InputLabel from '@/Components/InputLabel.vue'
import LocalizedText from '@/Components/LocalizedText.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import SessionRecordingsCard from '@/Components/SessionRecordingsCard.vue'
import useFormat from '@/Composables/useFormat'
import { t } from '@/Support/i18n'

// SCRUM-359: the one page a suspended account can reach. SCRUM-590: on the shared layout, which for a suspended account
// shows only Privacy, Help and support, Contact us and Sign out -- and, for it, calls none of the app's API and joins
// none of its channels (the server refuses them). A suspended counsellor role keeps the full app around it.

const props = defineProps({
    suspension: { type: Object, required: true },
    // SCRUM-493 (D2): the session recordings the person is in, to delete (never to play) while suspended.
    recordings: { type: Array, default: () => [] },
})

const { formatDateTime } = useFormat()
const isAccount = computed(() => props.suspension.scope === 'account')
const appealForm = useForm({ appeal: '' })

function formatDate(value) {
    return value ? formatDateTime(value, { dateStyle: 'long', timeStyle: 'short' }) : null
}

function submitAppeal() {
    appealForm.post(route('suspended.appeal', { suspension: props.suspension.id }), {
        preserveScroll: true,
        onSuccess: () => appealForm.reset(),
    })
}
</script>

<template>
    <Head :title="t('suspension.page.title')" />

    <AuthenticatedLayout>
        <div class="py-6 sm:py-10 px-4">
            <div class="mx-auto w-full max-w-xl">
                <div class="bg-white shadow-sm border border-gray-200 rounded-lg p-4 sm:p-6 space-y-5">
                    <div>
                        <h1 class="text-xl font-bold text-gray-900">
                            {{ isAccount ? t('suspension.page.heading_account') : t('suspension.page.heading_counsellor') }}
                        </h1>
                        <div class="w-16 h-1 bg-amber-500 mt-2"></div>
                    </div>

                    <p class="text-sm text-gray-700">
                        {{ isAccount ? t('suspension.page.intro_account') : t('suspension.page.intro_counsellor') }}
                    </p>

                    <dl class="text-sm divide-y divide-gray-100 border border-gray-200 rounded-md">
                        <div class="flex flex-col sm:flex-row sm:gap-4 p-3">
                            <dt class="w-28 shrink-0 text-gray-500">{{ t('suspension.page.ends') }}</dt>
                            <dd class="text-gray-900">{{ formatDate(suspension.endsAt) ?? t('suspension.page.ends_when_lifted') }}</dd>
                        </div>
                        <div class="flex flex-col sm:flex-row sm:gap-4 p-3">
                            <dt class="w-28 shrink-0 text-gray-500">{{ t('suspension.page.reason') }}</dt>
                            <dd class="text-gray-900 whitespace-pre-line">{{ suspension.reason }}</dd>
                        </div>
                    </dl>

                    <section v-if="suspension.canAppeal" class="space-y-2" aria-labelledby="appeal-heading">
                        <h2 id="appeal-heading" class="font-semibold text-gray-900">{{ t('suspension.page.appeal_heading') }}</h2>
                        <p class="text-sm text-gray-600">{{ t('suspension.page.appeal_intro') }}</p>
                        <InputLabel for="appeal" :value="t('suspension.page.appeal_label')" />
                        <textarea
                            id="appeal"
                            v-model="appealForm.appeal"
                            rows="5"
                            maxlength="3000"
                            aria-describedby="appeal-hint"
                            class="block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm text-sm"
                        ></textarea>
                        <p id="appeal-hint" class="text-xs text-gray-500">{{ t('suspension.page.appeal_hint') }}</p>
                        <InputError :message="appealForm.errors.appeal" />
                        <PrimaryButton :disabled="appealForm.processing || appealForm.appeal.trim().length < 20" @click="submitAppeal">{{ t('suspension.page.appeal_send') }}</PrimaryButton>
                    </section>
                    <p v-else-if="suspension.appealedAt && !suspension.appealDecision" class="text-sm text-gray-600">
                        {{ t('suspension.page.appeal_sent', { date: formatDate(suspension.appealedAt) }) }}
                    </p>
                    <p v-else-if="suspension.appealDecision === 'upheld'" class="text-sm text-gray-600">
                        {{ t('suspension.page.appeal_upheld') }}
                    </p>

                    <ul class="text-sm text-gray-600 list-disc pl-5 space-y-1">
                        <li v-if="suspension.isCounsellor">{{ t('suspension.page.payouts_on_hold') }}</li>
                        <li>{{ t('suspension.page.no_deleting') }}</li>
                        <li>{{ t('suspension.page.privacy_start') }} <Link :href="route('privacy') + '#suspensions'" class="underline hover:text-gray-900">{{ t('suspension.page.privacy_link') }}</Link>.</li>
                        <li>{{ t('suspension.page.support_start') }} <Link :href="route('support') + '#contact'" class="underline hover:text-gray-900">{{ t('suspension.page.support_link') }}</Link>.</li>
                    </ul>

                    <SessionRecordingsCard v-if="recordings.length" suspended :recordings="recordings" :play-url="(recording) => route('recordings.play', recording.id)" />

                    <LocalizedText as="p" class="text-sm text-gray-600" k="safety.suspended_page.urgent" />

                    <div v-if="!isAccount" class="pt-2 border-t border-gray-100">
                        <Link :href="route('home')" class="inline-flex min-h-[44px] items-center text-sm text-gray-700 underline hover:text-gray-900">{{ t('suspension.page.continue') }}</Link>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
