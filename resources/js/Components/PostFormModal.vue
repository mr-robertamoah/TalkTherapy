<script setup>
// SCRUM-517: the one post form, for writing a new post (mode "create") and editing one (mode "edit", where saved
// images can be removed and restored). It sends nothing itself: the post is emitted as `saved` and the caller sends it
// (Home's createPost, PostComponent's updatePost) and shows it while it goes. Replaces CreatePostModal + UpdatePostModal.
import { ref, useId, watch } from "vue";
import { useForm } from "@inertiajs/vue3";
import InputLabel from "./InputLabel.vue";
import InputError from "./InputError.vue";
import PrimaryButton from "./PrimaryButton.vue";
import SecondaryButton from "./SecondaryButton.vue";
import Modal from "./Modal.vue";
import TextBox from "./TextBox.vue";
import FilePreview from "./FilePreview.vue";
import Alert from "./Alert.vue";
import useAlert from "@/Composables/useAlert";

const props = defineProps({
    show: {
        default: false
    },
    // 'create' | 'edit'
    mode: {
        type: String,
        default: 'create',
        validator: (value) => ['create', 'edit'].includes(value),
    },
    // edit: the post being edited.
    post: {
        default: null
    },
})

const emits = defineEmits(['close', 'saved'])

const editing = props.mode === 'edit'
const { setFailedAlertData, alertData, clearAlertData } = useAlert()

const uid = useId()
const fieldId = (name) => `${uid}-${name}`
const formId = fieldId('form')

const postForm = useForm({
    content: '',
    // new File objects, and (edit) the post's saved files (they have an id)
    files: [],
    // edit: saved files taken off the post
    deletedFiles: [],
})
const fileInput = ref(null)

watch(() => props.show, () => {
    if (props.show && editing) fillFromPost()
})

function fillFromPost() {
    postForm.content = props.post.content
    postForm.files = [...(props.post.files ?? [])]
    postForm.deletedFiles = []
}

function fileChanged(e) {
    if (e.target.files?.length)
        postForm.files = [...e.target.files, ...(postForm.files ?? [])]

    fileInput.value.value = ''
}

function removeFile(file, idx) {
    postForm.files?.splice(idx, 1)

    if (file.id)
        postForm.deletedFiles = [file, ...postForm.deletedFiles]
}

function restoreFile(file, idx) {
    postForm.deletedFiles?.splice(idx, 1)
    postForm.files = [file, ...postForm.files]
}

function submit() {
    postForm.clearErrors()

    if (!postForm.content?.length && !postForm.files?.length) {
        postForm.setError({
            ...(!postForm.content?.length ? { content: 'add a content' } : {}),
            ...(!postForm.files?.length ? { files: 'add a file' } : {}),
        })

        setFailedAlertData({
            message: "You need to add content or at least one file.",
        })
        return
    }

    emits('saved', editing
        ? { ...props.post, content: postForm.content, files: postForm.files, deletedFiles: postForm.deletedFiles, status: 'updating' }
        : { content: postForm.content, files: postForm.files })
    closeModal()
}

function clearData() {
    postForm.content = ''
    postForm.files = []
    postForm.deletedFiles = []
    postForm.clearErrors()
}

function closeModal() {
    clearData()
    emits('close')
}
</script>

<template>
    <Modal
        :show="show"
        :title="editing ? 'Update Post' : 'Create Post'"
        @close="closeModal"
    >
        <div class="p-4">
            <form :id="formId" @submit.prevent="submit">
                <div class="mx-auto sm:w-[90%] sm:px-4 py-2">
                    <div class="mt-4 mx-auto max-w-[400px]">
                        <InputLabel :for="fieldId('content')" value="Content" />

                        <TextBox
                            :id="fieldId('content')"
                            class="mt-1 block w-full"
                            v-model="postForm.content"
                            rows="5"
                        />

                        <InputError class="mt-2" :message="postForm.errors.content" />
                    </div>

                    <div class="mt-4 mx-auto max-w-[400px]">
                        <InputLabel :for="fieldId('files')" value="Images" />

                        <div class="flex justify-end items-center w-full mb-4 mt-2">
                            <SecondaryButton @click="() => fileInput.click()">add images</SecondaryButton>
                        </div>

                        <div v-if="postForm.files?.length" class="p-2 flex justify-start items-center space-x-3 w-full mb-4 mt-2 overflow-hidden overflow-x-auto">
                            <FilePreview
                                v-for="(file, idx) in postForm.files"
                                :file="file"
                                :key="idx"
                                class="h-[200px] w-[200px] shrink-0"
                                :show-remove="true"
                                @remove-file="() => removeFile(file, idx)"
                            />
                        </div>

                        <div v-else class="text-center text-gray-600 text-sm h-[200px] flex justify-center items-center">no image selected</div>

                        <div v-if="editing">
                            <div class="text-center text-gray-600 text-sm flex justify-center items-center">deleted images</div>

                            <div v-if="postForm.deletedFiles?.length" class="p-2 bg-red-300 flex justify-start items-center space-x-3 w-full mb-4 mt-2 overflow-hidden overflow-x-auto">
                                <FilePreview
                                    v-for="(file, idx) in postForm.deletedFiles"
                                    :file="file"
                                    :key="idx"
                                    class="h-[200px] w-[200px] shrink-0"
                                    :show-remove="true"
                                    @remove-file="() => restoreFile(file, idx)"
                                />
                            </div>

                            <div v-else class="text-center text-gray-600 text-sm h-[200px] flex justify-center items-center">no image deleted</div>
                        </div>

                        <input :id="fieldId('files')" type="file" name="file" accept="image/*" class="hidden" multiple @change="fileChanged" ref="fileInput">
                        <InputError class="mt-2" :message="postForm.errors.files" />
                    </div>
                </div>
            </form>
        </div>

        <template #footer>
            <SecondaryButton @click="closeModal">cancel</SecondaryButton>
            <PrimaryButton type="submit" :form="formId">
                {{ editing ? 'update' : 'create' }}
            </PrimaryButton>
        </template>
    </Modal>
    <Alert
        :show="alertData.show"
        :type="alertData.type"
        :message="alertData.message"
        :time="alertData.time"
        @close="clearAlertData"
    />
</template>
