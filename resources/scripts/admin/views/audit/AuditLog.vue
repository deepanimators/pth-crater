<template>
  <BasePage>
    <BasePageHeader :title="$t('audit.title')">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem :title="$t('general.home')" to="/admin/dashboard" />
        <BaseBreadcrumbItem :title="$t('audit.title')" to="#" active />
      </BaseBreadcrumb>
      <template #actions>
        <BaseButton variant="primary-outline" class="mr-3" :loading="verifying" @click="verifyChain">
          {{ $t('audit.verify_chain') }}
        </BaseButton>
        <BaseButton variant="primary" :loading="exporting" @click="exportCsv">
          {{ $t('audit.export_csv') }}
        </BaseButton>
      </template>
    </BasePageHeader>

    <ModuleLockedState v-if="lock" :lock="lock" class="mt-6" />

    <template v-else>
      <div
        v-if="verifyResult"
        class="p-3 mt-4 text-sm rounded-md"
        :class="verifyResult.verified ? 'bg-green-50 text-green-800' : 'bg-red-50 text-red-800'"
      >
        <template v-if="verifyResult.verified">
          {{ $t('audit.chain_ok', { count: verifyResult.checked }) }}
        </template>
        <template v-else>
          {{ $t('audit.chain_broken', { id: verifyResult.first_break ? verifyResult.first_break.id : '?', reason: verifyResult.first_break ? verifyResult.first_break.reason : '' }) }}
        </template>
      </div>

      <div class="grid grid-cols-1 gap-3 mt-5 md:grid-cols-3 lg:grid-cols-6">
        <BaseInputGroup :label="$t('general.search')" class="lg:col-span-2">
          <BaseInput v-model="filters.search" type="text" :placeholder="$t('general.search')" />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('general.from_date')">
          <BaseDatePicker v-model="filters.from_date" :calendar-button="true" calendar-button-icon="calendar" />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('general.to_date')">
          <BaseDatePicker v-model="filters.to_date" :calendar-button="true" calendar-button-icon="calendar" />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('audit.user')">
          <select v-model="filters.user_id" class="w-full text-sm border-gray-200 rounded-md">
            <option value="">{{ $t('general.all') }}</option>
            <option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}</option>
          </select>
        </BaseInputGroup>
        <BaseInputGroup :label="$t('audit.event')">
          <select v-model="filters.event" class="w-full text-sm border-gray-200 rounded-md">
            <option value="">{{ $t('general.all') }}</option>
            <option v-for="e in events" :key="e" :value="e">{{ humanize(e) }}</option>
          </select>
        </BaseInputGroup>
        <BaseInputGroup :label="$t('audit.record_type')">
          <select v-model="filters.auditable_type" class="w-full text-sm border-gray-200 rounded-md">
            <option value="">{{ $t('general.all') }}</option>
            <option v-for="r in recordTypes" :key="r" :value="r">{{ r }}</option>
          </select>
        </BaseInputGroup>
      </div>

      <div class="mt-5 overflow-x-auto bg-white rounded-md shadow">
        <table class="min-w-full text-sm">
          <thead class="text-left text-gray-500 bg-gray-50">
            <tr>
              <th class="w-8 px-2 py-2" />
              <th class="px-4 py-2">{{ $t('audit.time') }}</th>
              <th class="px-4 py-2">{{ $t('audit.user') }}</th>
              <th class="px-4 py-2">{{ $t('audit.event') }}</th>
              <th class="px-4 py-2">{{ $t('audit.record') }}</th>
              <th class="px-4 py-2">{{ $t('audit.ip_address') }}</th>
            </tr>
          </thead>
          <tbody>
            <template v-for="log in logs" :key="log.id">
              <tr class="border-t cursor-pointer hover:bg-gray-50" @click="toggle(log.id)">
                <td class="px-2 py-2 text-gray-400">
                  <BaseIcon :name="open[log.id] ? 'ChevronDownIcon' : 'ChevronRightIcon'" class="w-4 h-4" />
                </td>
                <td class="px-4 py-2 whitespace-nowrap">{{ formatTime(log.created_at) }}</td>
                <td class="px-4 py-2">{{ log.user_name || '-' }}</td>
                <td class="px-4 py-2"><span class="px-2 py-0.5 text-xs rounded-full" :class="eventClass(log.event)">{{ humanize(log.event) }}</span></td>
                <td class="px-4 py-2">{{ log.auditable_label || `${log.auditable_type || ''} ${log.auditable_id || ''}` }}</td>
                <td class="px-4 py-2 whitespace-nowrap">{{ log.ip || '-' }}</td>
              </tr>
              <tr v-if="open[log.id]" class="bg-gray-50">
                <td />
                <td colspan="5" class="px-4 py-3">
                  <div v-if="diffRows(log).length" class="overflow-x-auto">
                    <table class="text-xs">
                      <thead class="text-left text-gray-500"><tr><th class="pr-6">{{ $t('audit.field') }}</th><th class="pr-6">{{ $t('audit.old_value') }}</th><th>{{ $t('audit.new_value') }}</th></tr></thead>
                      <tbody>
                        <tr v-for="row in diffRows(log)" :key="row.field" class="align-top">
                          <td class="pr-6 font-medium text-gray-700">{{ row.field }}</td>
                          <td class="pr-6 text-red-700 break-all">{{ row.old }}</td>
                          <td class="text-green-700 break-all">{{ row.new }}</td>
                        </tr>
                      </tbody>
                    </table>
                  </div>
                  <div class="mt-2 text-xs text-gray-400 break-all">{{ log.method }} {{ log.url }} · {{ log.user_agent }}</div>
                  <div class="mt-1 font-mono text-xs text-gray-400 break-all">{{ log.hash }}</div>
                </td>
              </tr>
            </template>
            <tr v-if="!logs.length && !loading">
              <td colspan="6" class="px-4 py-8 text-center text-gray-500">{{ $t('audit.no_logs') }}</td>
            </tr>
          </tbody>
        </table>
      </div>

      <div class="flex items-center justify-between mt-4 text-sm text-gray-600">
        <span>{{ $t('general.showing') }} {{ logs.length }} {{ $t('general.of') }} {{ total }}</span>
        <div class="flex gap-2">
          <BaseButton variant="primary-outline" size="sm" :disabled="page <= 1" @click="go(page - 1)">&lsaquo;</BaseButton>
          <span class="px-2 py-1">{{ page }} / {{ lastPage }}</span>
          <BaseButton variant="primary-outline" size="sm" :disabled="page >= lastPage" @click="go(page + 1)">&rsaquo;</BaseButton>
        </div>
      </div>
    </template>
  </BasePage>
</template>

<script setup>
import { onMounted, reactive, ref } from 'vue'
import axios from 'axios'
import { debouncedWatch } from '@vueuse/core'
import { useAuditLogStore } from '@/scripts/admin/stores/audit-log'
import { handleError } from '@/scripts/helpers/error-handling'
import { getModuleLock } from '@/scripts/helpers/module-locked'
import ModuleLockedState from '@/scripts/components/ModuleLockedState.vue'

const store = useAuditLogStore()
const logs = ref([])
const users = ref([])
const open = reactive({})
const page = ref(1)
const lastPage = ref(1)
const total = ref(0)
const loading = ref(false)
const lock = ref(null)
const verifying = ref(false)
const exporting = ref(false)
const verifyResult = ref(null)

const filters = reactive({ search: '', from_date: '', to_date: '', user_id: '', event: '', auditable_type: '' })

const events = ['created', 'updated', 'deleted', 'restored', 'status_changed', 'void', 'reverse', 'login', 'logout', 'failed_login', 'sent_email', 'exported']
const recordTypes = ['Invoice', 'Estimate', 'Payment', 'Expense', 'Customer', 'Item', 'Vendor', 'Bill', 'BillPayment', 'Account', 'JournalEntry', 'BankAccount', 'BankTransaction', 'RecurringInvoice', 'User', 'Company', 'CompanySetting', 'TaxType']

debouncedWatch(filters, () => { page.value = 1; load() }, { debounce: 400 })

const humanize = (s) => String(s || '').replace(/_/g, ' ').replace(/^\w/, (c) => c.toUpperCase())
const eventClass = (e) =>
  ({ created: 'bg-green-100 text-green-800', deleted: 'bg-red-100 text-red-800', failed_login: 'bg-red-100 text-red-800', updated: 'bg-blue-100 text-blue-800' }[e] || 'bg-gray-100 text-gray-700')
const formatTime = (v) => (v ? new Date(v).toLocaleString() : '')
const toggle = (id) => (open[id] = !open[id])
const show = (v) => (v === null || v === undefined ? '' : typeof v === 'object' ? JSON.stringify(v) : String(v))

function diffRows(log) {
  const o = log.old_values || {}
  const n = log.new_values || {}
  const keys = Array.from(new Set([...(log.changed_fields || []), ...Object.keys(o), ...Object.keys(n)]))
  return keys.map((field) => ({ field, old: show(o[field]), new: show(n[field]) })).filter((r) => r.old !== r.new)
}

async function load() {
  loading.value = true
  try {
    const res = await store.list({ ...filters, page: page.value, limit: 25 })
    logs.value = res.data.data
    lastPage.value = res.data.meta.last_page
    total.value = res.data.meta.total
  } catch (err) {
    lock.value = getModuleLock(err)
    if (!lock.value) handleError(err)
  } finally {
    loading.value = false
  }
}

function go(p) { page.value = p; load() }

async function verifyChain() {
  verifying.value = true
  try {
    const res = await store.verify({ from_date: filters.from_date, to_date: filters.to_date })
    verifyResult.value = res.data
  } finally { verifying.value = false }
}

// authenticated download (session cookie) -> blob -> file
async function exportCsv() {
  exporting.value = true
  try {
    const res = await store.exportCsv(filters)
    const url = URL.createObjectURL(res.data)
    const a = document.createElement('a')
    a.href = url
    a.download = 'audit-log.csv'
    document.body.appendChild(a)
    a.click()
    a.remove()
    URL.revokeObjectURL(url)
  } finally { exporting.value = false }
}

onMounted(async () => {
  load()
  try {
    const res = await axios.get('/api/v1/users', { params: { limit: 'all' } })
    users.value = res.data.data
  } catch (e) { /* optional */ }
})
</script>
