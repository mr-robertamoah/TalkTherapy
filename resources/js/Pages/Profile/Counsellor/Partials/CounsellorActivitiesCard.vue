<script setup>
// SCRUM-522 (UI-13): the activity counts card on the counsellor's public profile (split out of
// Show.vue). `own` words it for the counsellor looking at their own profile.
import Card from '@/Components/Card.vue';
import { t } from '@/Support/i18n';

defineProps({
    counsellor: {
        type: Object,
        required: true,
    },
    own: {
        type: Boolean,
        default: false,
    },
});
</script>

<template>
    <Card>
        <div class="text-lg font-medium text-gray-900 mb-4">{{ t('counsellors.profile.activities.title') }}</div>
        <div class="text-sm text-gray-600 mb-8">
            {{
                own
                    ? t('counsellors.profile.activities.intro_own')
                    : t('counsellors.profile.activities.intro')
            }}
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
            <div class="bg-blue-50 p-6 rounded-lg border border-blue-200">
                <div class="flex items-center space-x-3">
                    <div class="w-10 h-10 bg-blue-600 rounded-full flex items-center justify-center">
                        <svg class="w-5 h-5 text-white" fill="currentColor" viewBox="0 0 20 20">
                            <path d="M4 4a2 2 0 00-2 2v4a2 2 0 002 2V6h10a2 2 0 00-2-2H4zm2 6a2 2 0 012-2h8a2 2 0 012 2v4a2 2 0 01-2 2H8a2 2 0 01-2-2v-4zm6 4a2 2 0 100-4 2 2 0 000 4z"></path>
                        </svg>
                    </div>
                    <div>
                        <div class="text-2xl font-bold text-blue-900">{{ counsellor.paidTherapiesCount || 0 }}</div>
                        <div class="text-sm text-blue-700 font-medium">{{ t('counsellors.profile.activities.paid_therapies') }}</div>
                    </div>
                </div>
            </div>

            <div class="bg-green-50 p-6 rounded-lg border border-green-200">
                <div class="flex items-center space-x-3">
                    <div class="w-10 h-10 bg-green-600 rounded-full flex items-center justify-center">
                        <svg class="w-5 h-5 text-white" fill="currentColor" viewBox="0 0 20 20">
                            <path d="M3 4a1 1 0 011-1h12a1 1 0 011 1v2a1 1 0 01-1 1H4a1 1 0 01-1-1V4zM3 10a1 1 0 011-1h6a1 1 0 011 1v6a1 1 0 01-1 1H4a1 1 0 01-1-1v-6zM14 9a1 1 0 00-1 1v6a1 1 0 001 1h2a1 1 0 001-1v-6a1 1 0 00-1-1h-2z"></path>
                        </svg>
                    </div>
                    <div>
                        <div class="text-2xl font-bold text-green-900">{{ counsellor.freeTherapiesCount || 0 }}</div>
                        <div class="text-sm text-green-700 font-medium">{{ t('counsellors.profile.activities.free_therapies') }}</div>
                    </div>
                </div>
            </div>

            <div class="bg-purple-50 p-6 rounded-lg border border-purple-200">
                <div class="flex items-center space-x-3">
                    <div class="w-10 h-10 bg-purple-600 rounded-full flex items-center justify-center">
                        <svg class="w-5 h-5 text-white" fill="currentColor" viewBox="0 0 20 20">
                            <path d="M2 6a2 2 0 012-2h6a2 2 0 012 2v8a2 2 0 01-2 2H4a2 2 0 01-2-2V6zM14.553 7.106A1 1 0 0014 8v4a1 1 0 00.553.894l2 1A1 1 0 0018 13V7a1 1 0 00-1.447-.894l-2 1z"></path>
                        </svg>
                    </div>
                    <div>
                        <div class="text-2xl font-bold text-purple-900">{{ counsellor.onlineSessionsHeldCount || 0 }}</div>
                        <div class="text-sm text-purple-700 font-medium">{{ t('counsellors.profile.activities.online_sessions') }}</div>
                    </div>
                </div>
            </div>

            <div class="bg-orange-50 p-6 rounded-lg border border-orange-200">
                <div class="flex items-center space-x-3">
                    <div class="w-10 h-10 bg-orange-600 rounded-full flex items-center justify-center">
                        <svg class="w-5 h-5 text-white" fill="currentColor" viewBox="0 0 20 20">
                            <path d="M13 6a3 3 0 11-6 0 3 3 0 016 0zM18 8a2 2 0 11-4 0 2 2 0 014 0zM14 15a4 4 0 00-8 0v3h8v-3z"></path>
                        </svg>
                    </div>
                    <div>
                        <div class="text-2xl font-bold text-orange-900">{{ counsellor.groupTherapiesCount || 0 }}</div>
                        <div class="text-sm text-orange-700 font-medium">{{ t('counsellors.profile.activities.group_therapies') }}</div>
                    </div>
                </div>
            </div>
        </div>
    </Card>
</template>
