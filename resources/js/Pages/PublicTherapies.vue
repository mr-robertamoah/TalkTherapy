<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import MiniTherapyComponent from '@/Components/MiniTherapyComponent.vue'
import MiniGroupTherapyComponent from '@/Components/MiniGroupTherapyComponent.vue'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import { Head } from '@inertiajs/vue3'
import { onBeforeMount, ref } from 'vue'
import { t } from '@/Support/i18n'

const props = defineProps({
  therapies: { default: () => ({ data: [], links: {}, meta: {} }) }
})

const therapies = ref({ data: [], page: 1 })
// SCRUM-113: one seed for this visit, so the ranked list keeps its order while paging.
const visitSeed = Math.floor(Math.random() * 2147483646) + 1
const loading = ref(false)
// SCRUM-528: a failed fetch shows an error with Retry, instead of looking like "no therapies".
const failed = ref(false)

onBeforeMount(() => {
  if (props.therapies?.data?.length) {
    therapies.value.data = [...props.therapies.data]
    updatePage(props.therapies)
  } else {
    getTherapies()
  }
})

function updatePage(res) {
  if (res.links?.next) therapies.value.page += 1
  else therapies.value.page = 0
}

async function getTherapies() {
  if (!therapies.value.page) return
  
  loading.value = true
  failed.value = false
  await axios.get(route('api.therapies.public', { page: therapies.value.page, seed: visitSeed }))
    .then((res) => {
      if (therapies.value.page === 1) therapies.value.data = []
      
      therapies.value.data = [
        ...therapies.value.data,
        ...res.data.data
      ]
      
      updatePage(res.data)
    })
    .catch(() => {
      failed.value = true
    })
    .finally(() => {
      loading.value = false
    })
}

// SCRUM-392: joining from a card updates its member count without reloading the list.
function joinedGroup(group, { joined, membersCount }) {
  if (!joined) return
  // `group` is this page's own row (from therapies).
  group.membersCount = membersCount ?? (group.membersCount ?? 0) + 1
}
</script>

<template>
  <Head :title="t('guest.public_therapies.title')" />

  <AuthenticatedLayout>
    <template #header>
      <h2 class="font-semibold text-xl text-gray-800 leading-tight">
        {{ t('guest.public_therapies.title') }}
      </h2>
    </template>

    <div class="py-12">
      <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
        <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
          <div class="p-6">
            <div class="text-gray-900 text-lg font-semibold mb-6">
              {{ t('guest.public_therapies.heading') }}
            </div>
            
            <!-- SCRUM-528: skeletons only on the first load; "Load more" keeps the cards already shown. -->
            <div v-if="loading && !therapies.data.length" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-8" aria-hidden="true">
              <div v-for="i in 6" :key="i" class="w-full h-64 bg-gray-200 rounded-lg motion-safe:animate-pulse"></div>
            </div>
            <div v-if="therapies.data.length" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-8">
              <template v-for="therapy in therapies.data" :key="`${therapy.type || 'individual'}-${therapy.id}`">
                <MiniTherapyComponent
                  v-if="therapy.type === 'individual' || !therapy.type"
                  :therapy="therapy"
                  class="w-full"
                />
                <MiniGroupTherapyComponent
                  v-else-if="therapy.type === 'group'"
                  :group-therapy="therapy"
                  class="w-full"
                  @joined="(event) => joinedGroup(therapy, event)"
                />
              </template>
            </div>

            <div role="status" :class="loading ? 'text-center text-gray-600 py-8' : 'sr-only'">
              {{ loading ? t('guest.public_therapies.loading') : '' }}
            </div>

            <div
              v-if="failed && !loading"
              role="alert"
              class="mt-8 flex flex-col items-center gap-3 rounded-lg border border-red-200 bg-red-50 p-4 text-center text-sm text-red-800"
            >
              <p>{{ t('guest.public_therapies.failed') }}</p>
              <SecondaryButton type="button" @click="getTherapies">{{ t('guest.public_therapies.retry') }}</SecondaryButton>
            </div>

            <div v-else-if="!therapies.data.length && !loading" class="text-center text-gray-600 py-12">
              {{ t('guest.public_therapies.empty') }}
            </div>

            <div v-if="therapies.page > 0 && therapies.data.length && !failed" class="text-center mt-8">
              <SecondaryButton type="button" :busy="loading" @click="getTherapies">
                {{ t('guest.public_therapies.load_more') }}
              </SecondaryButton>
            </div>

            <div v-if="therapies.page === 0 && therapies.data.length" class="text-center text-gray-500 mt-8">
              {{ t('guest.public_therapies.no_more') }}
            </div>
          </div>
        </div>
      </div>
    </div>
  </AuthenticatedLayout>
</template>