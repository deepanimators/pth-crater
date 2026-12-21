<template>
  <BasePage>
    <BasePageHeader :title="$t('accounting.journal_entries')">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem :title="$t('general.home')" to="/admin/dashboard" />
        <BaseBreadcrumbItem :title="$t('accounting.journal_entries')" to="#" active />
      </BaseBreadcrumb>

      <template #actions>
        <BaseButton v-if="!gate" variant="primary" @click="$router.push('/admin/accounting/journal-entries/create')">
          <template #left="slotProps">
            <BaseIcon name="PlusIcon" :class="slotProps.class" />
          </template>
          {{ $t('accounting.new_journal_entry') }}
        </BaseButton>
      </template>
    </BasePageHeader>

    <AccountingGate :gate="gate">
      <div class="grid gap-4 mt-6 sm:grid-cols-2 lg:grid-cols-6">
        <BaseInputGroup :label="$t('general.from_date')">
          <BaseDatePicker v-model="filters.from_date" />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('general.to_date')">
          <BaseDatePicker v-model="filters.to_date" />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('accounting.source')">
          <BaseMultiselect
            v-model="filters.source_type"
            :options="sourceOptions"
            value-prop="value"
            label="label"
            track-by="label"
            :can-deselect="false"
          />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('accounting.status')">
          <BaseMultiselect
            v-model="filters.status"
            :options="statusOptions"
            value-prop="value"
            label="label"
            track-by="label"
            :can-deselect="false"
          />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('accounting.account')">
          <AccountSelect
            v-model="filters.account_id"
            can-deselect
            include-inactive
            :placeholder="$t('accounting.all_accounts')"
          />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('general.search')">
          <BaseInput v-model="filters.search" :placeholder="$t('accounting.search_entries')" />
        </BaseInputGroup>
      </div>

      <AccTable class="mt-4" :columns="columns" :rows="store.entries" :loading="loading" :empty-text="$t('accounting.no_entries')">
        <template #cell-entry_date="{ row }">{{ formatDate(row.entry_date) }}</template>
        <template #cell-number="{ row }">
          <button type="button" class="font-medium text-primary-500" @click="view(row)">{{ row.number }}</button>
        </template>
        <template #cell-memo="{ row }">
          <span class="block truncate max-w-xs">{{ row.memo || '-' }}</span>
        </template>
        <template #cell-source_type="{ row }">
          <SourceCell :type="row.source_type" :id="row.source_id" />
        </template>
        <template #cell-total_debit="{ row }">{{ formatMinor(row.total_debit) }}</template>
        <template #cell-status="{ row }">
          <BaseBadge
            :bg-color="STATUS_STYLES[row.status].bg"
            :color="STATUS_STYLES[row.status].color"
            class="!normal-case !text-xs rounded"
          >
            {{ $t(`accounting.statuses.${row.status}`) }}
          </BaseBadge>
        </template>
        <template #cell-actions="{ row }">
          <button type="button" class="text-gray-500 hover:text-primary-500" :title="$t('general.view')" @click="view(row)">
            <BaseIcon name="EyeIcon" class="w-5 h-5" />
          </button>
        </template>
      </AccTable>

      <Pager :page="page" :last-page="meta.last_page" :total="meta.total" @change="goTo" />
    </AccountingGate>

    <JournalEntryModal :show="modal.show" :entry-id="modal.id" @close="modal.show = false" @changed="load" />
  </BasePage>
</template>

<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { debouncedWatch } from '@vueuse/core'
import { useAccountingStore } from '@/scripts/admin/stores/accounting/accounting'
import { STATUS_STYLES, formatDate, formatMinor, useGate } from '@/scripts/helpers/accounting'
import AccTable from './components/AccTable.vue'
import AccountingGate from './components/AccountingGate.vue'
import AccountSelect from './components/AccountSelect.vue'
import JournalEntryModal from './components/JournalEntryModal.vue'
import Pager from './components/Pager.vue'
import SourceCell from './components/SourceCell.vue'

const { t } = useI18n()
const store = useAccountingStore()
const { gate, run } = useGate()

const loading = ref(true)
const page = ref(1)
const modal = reactive({ show: false, id: null })
const filters = reactive({ from_date: '', to_date: '', source_type: '', status: '', account_id: null, search: '' })

const meta = computed(() => store.entriesMeta)

const sourceOptions = computed(() => [
  { value: '', label: t('accounting.all_sources') },
  ...['manual', 'invoice', 'payment', 'expense', 'bank_transaction', 'opening_balance', 'bill', 'bill_payment'].map(
    (value) => ({ value, label: t(`accounting.sources.${value}`) })
  ),
])

const statusOptions = computed(() => [
  { value: '', label: t('accounting.all_statuses') },
  { value: 'posted', label: t('accounting.statuses.posted') },
  { value: 'void', label: t('accounting.statuses.void') },
])

const columns = computed(() => [
  { key: 'entry_date', label: t('accounting.entry_date') },
  { key: 'number', label: t('accounting.entry_number') },
  { key: 'memo', label: t('accounting.memo') },
  { key: 'source_type', label: t('accounting.source') },
  { key: 'total_debit', label: t('accounting.amount'), align: 'right' },
  { key: 'status', label: t('accounting.status') },
  { key: 'actions', label: '', align: 'right' },
])

async function load() {
  loading.value = true

  const params = { page: page.value, limit: 15 }
  Object.keys(filters).forEach((k) => {
    if (filters[k]) params[k] = filters[k]
  })

  await run(() => store.fetchEntries(params))
  loading.value = false
}

function goTo(p) {
  page.value = p
  load()
}

function view(row) {
  modal.id = row.id
  modal.show = true
}

debouncedWatch(
  filters,
  () => {
    page.value = 1
    load()
  },
  { debounce: 400 }
)

watch(
  () => store.entriesMeta.current_page,
  (p) => {
    if (p && p !== page.value) page.value = p
  }
)

onMounted(load)
</script>
