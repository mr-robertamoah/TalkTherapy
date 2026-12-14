<script setup>
// One counsellor card for both of Home's counsellor sections (CounsellorCardResource for "Counsellors",
// RecognisedCounsellorResource for "Counsellors of the month"). SCRUM-476: no star counts on a card.
// The cover is a banner only: the name and everything else sit below it, dark on white -- never white text on a photo,
// whose colours we don't control. No cover: a plain, solid banner (no "no cover image" text). The card fills its
// row's height and keeps "View profile" at the bottom, so cards side by side line up.
import Avatar from './Avatar.vue';
import CounsellorVerificationBadge from './CounsellorVerificationBadge.vue';
import PreferenceMatchMark from './PreferenceMatchMark.vue';
import RecognitionBadge from './RecognitionBadge.vue';
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { t } from '@/Support/i18n';

const props = defineProps({
    // id, name, avatar, cover, profession; on "Counsellors" also verification and matchesPreferences; as a
    // counsellor of the month also month and cases.
    counsellor: { type: Object, required: true },
})

// No photo: their initials, not the word "avatar" ("Dr. Sarah Johnson" -> "SJ").
const initials = computed(() => (props.counsellor.name ?? '')
    .split(/\s+/)
    .filter((word) => word && !/^(dr|mr|mrs|ms|prof)\.?$/i.test(word))
    .slice(0, 2)
    .map((word) => word[0].toUpperCase())
    .join(''))
</script>

<template>
    <article class="flex flex-col overflow-hidden rounded-lg border border-gray-200 bg-white shadow-sm transition-shadow hover:shadow-md">
        <div class="h-24 w-full shrink-0 bg-slate-200">
            <img v-if="counsellor.cover" :src="counsellor.cover" alt="" class="h-full w-full object-cover">
        </div>

        <div class="flex flex-1 flex-col px-4 pb-4">
            <Avatar :size="64" :src="counsellor.avatar ?? ''" :avatar-text="initials || undefined" alt="" class="-mt-8 shrink-0 self-start" />

            <h3 class="mt-2 line-clamp-2 break-words font-semibold capitalize text-gray-900" :title="counsellor.name">{{ counsellor.name }}</h3>
            <p class="truncate text-sm capitalize text-gray-600">{{ counsellor.profession ?? t('counsellors.card.role') }}</p>

            <div v-if="counsellor.month || counsellor.verification || counsellor.matchesPreferences" class="mt-3 flex flex-wrap items-center gap-1.5">
                <RecognitionBadge v-if="counsellor.month" :month="counsellor.month" />
                <!-- SCRUM-30 -->
                <CounsellorVerificationBadge v-if="counsellor.verification" :verification="counsellor.verification" />
                <!-- SCRUM-113 -->
                <PreferenceMatchMark v-if="counsellor.matchesPreferences" placement="above" />
            </div>

            <ul v-if="counsellor.cases?.length" class="mt-3 flex flex-wrap gap-1.5" :aria-label="t('counsellors.card.helps_with')">
                <li
                    v-for="name in counsellor.cases"
                    :key="name"
                    class="rounded border border-gray-200 bg-gray-50 px-2 py-0.5 text-xs capitalize text-gray-700"
                >{{ name }}</li>
            </ul>

            <!-- Plain Link, not StyledLink: StyledLink hardcodes its own colours on its root, and a passed-in class
                 doesn't reliably win over them (see .claude/skills/frontend-design). -->
            <div class="mt-auto pt-4">
                <Link
                    :href="route('counsellor.show', { counsellorId: counsellor.id })"
                    :aria-label="t('counsellors.card.view_profile_label', { name: counsellor.name })"
                    class="flex min-h-[44px] w-full items-center justify-center rounded-md border border-gray-300 bg-white px-3 text-sm font-medium text-gray-800 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500"
                >{{ t('counsellors.card.view_profile') }}</Link>
            </div>
        </div>
    </article>
</template>
