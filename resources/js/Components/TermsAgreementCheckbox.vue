<script setup>
// SCRUM-586: the sign-up forms' required "I agree to the Terms of service and Privacy policy" tick box (Register,
// GoogleFinishSignUp). The server refuses an account without it (`terms`: accepted) and records the agreement, with the
// terms' version. The links open in a new tab, so the form isn't lost.
import InputError from '@/Components/InputError.vue'
import { t } from '@/Support/i18n'

const checked = defineModel({ type: Boolean, required: true })

defineProps({
    error: { type: String, default: '' },
})

const linkClass = 'underline text-gray-700 hover:text-gray-900 rounded-md focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500'
</script>

<template>
    <div>
        <div class="flex items-start gap-2">
            <input
                id="terms"
                v-model="checked"
                type="checkbox"
                name="terms"
                required
                :aria-invalid="error ? 'true' : 'false'"
                :aria-describedby="error ? 'terms-error' : undefined"
                class="mt-0.5 rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500"
            />
            <label for="terms" class="text-sm text-gray-700">
                {{ t('auth_pages.terms_agreement.start') }}
                <a :href="route('terms')" target="_blank" rel="noopener" :class="linkClass">{{ t('auth_pages.terms_agreement.terms_link') }}<span class="sr-only"> {{ t('auth_pages.terms_agreement.new_tab') }}</span></a>
                {{ t('auth_pages.terms_agreement.and') }}
                <a :href="route('privacy')" target="_blank" rel="noopener" :class="linkClass">{{ t('auth_pages.terms_agreement.privacy_link') }}<span class="sr-only"> {{ t('auth_pages.terms_agreement.new_tab') }}</span></a>{{ t('auth_pages.terms_agreement.end') }}
            </label>
        </div>
        <InputError id="terms-error" class="mt-2" :message="error" />
    </div>
</template>
