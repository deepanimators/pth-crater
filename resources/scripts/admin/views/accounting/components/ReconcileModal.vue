<template>
  <BaseModal :show="show" @close="$emit('close')">
    <template #header>
      <div class="flex justify-between w-full">
        {{ $t('banking.reconcile') }}{{ account ? ` — ${account.name}` : '' }}
        <BaseIcon name="XIcon" class="w-6 h-6 text-gray-500 cursor-pointer" @click="$emit('close')" />
      </div>
    </template>

    <div v-if="!report" class="p-10 text-center">
      <BaseSpinner class="inline w-6 h-6 text-primary-500" />
    </div>

    <div v-else class="p-6">
      <div
        class="px-4 py-3 mb-4 text-sm font-medium rounded-md"
        :class="report.is_reconciled ? 'bg-green-50 text-green-800' : 'bg-yellow-50 text-yellow-800'"
      >
        {{ report.is_reconciled ? $t('banking.reconciled') : $t('banking.not_reconciled') }}
      </div>

      <dl class="grid gap-4 text-sm sm:grid-cols-3">
        <div>
          <dt class="text-gray-500">{{ $t('banking.ledger_balance') }}</dt>
          <dd class="text-lg font-semibold text-gray-900">{{ formatMinor(report.ledger_balance) }}</dd>
        </div>
        <div>
          <dt class="text-gray-500">
            {{ $t('banking.statement_balance') }}
            <span class="text-xs text-gray-400">({{ $t(`banking.balance_source.${report.statement_balance_source}`) }})</span>
          </dt>
          <dd class="text-lg font-semibold text-gray-900">
            {{ report.statement_balance === null ? '-' : formatMinor(report.statement_balance) }}
          </dd>
        </div>
        <div>
          <dt class="text-gray-500">{{ $t('banking.difference') }}</dt>
          <dd class="text-lg font-semibold" :class="report.difference ? 'text-red-600' : 'text-green-700'">
            {{ report.difference === null ? '-' : formatMinor(report.difference) }}
          </dd>
        </div>
      </dl>

      <div class="grid grid-cols-2 gap-3 mt-6 sm:grid-cols-4">
        <div v-for="s in counts" :key="s" class="p-3 text-center bg-gray-50 rounded">
          <div class="text-xl font-semibold text-gray-900">{{ report.transactions[s] }}</div>
          <div class="text-xs text-gray-500">{{ $t(`banking.status.${s}`) }}</div>
        </div>
      </div>

      <p v-if="report.transactions.uncategorized" class="mt-4 text-sm text-gray-600">
        {{ $t('banking.unreconciled_amount', { amount: formatMinor(report.unreconciled_amount) }) }}
        <router-link :to="`/admin/banking/transactions?bank_account_id=${account.id}&status=uncategorized`" class="font-medium text-primary-500" @click="$emit('close')">
          {{ $t('banking.review_uncategorized') }}
        </router-link>
      </p>

      <form class="pt-4 mt-6 border-t border-gray-200" @submit.prevent="saveClosing">
        <p class="mb-3 text-sm text-gray-500">{{ $t('banking.closing_help') }}</p>
        <div class="grid gap-3 sm:grid-cols-3">
          <BaseInputGroup :label="$t('banking.closing_balance')">
            <BaseInput v-model="closing.balance" type="number" step="0.01" />
          </BaseInputGroup>
          <BaseInputGroup :label="$t('banking.closing_date')">
            <BaseDatePicker v-model="closing.date" />
          </BaseInputGroup>
          <div class="flex items-end">
            <BaseButton type="submit" variant="primary" :loading="saving" :disabled="saving || closing.balance === ''">
              {{ $t('general.save') }}
            </BaseButton>
          </div>
        </div>
      </form>
    </div>
  </BaseModal>
</template>

<script setup>
import { reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useBankingStore } from '@/scripts/admin/stores/accounting/banking'
import { formatMinor, notifyError, notifySuccess, todayISO } from '@/scripts/helpers/accounting'

const props = defineProps({
  show: { type: Boolean, default: false },
  account: { type: Object, default: null },
})

const emit = defineEmits(['close', 'changed'])
const { t } = useI18n()
const store = useBankingStore()

const report = ref(null)
const saving = ref(false)
const closing = reactive({ balance: '', date: todayISO() })
const counts = ['uncategorized', 'categorized', 'matched', 'ignored']

async function load() {
  try {
    report.value = (await store.fetchReconciliation(props.account.id)).data
  } catch (err) {
    notifyError(err)
    emit('close')
  }
}

watch(
  () => [props.show, props.account && props.account.id],
  ([open]) => {
    if (!open || !props.account) return

    report.value = null
    closing.balance = ''
    closing.date = todayISO()
    load()
  },
  { immediate: true }
)

async function saveClosing() {
  saving.value = true

  try {
    await store.updateBankAccount(props.account.id, {
      statement_closing_balance: closing.balance,
      statement_closing_date: closing.date,
    })
    notifySuccess(t('banking.account_saved'))
    emit('changed')
    await load()
  } catch (err) {
    notifyError(err)
  } finally {
    saving.value = false
  }
}
</script>
