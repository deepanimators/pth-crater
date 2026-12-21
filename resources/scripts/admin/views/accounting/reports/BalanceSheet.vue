<template>
  <ReportShell
    :title="$t('accounting.reports_list.balance_sheet')"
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
      <BaseSwitch v-model="filters.compare" :label-right="$t('accounting.compare_with')" class="mb-2" />
      <BaseInputGroup v-if="filters.compare" :label="$t('accounting.compare_as_of')">
        <BaseDatePicker v-model="filters.compare_as_of" />
      </BaseInputGroup>
    </template>

    <div v-if="data" class="space-y-6">
      <div v-for="group in groups" :key="group.title" class="overflow-x-auto bg-white border border-gray-200 rounded-lg shadow">
        <table class="min-w-full text-sm">
          <thead class="bg-gray-50">
            <tr class="text-xs tracking-wider text-left text-gray-500 uppercase">
              <th class="px-4 py-3">{{ group.title }}</th>
              <th class="px-4 py-3 text-right">{{ formatDate(data.as_of) }}</th>
              <th v-if="comparing" class="px-4 py-3 text-right">{{ formatDate(data.compare_as_of) }}</th>
            </tr>
          </thead>
          <tbody>
            <template v-for="section in group.sections" :key="section.key">
              <tr v-if="data.sections[section.key] && data.sections[section.key].length" class="bg-gray-50/60">
                <td class="px-4 py-2 text-xs font-semibold text-gray-500 uppercase" :colspan="comparing ? 3 : 2">
                  {{ section.label }}
                </td>
              </tr>
              <tr v-for="r in data.sections[section.key]" :key="r.key" class="border-t border-gray-100">
                <td class="px-4 py-2 pl-8">
                  <span v-if="r.code" class="mr-2 font-mono text-gray-400">{{ r.code }}</span>{{ r.name }}
                </td>
                <td class="px-4 py-2 text-right whitespace-nowrap">{{ formatMinor(r.balance) }}</td>
                <td v-if="comparing" class="px-4 py-2 text-right whitespace-nowrap">{{ formatMinor(r.compare_balance) }}</td>
              </tr>
            </template>
          </tbody>
          <tfoot class="font-semibold bg-gray-50">
            <tr>
              <td class="px-4 py-3">{{ group.totalLabel }}</td>
              <td class="px-4 py-3 text-right whitespace-nowrap">{{ formatMinor(data[group.total]) }}</td>
              <td v-if="comparing" class="px-4 py-3 text-right whitespace-nowrap">
                {{ formatMinor(data.compare && data.compare[group.total]) }}
              </td>
            </tr>
          </tfoot>
        </table>
      </div>

      <div class="flex items-center justify-between px-4 py-3 text-sm font-semibold bg-white border border-gray-200 rounded-lg shadow">
        <span>
          {{ $t('accounting.total_liabilities_equity') }}
          <StatusChip class="ml-2" :ok="data.balanced" :ok-text="$t('accounting.balanced')" :bad-text="$t('accounting.not_balanced')" />
        </span>
        <span class="whitespace-nowrap">{{ formatMinor(data.total_liabilities_and_equity) }}</span>
      </div>
    </div>
  </ReportShell>
</template>

<script setup>
import { computed, reactive } from 'vue'
import { useI18n } from 'vue-i18n'
import moment from 'moment'
import { formatDate, formatMinor, todayISO } from '@/scripts/helpers/accounting'
import ReportShell from '../components/ReportShell.vue'
import StatusChip from '../components/StatusChip.vue'
import { useReport } from './useReport'

const { t } = useI18n()

const filters = reactive({
  as_of: todayISO(),
  compare: false,
  compare_as_of: moment().subtract(1, 'year').format('YYYY-MM-DD'),
})

const { data, loading, gate, load, download } = useReport('balance-sheet', () => {
  const params = { as_of: filters.as_of }
  if (filters.compare && filters.compare_as_of) params.compare_as_of = filters.compare_as_of

  return params
})

const comparing = computed(() => !!(data.value && data.value.compare_as_of))

const groups = computed(() => [
  {
    title: t('accounting.assets'),
    total: 'total_assets',
    totalLabel: t('accounting.total_assets'),
    sections: [
      { key: 'current_assets', label: t('accounting.current_assets') },
      { key: 'fixed_assets', label: t('accounting.fixed_assets') },
    ],
  },
  {
    title: t('accounting.liabilities'),
    total: 'total_liabilities',
    totalLabel: t('accounting.total_liabilities'),
    sections: [
      { key: 'current_liabilities', label: t('accounting.current_liabilities') },
      { key: 'long_term_liabilities', label: t('accounting.long_term_liabilities') },
    ],
  },
  {
    title: t('accounting.equity'),
    total: 'total_equity',
    totalLabel: t('accounting.total_equity'),
    sections: [{ key: 'equity', label: t('accounting.equity') }],
  },
])
</script>
