<template>
  <BasePage>
    <BasePageHeader :title="$t('banking.transactions')">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem :title="$t('general.home')" to="/admin/dashboard" />
        <BaseBreadcrumbItem :title="$t('banking.transactions')" to="#" active />
      </BaseBreadcrumb>

      <template #actions>
        <BaseButton v-if="!gate" variant="primary-outline" :loading="auto" @click="autoCategorize">
          <template #left="slotProps">
            <BaseIcon name="LightningBoltIcon" :class="slotProps.class" />
          </template>
          {{ $t('banking.auto_categorize') }}
        </BaseButton>
        <BaseButton v-if="!gate" class="ml-3" variant="primary" @click="$router.push('/admin/banking/accounts')">
          <template #left="slotProps">
            <BaseIcon name="UploadIcon" :class="slotProps.class" />
          </template>
          {{ $t('banking.import_statement') }}
        </BaseButton>
      </template>
    </BasePageHeader>

    <AccountingGate :gate="gate">
      <!-- status tabs -->
      <div class="flex mt-6 overflow-x-auto border-b border-gray-200">
        <button
          v-for="s in statuses"
          :key="s"
          type="button"
          class="px-5 py-2 -mb-px text-sm font-medium whitespace-nowrap border-b-2"
          :class="filters.status === s ? 'border-primary-500 text-gray-900' : 'border-transparent text-gray-500 hover:text-gray-700'"
          @click="filters.status = s"
        >
          {{ $t(`banking.status.${s}`) }}
        </button>
      </div>

      <div class="grid gap-4 mt-5 sm:grid-cols-2 lg:grid-cols-5">
        <BaseInputGroup :label="$t('banking.bank_account')">
          <BaseMultiselect
            v-model="filters.bank_account_id"
            :options="accountOptions"
            value-prop="id"
            label="name"
            track-by="name"
            can-deselect
            :placeholder="$t('banking.all_accounts')"
          />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('banking.direction')">
          <BaseMultiselect
            v-model="filters.direction"
            :options="directionOptions"
            value-prop="value"
            label="label"
            track-by="label"
            :can-deselect="false"
          />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('general.from_date')">
          <BaseDatePicker v-model="filters.from_date" />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('general.to_date')">
          <BaseDatePicker v-model="filters.to_date" />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('general.search')">
          <BaseInput v-model="filters.search" :placeholder="$t('banking.search_transactions')" />
        </BaseInputGroup>
      </div>

      <AccTable
        class="mt-4"
        :columns="columns"
        :rows="store.transactions"
        :loading="loading"
        :empty-text="$t('banking.no_transactions_found')"
      >
        <template #cell-txn_date="{ row }">{{ formatDate(row.txn_date) }}</template>

        <template #cell-description="{ row }">
          <span class="block max-w-md break-words">{{ row.description }}</span>
          <span v-if="row.bank_account && !filters.bank_account_id" class="text-xs text-gray-400">{{ row.bank_account.name }}</span>
        </template>

        <template #cell-amount="{ row }">
          <span class="font-semibold whitespace-nowrap" :class="row.amount >= 0 ? 'text-green-600' : 'text-red-600'">
            {{ row.amount >= 0 ? '+' : '' }}{{ formatMinor(row.amount) }}
          </span>
        </template>

        <template #cell-category="{ row }">
          <template v-if="row.category_account">
            {{ row.category_account.code }} · {{ row.category_account.name }}
          </template>
          <template v-else-if="row.matched_type">
            <span class="px-2 py-0.5 text-xs text-blue-800 bg-blue-100 rounded">
              {{ $t(`accounting.sources.${row.matched_type}`) }} #{{ row.matched_id }}
            </span>
          </template>
          <template v-else-if="row.suggested_account">
            <button
              type="button"
              class="inline-flex items-center px-2 py-1 text-xs text-yellow-800 bg-yellow-100 rounded-full hover:bg-yellow-200"
              :title="row.suggestion_reason || ''"
              @click="accept(row)"
            >
              {{ $t('banking.suggested_pill') }}: {{ row.suggested_account.name }}
              <span v-if="row.confidence" class="ml-1 font-semibold">{{ row.confidence }}%</span>
            </button>
          </template>
          <span v-else class="text-gray-400">—</span>
        </template>

        <template #cell-status="{ row }">
          <BaseBadge
            :bg-color="STATUS_STYLES[row.status].bg"
            :color="STATUS_STYLES[row.status].color"
            class="!normal-case !text-xs rounded"
          >
            {{ $t(`banking.status.${row.status}`) }}
          </BaseBadge>
        </template>

        <template #cell-actions="{ row }">
          <div class="flex items-center justify-end space-x-3 text-gray-500">
            <template v-if="row.status === 'uncategorized'">
              <button type="button" class="hover:text-primary-500" :title="$t('banking.categorize')" @click="openModal(row, 'categorize')">
                <BaseIcon name="TagIcon" class="w-5 h-5" />
              </button>
              <button type="button" class="hover:text-primary-500" :title="$t('banking.match')" @click="openModal(row, 'match')">
                <BaseIcon name="LinkIcon" class="w-5 h-5" />
              </button>
              <button type="button" class="hover:text-red-600" :title="$t('banking.ignore')" @click="ignore(row)">
                <BaseIcon name="EyeOffIcon" class="w-5 h-5" />
              </button>
            </template>
            <button v-else type="button" class="hover:text-primary-500" :title="$t('banking.undo')" @click="undo(row)">
              <BaseIcon name="ReplyIcon" class="w-5 h-5" />
            </button>
          </div>
        </template>
      </AccTable>

      <Pager :page="page" :last-page="meta.last_page" :total="meta.total" @change="goTo" />
    </AccountingGate>

    <TransactionModal
      :show="modal.show"
      :transaction-id="modal.id"
      :initial-tab="modal.tab"
      @close="modal.show = false"
      @changed="load"
    />
  </BasePage>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { debouncedWatch } from '@vueuse/core'
import { useBankingStore } from '@/scripts/admin/stores/accounting/banking'
import { STATUS_STYLES, formatDate, formatMinor, notifyError, notifySuccess, useGate } from '@/scripts/helpers/accounting'
import AccTable from './components/AccTable.vue'
import AccountingGate from './components/AccountingGate.vue'
import Pager from './components/Pager.vue'
import TransactionModal from './components/TransactionModal.vue'

const { t } = useI18n()
const route = useRoute()
const store = useBankingStore()
const { gate, run } = useGate()

const statuses = ['uncategorized', 'categorized', 'matched', 'ignored']
const loading = ref(true)
const auto = ref(false)
const page = ref(1)
const modal = reactive({ show: false, id: null, tab: 'categorize' })

const filters = reactive({
  status: statuses.includes(route.query.status) ? route.query.status : 'uncategorized',
  bank_account_id: route.query.bank_account_id ? Number(route.query.bank_account_id) : null,
  direction: '',
  from_date: '',
  to_date: '',
  search: '',
})

const meta = computed(() => store.transactionsMeta)
const accountOptions = computed(() => store.bankAccounts)

const directionOptions = computed(() => [
  { value: '', label: t('banking.all_directions') },
  { value: 'in', label: t('banking.money_in') },
  { value: 'out', label: t('banking.money_out') },
])

const columns = computed(() => [
  { key: 'txn_date', label: t('banking.date') },
  { key: 'description', label: t('banking.description') },
  { key: 'amount', label: t('banking.amount'), align: 'right' },
  { key: 'category', label: t('banking.category') },
  { key: 'status', label: t('accounting.status') },
  { key: 'actions', label: '', align: 'right' },
])

async function load() {
  loading.value = true

  const params = { page: page.value, limit: 20 }
  Object.keys(filters).forEach((k) => {
    if (filters[k]) params[k] = filters[k]
  })

  await run(() => store.fetchTransactions(params))
  loading.value = false
}

function goTo(p) {
  page.value = p
  load()
}

function openModal(row, tab) {
  modal.id = row.id
  modal.tab = tab
  modal.show = true
}

async function accept(row) {
  try {
    await store.categorize(row.id, { account_id: row.suggested_account_id })
    notifySuccess(t('banking.categorized'))
    load()
  } catch (err) {
    notifyError(err)
  }
}

async function ignore(row) {
  try {
    await store.ignoreTransaction(row.id)
    load()
  } catch (err) {
    notifyError(err)
  }
}

async function undo(row) {
  try {
    await store.undoTransaction(row.id)
    notifySuccess(t('banking.undone'))
    load()
  } catch (err) {
    notifyError(err)
  }
}

async function autoCategorize() {
  auto.value = true

  try {
    const { data } = await store.autoCategorize(
      filters.bank_account_id ? { bank_account_id: filters.bank_account_id } : {}
    )

    notifySuccess(
      t('banking.auto_result', {
        categorized: data.categorized || 0,
        suggested: data.suggested || 0,
        matched: data.matched || 0,
      })
    )
    load()
  } catch (err) {
    notifyError(err)
  } finally {
    auto.value = false
  }
}

debouncedWatch(
  filters,
  () => {
    page.value = 1
    load()
  },
  { debounce: 400 }
)

onMounted(async () => {
  await run(() => store.fetchBankAccounts())
  store.fetchCategories({ include_assets: 1 }).catch(() => {})
  load()
})
</script>
