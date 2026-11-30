<script setup>
// SCRUM-454: the "or" between "Continue with Google" and a page's own form (Login, Register).
import { t } from '@/Support/i18n'
</script>

<template>
    <div class="my-5 flex items-center gap-3" role="separator" :aria-label="t('auth_pages.divider.or')">
        <div class="h-px flex-1 bg-gray-200"></div>
        <span class="text-xs uppercase tracking-wide text-gray-500">{{ t('auth_pages.divider.or') }}</span>
        <div class="h-px flex-1 bg-gray-200"></div>
    </div>
</template>
