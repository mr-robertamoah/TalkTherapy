<script setup>
import PrimaryButton from './PrimaryButton.vue';
import { t } from '@/Support/i18n';

</script>

<template>
    <PrimaryButton
        v-bind="$attrs"
    >{{ t('ui.edit') }}</PrimaryButton>
</template>