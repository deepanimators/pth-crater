<template>
  <ReportShell
    :title="$t('accounting.reports_list.general_ledger')"
    :gate="gate"
    :loading="loading"
    :has-data="!!data"
    @update="reload"
    @download="download"
  >
    <template #filters>
      <BaseInputGroup :label="$t('general.from_date')">
        <BaseDatePicker v-model="filters.from_date" />
      </BaseInputGroup>
      <BaseInputGroup :label="$t('general.to_date')">
        <BaseDatePicker v-model="filters.to_date" />
      </BaseInputGroup>
      <BaseInputGroup :label="$t('accounting.account')" class="w-64">
        <AccountSelect v-model="filters.account_id" can-deselect include-inactive :placeholder="$t('accounting.all_accounts')" />
      </BaseInputGroup>
    </template>

    <div v-if="data" class="space-y-6">
      <p v-if="!data.accounts.length" class="text-sm text-gray-500">{{ $t('accounting.no_results') }}</p>

      <div v-for="acc in data.accounts" :key="acc.account_id" class="overflow-x-auto bg-white border border-gray-200 rounded-lg shadow">
        <div class="flex flex-wrap items-center justify-between px-4 py-3 bg-gray-50">
          <h3 class="font-semibold text-gray-900">
            <span class="mr-2 font-mono text-gray-500">{{ acc.code }}</span>{{ acc.name }}
          </h3>
          <span class="text-sm text-gray-500">
            {{ $t('accounting.opening_balance') }}: <strong class="text-gray-900">{{ formatMinor(acc.opening_balance) }}</strong>
          </span>
        </div>

        <table class="min-w-full text-sm">
          <thead>
            <tr class="text-xs tracking-wider text-left text-gray-500 uppercase border-b border-gray-100">
              <th class="px-4 py-2">{{ $t('accounting.entry_date') }}</th>
              <th class="px-4 py-2">{{ $t('accounting.entry_number') }}</th>
              <th class="hidden px-4 py-2 md:table-cell">{{ $t('accounting.memo') }}</th>
              <th class="px-4 py-2 text-right">{{ $t('accounting.debit') }}</th>
              <th class="px-4 py-2 text-right">{{ $t('accounting.credit') }}</th>
              <th class="px-4 py-2 text-right">{{ $t('accounting.balance') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr v-for="(l, i) in acc.lines" :key="i">
              <td class="px-4 py-2 whitespace-nowrap">{{ formatDate(l.date) }}</td>
              <td class="px-4 py-2 whitespace-nowrap">
                {{ l.number }}
                <span class="block text-xs text-gray-400">
                  <SourceCell :type="l.source_type" :id="l.source_id" />
                </span>
              </td>
              <td class="hidden px-4 py-2 md:table-cell">{{ l.memo }}</td>
              <td class="px-4 py-2 text-right whitespace-nowrap">{{ l.debit ? formatMinor(l.debit) : '' }}</td>
              <td class="px-4 py-2 text-right whitespace-nowrap">{{ l.credit ? formatMinor(l.credit) : '' }}</td>
              <td class="px-4 py-2 text-right whitespace-nowrap">{{ formatMinor(l.running_balance) }}</td>
            </tr>
          </tbody>
          <tfoot class="font-semibold bg-gray-50">
            <tr>
              <td class="px-4 py-2" colspan="3">{{ $t('accounting.totals') }}</td>
              <td class="px-4 py-2 text-right whitespace-nowrap">{{ formatMinor(acc.total_debit) }}</td>
              <td class="px-4 py-2 text-right whitespace-nowrap">{{ formatMinor(acc.total_credit) }}</td>
              <td />
            </tr>
          </tfoot>
        </table>
      </div>

      <Pager :page="data.page" :last-page="lastPage" :total="data.total_lines" @change="goTo" />
    </div>
  </ReportShell>
</template>

<script setup>
import { computed, reactive, ref } from 'vue'
import { fiscalRange, formatDate, formatMinor, todayISO } from '@/scripts/helpers/accounting'
import AccountSelect from '../components/AccountSelect.vue'
import Pager from '../components/Pager.vue'
import ReportShell from '../components/ReportShell.vue'
import SourceCell from '../components/SourceCell.vue'
import { useReport } from './useReport'

const LIMIT = 300
const [from] = fiscalRange()
const page = ref(1)
const filters = reactive({ from_date: from, to_date: todayISO(), account_id: null })

const params = () => {
  const p = { from_date: filters.from_date, to_date: filters.to_date, page: page.value, limit: LIMIT }
  if (filters.account_id) p.account_id = filters.account_id

  return p
}

const { data, loading, gate, load, download } = useReport('general-ledger', params)

const lastPage = computed(() => (data.value ? Math.max(1, Math.ceil(data.value.total_lines / LIMIT)) : 1))

function reload() {
  page.value = 1
  load()
}

function goTo(p) {
  page.value = p
  load()
}
</script>
