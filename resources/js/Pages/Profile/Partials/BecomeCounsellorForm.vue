<script setup>
import CardActions from '@/Components/CardActions.vue';
import CounsellorCreationSteps from '@/Components/CounsellorCreationSteps.vue';
import BecomeCounsellorButton from '@/Components/BecomeCounsellorButton.vue';
import { t } from '@/Support/i18n';

defineProps({
    counsellorCreationStep: {
        type: Number,
    },
});

const emits = defineEmits(['changeStep'])

function onSuccessful() {
    emits('changeStep', 1)
}

</script>

<template>
    <div>
        <section>
            <header>
                <h2 class="text-lg font-medium text-gray-300">{{ t('profile.become_counsellor.title') }}</h2>

                <p class="mt-1 text-sm text-gray-100 text-justify">
                    {{ t('profile.become_counsellor.need_start') }} <span class="font-bold">{{ t('profile.become_counsellor.need_bold') }}</span>{{ t('profile.become_counsellor.need_end') }}
                </p>
                <p class="mt-1 text-sm text-gray-100 text-justify">
                    {{ t('profile.become_counsellor.intro') }}
                </p>

                <CounsellorCreationSteps
                    class="mt-8"
                    :current-step="counsellorCreationStep"
                    :light="true"
                />
                <CardActions>
                    <BecomeCounsellorButton @successful="onSuccessful" />
                </CardActions>
            </header>
        </section>

    </div>
</template>