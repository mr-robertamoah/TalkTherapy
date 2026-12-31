<script setup>
import { Head } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import Pagination from '@/Components/Pagination.vue'
import AdminFilterBar from '@/Components/Admin/AdminFilterBar.vue'
import AdminTable from '@/Components/Admin/AdminTable.vue'
import AdminRow from '@/Components/Admin/AdminRow.vue'
import AdminCell from '@/Components/Admin/AdminCell.vue'
import AdminStatusPill from '@/Components/Admin/AdminStatusPill.vue'
import AdminActionButton from '@/Components/Admin/AdminActionButton.vue'
import useAdminListFilters from '@/Composables/useAdminListFilters'
import { hasListFilters } from '@/Support/adminListFilters'
// SCRUM-554: dates in UTC, the days the date filters use.
import { formatUtc } from '@/Support/commissionFree.js'

// SCRUM-387: the admin area's shell (sidebar inside AuthenticatedLayout), kept across admin pages.
defineOptions({ layout: AdminLayout })

// SCRUM-580 (SCRUM-560 M2): the support inbox -- "Contact us" messages, 20 a page with the shared filter bar (status,
// type, the day sent, the search). Open "Problem using TalkTherapy" messages first, then the other open ones oldest
// first, then handled ones newest first. A row never shows what the message says: opening it does, and is recorded.

defineProps({
    messages: { type: Object, required: true },
})

const pager = useAdminListFilters('', { only: ['messages'] })

const columns = [
    { label: 'Reference' },
    { label: 'Type' },
    { label: 'From' },
    { label: 'Sent' },
    { label: 'Status' },
    { label: 'Actions', srOnly: true },
]

const formatDate = (value) => formatUtc(value) || '--'
</script>

<template>
    <Head title="Support messages" />

    <div>
        <div class="my-8 w-full max-w-7xl mx-auto space-y-8 px-4">
            <div>
                <h1 class="text-2xl font-bold text-gray-900">Support messages</h1>
                <div class="w-16 h-1 bg-blue-600 mt-2"></div>
                <div class="mt-2 text-sm text-gray-600">
                    Messages sent through "Contact us". Open one to read it and mark it handled. Every time a message
                    is opened, it is recorded in the read log.
                </div>
            </div>
            <AdminFilterBar
                prop="messages"
                :list="messages"
                dates
                date-label="Sent"
                search-label="Search by name, email, username or reference"
                label="Support message filters"
            />

            <div class="space-y-4">
                <AdminTable :columns="columns" caption="Support messages" :empty="messages.data.length === 0" :empty-text="hasListFilters(messages.filters) ? 'No messages match these filters.' : 'No support messages yet.'">
                    <AdminRow v-for="message in messages.data" :key="message.id">
                        <!-- SCRUM-587: a message involving the viewer (theirs, a ward's, their counsellor's, or about their
                             care): only that it exists. -->
                        <template v-if="message.involved">
                            <AdminCell label="Message">
                                <p class="text-xs text-gray-700">Involves you or someone in your care: another administrator handles this.</p>
                            </AdminCell>
                            <AdminCell label="Status" half>
                                <AdminStatusPill :label="message.statusLabel" :tone="message.status === 'open' ? 'amber' : 'green'" />
                            </AdminCell>
                        </template>
                        <template v-else>
                            <AdminCell label="Reference" half><span class="whitespace-nowrap font-medium text-gray-900">{{ message.reference }}</span></AdminCell>
                            <AdminCell label="Type" half>
                                <span :class="message.type === 'HELP' && message.status === 'open' ? 'font-semibold text-gray-900' : 'text-gray-700'">{{ message.typeLabel }}</span>
                            </AdminCell>
                            <AdminCell label="From">
                                <template v-if="message.sender.kind === 'guest'">
                                    <span class="text-gray-500">Guest:</span> <span class="break-words">{{ message.sender.name }}</span>
                                </template>
                                <template v-else>
                                    <span class="break-words">{{ message.sender.name }}</span>
                                    <span v-if="message.sender.username" class="text-gray-500"> @{{ message.sender.username }}</span>
                                </template>
                            </AdminCell>
                            <AdminCell label="Sent" half><span class="whitespace-nowrap">{{ formatDate(message.createdAt) }}</span></AdminCell>
                            <AdminCell label="Status" half>
                                <AdminStatusPill :label="message.statusLabel" :tone="message.status === 'open' ? 'amber' : 'green'" />
                            </AdminCell>
                            <AdminCell actions>
                                <AdminActionButton
                                    tone="primary"
                                    :href="route('administrator.support_messages.show', { contact: message.id })"
                                    :aria-label="`Open support message ${message.reference}`"
                                >Open</AdminActionButton>
                            </AdminCell>
                        </template>
                    </AdminRow>
                </AdminTable>

                <Pagination :meta="messages.meta" label="Support message pages" @navigate="pager.goToPage" />
            </div>
        </div>
    </div>
</template>
