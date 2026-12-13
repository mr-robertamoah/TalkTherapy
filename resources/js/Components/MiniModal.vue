<script setup>
// SCRUM-510: a thin alias of Modal -- a padded body, `sm` (a card on phones) unless a size is given. Prefer
// <Modal size="sm" padded> in new code; every prop, slot and the close event pass straight through.
import Modal from '@/Components/Modal.vue';

defineOptions({ inheritAttrs: false });

defineProps({
    size: {
        type: String,
        default: 'sm',
    },
});
</script>

<template>
    <Modal v-bind="$attrs" :size="size" padded>
        <template v-for="(_, name) in $slots" #[name]="scope">
            <slot :name="name" v-bind="scope ?? {}" />
        </template>
    </Modal>
</template>
