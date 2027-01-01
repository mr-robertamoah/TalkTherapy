<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import InputError from '@/Components/InputError.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import DeleteUserForm from '@/Pages/Profile/Partials/DeleteUserForm.vue'
import useFormat from '@/Composables/useFormat'
import { t } from '@/Support/i18n'

// SCRUM-586: asked once of someone signed in who hasn't agreed to the current Terms of service (RequireTermsAcceptance
// sends them here from any page). On the shared layout, which for them shows only what is open before agreeing -- the
// terms, Privacy, Help and support, Contact us and Sign out -- and calls none of the app's API. "I need help now" stays
// on every page, as always. Agreeing goes on to where they were going. Someone who doesn't want to agree can take a copy
// of their data and close their account from here (the product rule; both stay open, RestrictedAccountRoutes).
const props = defineProps({
    version: { type: String, required: true },
    effectiveOn: { type: String, required: true },
    // They agreed to an earlier version.
    updated: { type: Boolean, default: false },
})

const { formatDateString } = useFormat()
const form = useForm({ agree: false })

function submit() {
    form.post(route('terms.accept.store'))
}

const linkClass = 'underline text-gray-700 hover:text-gray-900 rounded-md focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500'
</script>

<template>
    <Head :title="t('auth_pages.accept_terms.title')" />

    <AuthenticatedLayout>
        <div class="py-6 sm:py-10 px-4">
            <div class="mx-auto w-full max-w-xl bg-white shadow-sm border border-gray-200 rounded-lg p-6 sm:p-8 text-sm text-gray-700 leading-relaxed">
                <h1 class="text-xl font-semibold text-gray-900">
                    {{ props.updated ? t('auth_pages.accept_terms.heading_updated') : t('auth_pages.accept_terms.heading_new') }}
                </h1>
                <p class="mt-3">
                    {{ props.updated ? t('auth_pages.accept_terms.intro_updated') : t('auth_pages.accept_terms.intro_new') }}
                </p>
                <p class="mt-2 text-gray-600">
                    {{ t('auth_pages.accept_terms.version', { version: props.version, date: formatDateString(props.effectiveOn) }) }}
                </p>

                <ul class="mt-4 space-y-1">
                    <li>
                        <a :href="route('terms')" target="_blank" rel="noopener" :class="linkClass">{{ t('auth_pages.accept_terms.read_terms') }}<span class="sr-only"> {{ t('auth_pages.accept_terms.new_tab') }}</span></a>
                    </li>
                    <li>
                        <a :href="route('privacy')" target="_blank" rel="noopener" :class="linkClass">{{ t('auth_pages.accept_terms.read_privacy') }}<span class="sr-only"> {{ t('auth_pages.accept_terms.new_tab') }}</span></a>
                    </li>
                </ul>

                <form class="mt-6" @submit.prevent="submit">
                    <div class="flex items-start gap-2">
                        <input
                            id="agree"
                            v-model="form.agree"
                            type="checkbox"
                            name="agree"
                            required
                            :aria-invalid="form.errors.agree ? 'true' : 'false'"
                            :aria-describedby="form.errors.agree ? 'agree-error' : undefined"
                            class="mt-0.5 rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500"
                        />
                        <label for="agree" class="text-gray-900">{{ t('auth_pages.accept_terms.agree_label') }}</label>
                    </div>
                    <InputError id="agree-error" class="mt-2" :message="form.errors.agree" />

                    <div class="mt-6 flex flex-wrap items-center justify-between gap-3">
                        <Link :href="route('logout')" method="post" as="button" :class="linkClass">{{ t('auth_pages.accept_terms.sign_out') }}</Link>
                        <PrimaryButton :busy="form.processing">{{ t('auth_pages.accept_terms.submit') }}</PrimaryButton>
                    </div>
                </form>

                <p class="mt-6 border-t border-gray-100 pt-4 text-gray-600">{{ t('auth_pages.accept_terms.meanwhile', { button: t('safety.help_now.button') }) }}</p>

                <div class="mt-6 border-t border-gray-100 pt-4">
                    <p class="text-gray-600">
                        {{ t('auth_pages.accept_terms.decline_start') }}
                        <Link :href="route('profile.your-data')" :class="linkClass">{{ t('auth_pages.accept_terms.decline_link') }}</Link>{{ t('auth_pages.accept_terms.decline_end') }}
                    </p>
                    <DeleteUserForm class="mt-4" />
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
