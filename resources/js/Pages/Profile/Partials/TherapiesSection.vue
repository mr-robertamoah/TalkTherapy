<template>
    <section>
        <header>
            <h2 class="text-lg font-medium text-gray-900">{{ t('profile.therapies.title') }}</h2>

            <p class="mt-1 text-sm text-gray-600">
                {{ t('profile.therapies.intro') }}
            </p>

            <div class="flex items-center my-4">
                <StyledLink :text="t('profile.therapies.show')" :href="route('therapies')" />
            </div>

        </header>
    </section>
</template>

<script setup>
import StyledLink from "@/Components/StyledLink.vue"
import { t } from "@/Support/i18n"

</script>