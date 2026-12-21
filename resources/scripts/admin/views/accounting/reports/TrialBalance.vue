<template>
  <ReportShell
    :title="$t('accounting.reports_list.trial_balance')"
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
      <BaseSwitch v-model="filters.include_zero" :label-right="$t('accounting.include_zero')" class="mb-2" />
    </template>

    <div v-if="data" class="overflow-x-auto bg-white border border-gray-200 rounded-lg shadow">
      <table class="min-w-full text-sm divide-y divide-gray-200">
        <thead class="bg-gray-50">
          <tr class="text-xs tracking-wider text-left text-gray-500 uppercase">
            <th class="px-4 py-3">{{ $t('accounting.code') }}</th>
            <th class="px-4 py-3">{{ $t('accounting.name') }}</th>
            <th class="hidden px-4 py-3 sm:table-cell">{{ $t('accounting.type') }}</th>
            <th class="px-4 py-3 text-right">{{ $t('accounting.debit') }}</th>
            <th class="px-4 py-3 text-right">{{ $t('accounting.credit') }}</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-gray-100">
          <tr v-for="r in data.rows" :key="r.account_id">
            <td class="px-4 py-2 font-mono text-gray-600">{{ r.code }}</td>
            <td class="px-4 py-2" :style="{ paddingLeft: `${1 + (r.level || 0) * 1.25}rem` }">{{ r.name }}</td>
            <td class="hidden px-4 py-2 capitalize sm:table-cell">{{ $t(`accounting.types.${r.type}`) }}</td>
            <td class="px-4 py-2 text-right whitespace-nowrap">{{ r.debit ? formatMinor(r.debit) : '' }}</td>
            <td class="px-4 py-2 text-right whitespace-nowrap">{{ r.credit ? formatMinor(r.credit) : '' }}</td>
          </tr>
        </tbody>
        <tfoot class="font-semibold bg-gray-50">
          <tr>
            <td class="px-4 py-3" colspan="2">
              {{ $t('accounting.totals') }}
              <StatusChip class="ml-2" :ok="data.balanced" :ok-text="$t('accounting.balanced')" :bad-text="$t('accounting.not_balanced')" />
            </td>
            <td class="hidden sm:table-cell" />
            <td class="px-4 py-3 text-right whitespace-nowrap">{{ formatMinor(data.total_debit) }}</td>
            <td class="px-4 py-3 text-right whitespace-nowrap">{{ formatMinor(data.total_credit) }}</td>
          </tr>
        </tfoot>
      </table>
    </div>
  </ReportShell>
</template>

<script setup>
import { reactive } from 'vue'
import { formatMinor, todayISO } from '@/scripts/helpers/accounting'
import ReportShell from '../components/ReportShell.vue'
import StatusChip from '../components/StatusChip.vue'
import { useReport } from './useReport'

const filters = reactive({ as_of: todayISO(), include_zero: false })

const { data, loading, gate, load, download } = useReport('trial-balance', () => ({
  as_of: filters.as_of,
  include_zero: filters.include_zero ? 1 : 0,
}))
</script>
