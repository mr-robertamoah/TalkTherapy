<script setup>
import { ref, watch } from 'vue';
import PostComponent from './PostComponent.vue';
import Modal from './Modal.vue';


const props = defineProps({
    show: {
        type: Boolean,
        default: false,
    },
    post: {
        default: null
    },
})

const emits = defineEmits(['closeModal', 'updated', 'deleted'])

function closeModal() {
    emits('closeModal')
}

</script>

<template>
    
    <Modal
        :show="show"
        title="Post"
        @close="closeModal"
    >
        <div class="p-4">
            <div>
                <PostComponent
                    :post="post"
                    @updated="(post) => emits('updated', post)"
                    @deleted="() => emits('deleted', post)"
                    class="w-[300px] md:w-[350px] lg:w-[350px] shrink-0 mx-auto mb-8"
                    :show-share="false"
                />
            </div>
        </div>
    </Modal>
</template>