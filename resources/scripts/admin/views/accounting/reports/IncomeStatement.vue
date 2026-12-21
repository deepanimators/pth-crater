<template>
  <ReportShell
    :title="$t('accounting.reports_list.income_statement')"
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
      <BaseSwitch v-model="filters.compare" :label-right="$t('accounting.compare_previous')" class="mb-2" />
    </template>

    <div v-if="data" class="overflow-x-auto bg-white border border-gray-200 rounded-lg shadow">
      <table class="min-w-full text-sm">
        <thead class="bg-gray-50">
          <tr class="text-xs tracking-wider text-left text-gray-500 uppercase">
            <th class="px-4 py-3">{{ formatDate(data.from_date) }} – {{ formatDate(data.to_date) }}</th>
            <th class="px-4 py-3 text-right">{{ $t('accounting.amount') }}</th>
            <th v-if="comparing" class="px-4 py-3 text-right">
              {{ formatDate(data.compare_from_date) }} – {{ formatDate(data.compare_to_date) }}
            </th>
          </tr>
        </thead>
        <tbody>
          <template v-for="block in blocks" :key="block.key">
            <tr class="bg-gray-50/60">
              <td class="px-4 py-2 text-xs font-semibold text-gray-500 uppercase" :colspan="comparing ? 3 : 2">
                {{ block.label }}
              </td>
            </tr>
            <tr v-for="r in data.sections[block.key]" :key="r.key" class="border-t border-gray-100">
              <td class="px-4 py-2 pl-8"><span v-if="r.code" class="mr-2 font-mono text-gray-400">{{ r.code }}</span>{{ r.name }}</td>
              <td class="px-4 py-2 text-right whitespace-nowrap">{{ formatMinor(r.amount) }}</td>
              <td v-if="comparing" class="px-4 py-2 text-right whitespace-nowrap">{{ formatMinor(r.compare_amount) }}</td>
            </tr>
            <tr v-if="block.total" class="font-semibold border-t border-gray-200">
              <td class="px-4 py-2">{{ block.totalLabel }}</td>
              <td class="px-4 py-2 text-right whitespace-nowrap">{{ formatMinor(data[block.total]) }}</td>
              <td v-if="comparing" class="px-4 py-2 text-right whitespace-nowrap">
                {{ formatMinor(data.compare && data.compare[block.total]) }}
              </td>
            </tr>
          </template>
        </tbody>
        <tfoot class="font-semibold bg-gray-50">
          <tr v-for="s in summary" :key="s.key" :class="s.key === 'net_income' ? 'text-base' : ''">
            <td class="px-4 py-3">{{ s.label }}</td>
            <td class="px-4 py-3 text-right whitespace-nowrap" :class="data[s.key] < 0 ? 'text-red-600' : ''">
              {{ formatMinor(data[s.key]) }}
            </td>
            <td v-if="comparing" class="px-4 py-3 text-right whitespace-nowrap">
              {{ formatMinor(data.compare && data.compare[s.key]) }}
            </td>
          </tr>
        </tfoot>
      </table>
    </div>
  </ReportShell>
</template>

<script setup>
import { computed, reactive } from 'vue'
import { useI18n } from 'vue-i18n'
import { fiscalRange, formatDate, formatMinor, todayISO } from '@/scripts/helpers/accounting'
import ReportShell from '../components/ReportShell.vue'
import { useReport } from './useReport'

const { t } = useI18n()
const [from] = fiscalRange()

const filters = reactive({ from_date: from, to_date: todayISO(), compare: false })

const { data, loading, gate, load, download } = useReport('income-statement', () => ({
  from_date: filters.from_date,
  to_date: filters.to_date,
  compare: filters.compare ? 1 : 0,
}))

const comparing = computed(() => !!(data.value && data.value.compare_from_date))

const blocks = computed(() => [
  { key: 'operating_income', label: t('accounting.operating_income'), total: 'total_operating_income', totalLabel: t('accounting.total_operating_income') },
  { key: 'other_income', label: t('accounting.other_income'), total: 'total_other_income', totalLabel: t('accounting.total_other_income') },
  { key: 'cost_of_goods', label: t('accounting.cost_of_goods'), total: 'total_cost_of_goods', totalLabel: t('accounting.total_cost_of_goods') },
  { key: 'operating_expenses', label: t('accounting.operating_expenses'), total: 'total_operating_expenses', totalLabel: t('accounting.total_operating_expenses') },
])

const summary = computed(() => [
  { key: 'total_income', label: t('accounting.total_income') },
  { key: 'gross_profit', label: t('accounting.gross_profit') },
  { key: 'total_expenses', label: t('accounting.total_expenses') },
  { key: 'net_income', label: t('accounting.net_income') },
])
</script>
