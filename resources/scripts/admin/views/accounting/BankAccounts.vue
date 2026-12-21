<template>
  <BasePage>
    <BasePageHeader :title="$t('banking.bank_accounts')">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem :title="$t('general.home')" to="/admin/dashboard" />
        <BaseBreadcrumbItem :title="$t('banking.bank_accounts')" to="#" active />
      </BaseBreadcrumb>

      <template #actions>
        <BaseButton v-if="!gate" variant="primary" @click="openCreate">
          <template #left="slotProps">
            <BaseIcon name="PlusIcon" :class="slotProps.class" />
          </template>
          {{ $t('banking.new_bank_account') }}
        </BaseButton>
      </template>
    </BasePageHeader>

    <AccountingGate :gate="gate">
      <!-- summary cards -->
      <div class="grid gap-5 mt-6 md:grid-cols-3">
        <div class="flex items-center justify-between p-6 bg-white rounded-lg shadow">
          <div>
            <p class="text-sm text-gray-500">{{ $t('banking.total_balance') }}</p>
            <p class="mt-1 text-2xl font-semibold text-gray-900">{{ formatMinor(summary.total_balance) }}</p>
          </div>
          <span class="flex items-center justify-center w-12 h-12 text-green-600 bg-green-100 rounded-full">
            <BaseIcon name="CurrencyRupeeIcon" class="w-6 h-6" />
          </span>
        </div>

        <div class="flex items-center justify-between p-6 bg-white rounded-lg shadow">
          <div>
            <p class="text-sm text-gray-500">{{ $t('banking.active_accounts') }}</p>
            <p class="mt-1 text-2xl font-semibold text-gray-900">{{ summary.active_accounts }}</p>
          </div>
          <span class="flex items-center justify-center w-12 h-12 text-blue-600 bg-blue-100 rounded-full">
            <BaseIcon name="LibraryIcon" class="w-6 h-6" />
          </span>
        </div>

        <div class="flex items-center justify-between p-6 bg-white rounded-lg shadow">
          <div>
            <p class="text-sm text-gray-500">{{ $t('banking.recent_transactions') }}</p>
            <p class="mt-1 text-2xl font-semibold text-gray-900">{{ summary.recent_transactions_count }}</p>
          </div>
          <span class="flex items-center justify-center w-12 h-12 text-purple-600 bg-purple-100 rounded-full">
            <BaseIcon name="ClockIcon" class="w-6 h-6" />
          </span>
        </div>
      </div>

      <div v-if="loading" class="py-16 text-center">
        <BaseSpinner class="inline w-8 h-8 text-primary-500" />
      </div>

      <BaseEmptyPlaceholder
        v-else-if="!summary.accounts.length"
        :title="$t('banking.no_accounts')"
        :description="$t('banking.no_accounts_help')"
        class="mt-8"
      >
        <template #actions>
          <BaseButton variant="primary-outline" @click="openCreate">
            <template #left="slotProps">
              <BaseIcon name="PlusIcon" :class="slotProps.class" />
            </template>
            {{ $t('banking.new_bank_account') }}
          </BaseButton>
        </template>
      </BaseEmptyPlaceholder>

      <!-- one card per bank account -->
      <div v-else class="grid gap-6 mt-8 lg:grid-cols-2">
        <div
          v-for="acc in summary.accounts"
          :key="acc.id"
          class="overflow-hidden bg-white rounded-lg shadow"
          :class="acc.is_active ? '' : 'opacity-60'"
        >
          <div class="p-6">
            <div class="flex items-start justify-between">
              <div class="min-w-0">
                <h3 class="text-lg font-semibold text-gray-900 truncate">{{ acc.name }}</h3>
                <p class="text-sm text-gray-500">
                  {{ $t('banking.account_label') }}: {{ acc.mask || '—' }}
                  <span v-if="acc.institution"> · {{ acc.institution }}</span>
                </p>
              </div>
              <p class="ml-4 text-xl font-bold text-gray-900 whitespace-nowrap">{{ formatMinor(acc.balance) }}</p>
            </div>

            <hr class="my-5 border-gray-200" />

            <p class="mb-3 text-xs text-gray-500">{{ $t('banking.recent_transactions_label') }}</p>

            <ul v-if="acc.recent_transactions.length" class="space-y-4">
              <li v-for="tx in acc.recent_transactions" :key="tx.id" class="flex items-start justify-between">
                <div class="flex items-start min-w-0">
                  <span
                    class="mt-1 mr-3"
                    :class="tx.amount >= 0 ? 'text-green-600' : 'text-red-600'"
                  >
                    <BaseIcon :name="tx.amount >= 0 ? 'ArrowUpIcon' : 'ArrowDownIcon'" class="w-4 h-4 transform" :style="{ transform: tx.amount >= 0 ? 'rotate(45deg)' : 'rotate(-45deg)' }" />
                  </span>
                  <div class="min-w-0">
                    <p class="text-sm font-medium text-gray-900 truncate">{{ tx.description }}</p>
                    <p class="text-xs text-gray-500">{{ formatDate(tx.txn_date) }}</p>
                  </div>
                </div>
                <span
                  class="ml-3 text-sm font-semibold whitespace-nowrap"
                  :class="tx.amount >= 0 ? 'text-green-600' : 'text-red-600'"
                >
                  {{ tx.amount >= 0 ? '+' : '' }}{{ formatMinor(tx.amount) }}
                </span>
              </li>
            </ul>
            <p v-else class="text-sm text-gray-400">{{ $t('banking.no_transactions') }}</p>
          </div>

          <div class="flex flex-wrap items-center justify-between gap-2 px-6 py-3 bg-gray-50">
            <router-link
              :to="`/admin/banking/transactions?bank_account_id=${acc.id}`"
              class="text-sm font-medium text-primary-500 hover:text-primary-600"
            >
              {{ $t('banking.view_all_transactions') }}
            </router-link>

            <div class="flex items-center space-x-3 text-gray-500">
              <button type="button" class="hover:text-primary-500" :title="$t('banking.import_statement')" @click="openImport(acc)">
                <BaseIcon name="UploadIcon" class="w-5 h-5" />
              </button>
              <button type="button" class="hover:text-primary-500" :title="$t('banking.reconcile')" @click="openReconcile(acc)">
                <BaseIcon name="ScaleIcon" class="w-5 h-5" />
              </button>
              <button
                v-if="acc.provider === 'plaid'"
                type="button"
                class="hover:text-primary-500"
                :title="$t('banking.sync')"
                @click="sync(acc)"
              >
                <BaseIcon name="RefreshIcon" class="w-5 h-5" />
              </button>
              <button type="button" class="hover:text-primary-500" :title="$t('general.edit')" @click="openEdit(acc)">
                <BaseIcon name="PencilIcon" class="w-5 h-5" />
              </button>
              <button type="button" class="hover:text-red-600" :title="$t('general.delete')" @click="remove(acc)">
                <BaseIcon name="TrashIcon" class="w-5 h-5" />
              </button>
            </div>
          </div>
        </div>
      </div>
    </AccountingGate>

    <BankAccountModal
      :show="modals.account"
      :account="current"
      :plaid-configured="summary.plaid_configured"
      @close="modals.account = false"
      @saved="load"
    />
    <ImportStatementModal :show="modals.import" :account="current" @close="modals.import = false" @imported="load" />
    <ReconcileModal :show="modals.reconcile" :account="current" @close="modals.reconcile = false" @changed="load" />
  </BasePage>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useBankingStore } from '@/scripts/admin/stores/accounting/banking'
import { useDialogStore } from '@/scripts/stores/dialog'
import { formatDate, formatMinor, notifyError, notifySuccess, useGate } from '@/scripts/helpers/accounting'
import AccountingGate from './components/AccountingGate.vue'
import BankAccountModal from './components/BankAccountModal.vue'
import ImportStatementModal from './components/ImportStatementModal.vue'
import ReconcileModal from './components/ReconcileModal.vue'

const { t } = useI18n()
const store = useBankingStore()
const dialogStore = useDialogStore()
const { gate, run } = useGate()

const loading = ref(true)
const current = ref(null)
const modals = reactive({ account: false, import: false, reconcile: false })
const summary = computed(() => store.summary)

async function load() {
  loading.value = true
  await run(() => store.fetchSummary())
  loading.value = false
}

function openCreate() {
  current.value = null
  modals.account = true
}

function openEdit(acc) {
  current.value = acc
  modals.account = true
}

function openImport(acc) {
  current.value = acc
  modals.import = true
}

function openReconcile(acc) {
  current.value = acc
  modals.reconcile = true
}

async function sync(acc) {
  try {
    await store.plaidSync(acc.id)
    notifySuccess(t('banking.synced'))
    load()
  } catch (err) {
    notifyError(err)
  }
}

function remove(acc) {
  dialogStore
    .openDialog({
      title: t('general.are_you_sure'),
      message: t('banking.confirm_delete_account', { name: acc.name }),
      yesLabel: t('general.ok'),
      noLabel: t('general.cancel'),
      variant: 'danger',
      hideNoButton: false,
      size: 'lg',
    })
    .then(async (confirmed) => {
      if (!confirmed) return

      try {
        await store.deleteBankAccount(acc.id)
        notifySuccess(t('banking.account_deleted'))
        load()
      } catch (err) {
        notifyError(err)
      }
    })
}

onMounted(load)
</script>
