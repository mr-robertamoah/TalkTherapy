<script setup>
// SCRUM-485 (TT-9.3g): "Display language" -- the language the app is shown in, kept on the account (POST /locale, which
// also sets this browser's tt_locale), so it follows the person to any device they sign in on. Saving reloads the page
// in the new language, <html lang> included. Only shown while more than one language is enabled (Profile/Show.vue).
// The languages a counsellor speaks are a different thing ("Languages spoken", on their counsellor profile).
import InputLabel from '@/Components/InputLabel.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import useLocaleSwitch from '@/Composables/useLocaleSwitch'
import { t } from '@/Support/i18n'

const { selected, saving, failed, save } = useLocaleSwitch()
</script>

<template>
    <section>
        <header>
            <h2 class="text-lg font-medium text-gray-900">{{ t('profile.display_language.title') }}</h2>
            <p class="mt-1 text-sm text-gray-600">{{ t('profile.display_language.intro') }}</p>
        </header>

        <form class="mt-6 space-y-4" @submit.prevent="save">
            <div>
                <InputLabel for="display_language" :value="t('profile.display_language.label')" />
                <select
                    id="display_language"
                    v-model="selected"
                    class="mt-1 block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm text-sm"
                >
                    <option
                        v-for="option in $page.props.supportedLocales"
                        :key="option.code"
                        :value="option.code"
                        :lang="option.intl"
                    >{{ option.label }}</option>
                </select>
            </div>

            <div class="flex items-center gap-4">
                <PrimaryButton type="submit" :disabled="saving">{{ t('profile.display_language.save') }}</PrimaryButton>
                <p v-if="failed" class="text-sm text-red-700" role="alert">{{ t('common.locale.change_failed') }}</p>
            </div>
        </form>
    </section>
</template>
