<script setup>
// SCRUM-485 (TT-9.3g): the guest's language switcher in the footer -- the same languages as the profile's "Display
// language" setting, saved in this browser's tt_locale cookie (POST /locale), then the page reloads in it. Signed-in
// people use the setting; it's only rendered for guests, and only while more than one language is enabled (Footer.vue).
import useLocaleSwitch from '@/Composables/useLocaleSwitch'
import { t } from '@/Support/i18n'

const { selected, saving, failed, save } = useLocaleSwitch()
</script>

<template>
    <form class="flex flex-wrap items-center gap-2" @submit.prevent="save">
        <label for="footer_locale" class="text-sm text-gray-400">{{ t('common.locale.label') }}</label>
        <select
            id="footer_locale"
            v-model="selected"
            class="rounded-md border-gray-600 bg-gray-700 py-1 text-sm text-white focus:border-indigo-400 focus:ring-indigo-400"
        >
            <option
                v-for="option in $page.props.supportedLocales"
                :key="option.code"
                :value="option.code"
                :lang="option.intl"
            >{{ option.label }}</option>
        </select>
        <button
            type="submit"
            :disabled="saving"
            class="rounded-md border border-gray-500 px-3 py-1 text-sm text-gray-200 hover:bg-gray-700 hover:text-white focus:outline-none focus:ring-2 focus:ring-indigo-400 focus:ring-offset-2 focus:ring-offset-gray-800 disabled:opacity-60"
        >{{ t('common.locale.change') }}</button>
        <p v-if="failed" class="w-full text-sm text-red-300" role="alert">{{ t('common.locale.change_failed') }}</p>
    </form>
</template>
