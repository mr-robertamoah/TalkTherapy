<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import MiniTherapyComponent from '@/Components/MiniTherapyComponent.vue'
import MiniGroupTherapyComponent from '@/Components/MiniGroupTherapyComponent.vue'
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
  await axios.get(route('api.therapies.public', { page: therapies.value.page, seed: visitSeed }))
    .then((res) => {
      if (therapies.value.page === 1) therapies.value.data = []
      
      therapies.value.data = [
        ...therapies.value.data,
        ...res.data.data
      ]
      
      updatePage(res.data)
    })
    .catch((err) => {
      console.log(err)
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
            
            <div v-if="loading" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-8">
              <div v-for="i in 6" :key="i" class="w-full h-64 bg-gray-200 rounded-lg animate-pulse"></div>
            </div>
            <div v-else class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-8">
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

            <div v-if="!therapies.data.length && !loading" class="text-center text-gray-600 py-12">
              {{ t('guest.public_therapies.empty') }}
            </div>

            <div v-if="loading" class="text-center text-blue-600 py-8">
              {{ t('guest.public_therapies.loading') }}
            </div>

            <div v-if="therapies.page > 0 && !loading" class="text-center mt-8">
              <button
                @click="getTherapies"
                class="px-6 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition-colors"
              >
                {{ t('guest.public_therapies.load_more') }}
              </button>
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