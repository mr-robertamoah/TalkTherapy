<script setup>
// SCRUM-522 (UI-13): the cases, languages spoken and religions card on the counsellor's public profile (split out of
// Show.vue). `own` words it for the counsellor looking at their own profile.
import Card from '@/Components/Card.vue';
import Item from '@/Components/Item.vue';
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
    <Card class="relative">
        <div class="text-lg font-medium text-gray-900 mb-4">{{ t('counsellors.profile.preferences.title') }}</div>
        <div class="text-sm text-gray-600 mb-8">
            {{
                own
                    ? t('counsellors.profile.preferences.intro_own')
                    : t('counsellors.profile.preferences.intro')
            }}
        </div>

        <div class="space-y-8">
            <div>
                <div class="flex items-center space-x-2 mb-4">
                    <div class="w-6 h-6 bg-green-600 rounded-full flex items-center justify-center">
                        <svg class="w-3 h-3 text-white" fill="currentColor" viewBox="0 0 20 20">
                            <path d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                        </svg>
                    </div>
                    <h3 class="font-semibold text-gray-900">{{ t('counsellors.profile.preferences.cases') }}</h3>
                </div>
                <div v-if="counsellor.cases?.length" class="flex flex-wrap gap-2">
                    <Item v-for="item in counsellor.cases" :key="item.id" :item="item" class="bg-green-50 border-green-200" />
                </div>
                <div v-else class="text-gray-500 text-sm bg-gray-50 p-4 rounded-lg text-center">
                    {{ own ? t('counsellors.profile.preferences.cases_empty_own') : t('counsellors.profile.preferences.cases_empty') }}
                </div>
            </div>

            <div>
                <div class="flex items-center space-x-2 mb-4">
                    <div class="w-6 h-6 bg-blue-600 rounded-full flex items-center justify-center">
                        <svg class="w-3 h-3 text-white" fill="currentColor" viewBox="0 0 20 20">
                            <path d="M7 2a1 1 0 011 1v1h3a1 1 0 110 2H9.578a18.87 18.87 0 01-1.724 4.78c.29.354.596.696.914 1.026a1 1 0 11-1.44 1.389c-.188-.196-.373-.396-.554-.6a19.098 19.098 0 01-3.107 3.567 1 1 0 01-1.334-1.49 17.087 17.087 0 003.13-3.733 18.992 18.992 0 01-1.487-2.494 1 1 0 111.79-.89c.234.47.489.928.764 1.372.417-.934.752-1.913.997-2.927H3a1 1 0 110-2h3V3a1 1 0 011-1zm6 6a1 1 0 01.894.553l2.991 5.982a.869.869 0 01.02.037l.99 1.98a1 1 0 11-1.79.895L15.383 16h-4.764l-.723 1.447a1 1 0 11-1.79-.894l.99-1.98.019-.038 2.99-5.982A1 1 0 0113 8zm-1.382 6h2.764L13 12.236 11.618 14z"></path>
                        </svg>
                    </div>
                    <!-- The languages this counsellor speaks: their names are the counsellor's own data, never translated. -->
                    <h3 class="font-semibold text-gray-900">{{ t('counsellors.profile.preferences.languages_spoken') }}</h3>
                </div>
                <div v-if="counsellor.languages?.length" class="flex flex-wrap gap-2">
                    <Item v-for="item in counsellor.languages" :key="item.id" :item="item" class="bg-blue-50 border-blue-200" />
                </div>
                <div v-else class="text-gray-500 text-sm bg-gray-50 p-4 rounded-lg text-center">
                    {{ own ? t('counsellors.profile.preferences.languages_spoken_empty_own') : t('counsellors.profile.preferences.languages_spoken_empty') }}
                </div>
            </div>

            <div>
                <div class="flex items-center space-x-2 mb-4">
                    <div class="w-6 h-6 bg-purple-600 rounded-full flex items-center justify-center">
                        <svg class="w-3 h-3 text-white" fill="currentColor" viewBox="0 0 20 20">
                            <path d="M9.049 2.927c.3-.921 1.603-.921 1.902 0l1.07 3.292a1 1 0 00.95.69h3.462c.969 0 1.371 1.24.588 1.81l-2.8 2.034a1 1 0 00-.364 1.118l1.07 3.292c.3.921-.755 1.688-1.54 1.118l-2.8-2.034a1 1 0 00-1.175 0l-2.8 2.034c-.784.57-1.838-.197-1.539-1.118l1.07-3.292a1 1 0 00-.364-1.118L2.98 8.72c-.783-.57-.38-1.81.588-1.81h3.461a1 1 0 00.951-.69l1.07-3.292z"></path>
                        </svg>
                    </div>
                    <h3 class="font-semibold text-gray-900">{{ t('counsellors.profile.preferences.religions') }}</h3>
                </div>
                <div v-if="counsellor.religions?.length" class="flex flex-wrap gap-2">
                    <Item v-for="item in counsellor.religions" :key="item.id" :item="item" class="bg-purple-50 border-purple-200" />
                </div>
                <div v-else class="text-gray-500 text-sm bg-gray-50 p-4 rounded-lg text-center">
                    {{ own ? t('counsellors.profile.preferences.religions_empty_own') : t('counsellors.profile.preferences.religions_empty') }}
                </div>
            </div>
        </div>
    </Card>
</template>
