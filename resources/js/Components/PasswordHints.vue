<script setup>
// SCRUM-35: the password rules, shown before anyone types -- from the policy the server checks (the shared
// passwordPolicy prop), so the two can't drift.
import { computed } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { t } from '@/Support/i18n'

defineProps({
    id: { type: String, default: 'password-hints' },
})

const policy = computed(() => usePage().props.passwordPolicy)
</script>

<template>
    <ul v-if="policy" :id="id" class="mt-2 list-disc space-y-0.5 pl-5 text-xs text-gray-600">
        <li>{{ t('auth_pages.password_hints.length', { min: policy.min }) }}</li>
        <li>{{ t('auth_pages.password_hints.not_identity') }}</li>
        <li v-if="policy.uncompromised">{{ t('auth_pages.password_hints.not_breached') }}</li>
    </ul>
</template>
