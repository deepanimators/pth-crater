<template>
  <ReportShell
    :title="$t('accounting.reports_list.cash_flow')"
    :gate="gate"
    :loading="loading"
    :has-data="!!data"
    @update="load"
    @download="download"
  >
    <template #filters>
      <BaseInputGroup :label="$t('general.from_date')">
        <BaseDatePicker v-model="filters.from_date" />
      </BaseInputGroup>
      <BaseInputGroup :label="$t('general.to_date')">
        <BaseDatePicker v-model="filters.to_date" />
      </BaseInputGroup>
    </template>

    <div v-if="data" class="overflow-x-auto bg-white border border-gray-200 rounded-lg shadow">
      <table class="min-w-full text-sm">
        <thead class="bg-gray-50">
          <tr class="text-xs tracking-wider text-left text-gray-500 uppercase">
            <th class="px-4 py-3">{{ formatDate(data.from_date) }} – {{ formatDate(data.to_date) }}</th>
            <th class="px-4 py-3 text-right">{{ $t('accounting.amount') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr class="bg-gray-50/60">
            <td class="px-4 py-2 text-xs font-semibold text-gray-500 uppercase" colspan="2">{{ $t('accounting.operating_activities') }}</td>
          </tr>
          <tr class="border-t border-gray-100">
            <td class="px-4 py-2 pl-8">{{ $t('accounting.net_income') }}</td>
            <td class="px-4 py-2 text-right whitespace-nowrap">{{ formatMinor(data.net_income) }}</td>
          </tr>
          <tr v-for="(r, i) in data.operating_adjustments" :key="`o${i}`" class="border-t border-gray-100">
            <td class="px-4 py-2 pl-8">{{ r.name }}</td>
            <td class="px-4 py-2 text-right whitespace-nowrap">{{ formatMinor(r.amount) }}</td>
          </tr>
          <tr class="font-semibold border-t border-gray-200">
            <td class="px-4 py-2">{{ $t('accounting.net_operating') }}</td>
            <td class="px-4 py-2 text-right whitespace-nowrap">{{ formatMinor(data.net_operating) }}</td>
          </tr>

          <tr class="bg-gray-50/60">
            <td class="px-4 py-2 text-xs font-semibold text-gray-500 uppercase" colspan="2">{{ $t('accounting.investing_activities') }}</td>
          </tr>
          <tr v-for="(r, i) in data.investing" :key="`i${i}`" class="border-t border-gray-100">
            <td class="px-4 py-2 pl-8">{{ r.name }}</td>
            <td class="px-4 py-2 text-right whitespace-nowrap">{{ formatMinor(r.amount) }}</td>
          </tr>
          <tr class="font-semibold border-t border-gray-200">
            <td class="px-4 py-2">{{ $t('accounting.net_investing') }}</td>
            <td class="px-4 py-2 text-right whitespace-nowrap">{{ formatMinor(data.net_investing) }}</td>
          </tr>

          <tr class="bg-gray-50/60">
            <td class="px-4 py-2 text-xs font-semibold text-gray-500 uppercase" colspan="2">{{ $t('accounting.financing_activities') }}</td>
          </tr>
          <tr v-for="(r, i) in data.financing" :key="`f${i}`" class="border-t border-gray-100">
            <td class="px-4 py-2 pl-8">{{ r.name }}</td>
            <td class="px-4 py-2 text-right whitespace-nowrap">{{ formatMinor(r.amount) }}</td>
          </tr>
          <tr class="font-semibold border-t border-gray-200">
            <td class="px-4 py-2">{{ $t('accounting.net_financing') }}</td>
            <td class="px-4 py-2 text-right whitespace-nowrap">{{ formatMinor(data.net_financing) }}</td>
          </tr>
        </tbody>
        <tfoot class="font-semibold bg-gray-50">
          <tr>
            <td class="px-4 py-3">{{ $t('accounting.net_change') }}</td>
            <td class="px-4 py-3 text-right whitespace-nowrap">{{ formatMinor(data.net_change) }}</td>
          </tr>
          <tr>
            <td class="px-4 py-3">{{ $t('accounting.opening_cash') }}</td>
            <td class="px-4 py-3 text-right whitespace-nowrap">{{ formatMinor(data.opening_cash) }}</td>
          </tr>
          <tr>
            <td class="px-4 py-3">
              {{ $t('accounting.closing_cash') }}
              <StatusChip class="ml-2" :ok="data.balanced" :ok-text="$t('accounting.reconciled_ledger')" :bad-text="$t('accounting.not_balanced')" />
            </td>
            <td class="px-4 py-3 text-right whitespace-nowrap">{{ formatMinor(data.closing_cash) }}</td>
          </tr>
        </tfoot>
      </table>
    </div>

    <p v-if="data && !data.balanced" class="mt-3 text-sm text-red-600">
      {{ $t('accounting.cash_difference', { amount: formatMinor(data.check_difference) }) }}
    </p>
  </ReportShell>
</template>

<script setup>
import { reactive } from 'vue'
import { fiscalRange, formatDate, formatMinor, todayISO } from '@/scripts/helpers/accounting'
import ReportShell from '../components/ReportShell.vue'
import StatusChip from '../components/StatusChip.vue'
import { useReport } from './useReport'

const [from] = fiscalRange()
const filters = reactive({ from_date: from, to_date: todayISO() })

const { data, loading, gate, load, download } = useReport('cash-flow', () => ({
  from_date: filters.from_date,
  to_date: filters.to_date,
}))
</script>
