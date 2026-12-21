<template>
  <ReportShell
    :title="$t('accounting.reports_list.ar_aging')"
    :gate="gate"
    :loading="loading"
    :has-data="!!data"
    @update="load"
    @download="download"
  >
    <template #filters>
      <BaseInputGroup :label="$t('accounting.as_of')">
        <BaseDatePicker v-model="filters.as_of" />
      </BaseInputGroup>
      <BaseSwitch v-model="filters.detail" :label-right="$t('accounting.show_invoices')" class="mb-2" />
    </template>

    <div v-if="data" class="space-y-6">
      <div class="overflow-x-auto bg-white border border-gray-200 rounded-lg shadow">
        <table class="min-w-full text-sm">
          <thead class="bg-gray-50">
            <tr class="text-xs tracking-wider text-left text-gray-500 uppercase">
              <th class="px-4 py-3">{{ $t('accounting.customer') }}</th>
              <th v-for="b in buckets" :key="b.key" class="px-4 py-3 text-right">{{ b.label }}</th>
              <th class="px-4 py-3 text-right">{{ $t('accounting.total') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr v-for="c in data.customers" :key="c.customer_id">
              <td class="px-4 py-2">{{ c.customer_name }} <span class="text-xs text-gray-400">({{ c.invoice_count }})</span></td>
              <td v-for="b in buckets" :key="b.key" class="px-4 py-2 text-right whitespace-nowrap">
                {{ c[b.key] ? formatMinor(c[b.key]) : '' }}
              </td>
              <td class="px-4 py-2 font-medium text-right whitespace-nowrap">{{ formatMinor(c.total) }}</td>
            </tr>
          </tbody>
          <tfoot class="font-semibold bg-gray-50">
            <tr>
              <td class="px-4 py-3">{{ $t('accounting.totals') }}</td>
              <td v-for="b in buckets" :key="b.key" class="px-4 py-3 text-right whitespace-nowrap">{{ formatMinor(data.totals[b.key]) }}</td>
              <td class="px-4 py-3 text-right whitespace-nowrap">{{ formatMinor(data.total) }}</td>
            </tr>
          </tfoot>
        </table>
      </div>

      <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-sm bg-white border border-gray-200 rounded-lg shadow">
        <span>
          {{ $t('accounting.ledger_ar') }}: <strong>{{ formatMinor(data.ledger_ar_balance) }}</strong>
          <StatusChip class="ml-2" :ok="data.reconciled" :ok-text="$t('accounting.reconciled_ledger')" :bad-text="$t('accounting.difference_amount', { amount: formatMinor(data.difference) })" />
        </span>
        <span class="text-xs text-gray-400">{{ data.note }}</span>
      </div>

      <div v-if="data.invoices" class="overflow-x-auto bg-white border border-gray-200 rounded-lg shadow">
        <table class="min-w-full text-sm">
          <thead class="bg-gray-50">
            <tr class="text-xs tracking-wider text-left text-gray-500 uppercase">
              <th class="px-4 py-3">{{ $t('accounting.invoice') }}</th>
              <th class="px-4 py-3">{{ $t('accounting.customer') }}</th>
              <th class="px-4 py-3">{{ $t('accounting.due_date') }}</th>
              <th class="px-4 py-3 text-right">{{ $t('accounting.days_past_due') }}</th>
              <th class="px-4 py-3 text-right">{{ $t('accounting.outstanding') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr v-for="i in data.invoices" :key="i.invoice_id">
              <td class="px-4 py-2">
                <router-link :to="`/admin/invoices/${i.invoice_id}/view`" class="font-medium text-primary-500">{{ i.invoice_number }}</router-link>
              </td>
              <td class="px-4 py-2">{{ i.customer_name }}</td>
              <td class="px-4 py-2 whitespace-nowrap">{{ formatDate(i.due_date) }}</td>
              <td class="px-4 py-2 text-right">{{ i.days_past_due > 0 ? i.days_past_due : '' }}</td>
              <td class="px-4 py-2 text-right whitespace-nowrap">{{ formatMinor(i.outstanding) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </ReportShell>
</template>

<script setup>
import { computed, reactive } from 'vue'
import { useI18n } from 'vue-i18n'
import { formatDate, formatMinor, todayISO } from '@/scripts/helpers/accounting'
import ReportShell from '../components/ReportShell.vue'
import StatusChip from '../components/StatusChip.vue'
import { useReport } from './useReport'

const { t } = useI18n()
const filters = reactive({ as_of: todayISO(), detail: false })

const { data, loading, gate, load, download } = useReport('ar-aging', () => ({
  as_of: filters.as_of,
  detail: filters.detail ? 1 : 0,
}))

const buckets = computed(() => [
  { key: 'bucket_0_30', label: t('accounting.bucket_0_30') },
  { key: 'bucket_31_60', label: t('accounting.bucket_31_60') },
  { key: 'bucket_61_90', label: t('accounting.bucket_61_90') },
  { key: 'bucket_90_plus', label: t('accounting.bucket_90_plus') },
])
</script>
