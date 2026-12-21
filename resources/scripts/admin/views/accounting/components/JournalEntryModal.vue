<template>
  <BaseModal :show="show" @close="$emit('close')">
    <template #header>
      <div class="flex justify-between w-full">
        {{ $t('accounting.journal_entry') }} {{ entry ? entry.number : '' }}
        <BaseIcon name="XIcon" class="w-6 h-6 text-gray-500 cursor-pointer" @click="$emit('close')" />
      </div>
    </template>

    <div v-if="loading || !entry" class="p-10 text-center">
      <BaseSpinner class="inline w-6 h-6 text-primary-500" />
    </div>

    <div v-else class="p-6">
      <dl class="grid grid-cols-2 gap-4 text-sm sm:grid-cols-4">
        <div>
          <dt class="text-gray-500">{{ $t('accounting.entry_date') }}</dt>
          <dd class="font-medium text-gray-900">{{ formatDate(entry.entry_date) }}</dd>
        </div>
        <div>
          <dt class="text-gray-500">{{ $t('accounting.source') }}</dt>
          <dd class="font-medium text-gray-900">
            <SourceCell :type="entry.source_type" :id="entry.source_id" />
          </dd>
        </div>
        <div>
          <dt class="text-gray-500">{{ $t('accounting.status') }}</dt>
          <dd>
            <BaseBadge
              :bg-color="STATUS_STYLES[entry.status].bg"
              :color="STATUS_STYLES[entry.status].color"
              class="!normal-case !text-xs rounded"
            >
              {{ $t(`accounting.statuses.${entry.status}`) }}
            </BaseBadge>
          </dd>
        </div>
        <div>
          <dt class="text-gray-500">{{ $t('accounting.totals') }}</dt>
          <dd class="font-medium text-gray-900">{{ formatMinor(entry.total_debit) }}</dd>
        </div>
      </dl>

      <p v-if="entry.memo" class="mt-4 text-sm text-gray-600">{{ entry.memo }}</p>

      <AccTable class="mt-4" :columns="columns" :rows="entry.lines" row-key="id">
        <template #cell-account="{ row }">
          <span class="font-mono text-gray-500">{{ row.account && row.account.code }}</span>
          {{ row.account && row.account.name }}
          <span v-if="row.memo" class="block text-xs text-gray-400">{{ row.memo }}</span>
        </template>
        <template #cell-debit="{ row }">{{ row.debit ? formatMinor(row.debit) : '' }}</template>
        <template #cell-credit="{ row }">{{ row.credit ? formatMinor(row.credit) : '' }}</template>
      </AccTable>

      <div v-if="canAdjust" class="flex flex-wrap items-end justify-end gap-3 mt-6">
        <div class="w-44">
          <BaseInputGroup :label="$t('accounting.reverse_date')">
            <BaseDatePicker v-model="reverseDate" />
          </BaseInputGroup>
        </div>
        <BaseButton variant="primary-outline" :loading="busy" @click="reverse">
          {{ $t('accounting.reverse_entry') }}
        </BaseButton>
        <BaseButton variant="danger" :loading="busy" @click="voidEntry">
          {{ $t('accounting.void_entry') }}
        </BaseButton>
      </div>
      <p v-else-if="entry.status === 'posted'" class="mt-6 text-xs text-gray-500">
        {{ $t('accounting.managed_by_source') }}
      </p>
    </div>
  </BaseModal>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAccountingStore } from '@/scripts/admin/stores/accounting/accounting'
import { useDialogStore } from '@/scripts/stores/dialog'
import {
  STATUS_STYLES,
  formatDate,
  formatMinor,
  notifyError,
  notifySuccess,
  todayISO,
} from '@/scripts/helpers/accounting'
import AccTable from './AccTable.vue'
import SourceCell from './SourceCell.vue'

const MANUAL = [null, 'manual', 'opening_balance', 'bank_transaction']

const props = defineProps({
  show: { type: Boolean, default: false },
  entryId: { type: [Number, String], default: null },
})

const emit = defineEmits(['close', 'changed'])
const { t } = useI18n()
const store = useAccountingStore()
const dialogStore = useDialogStore()

const entry = ref(null)
const loading = ref(false)
const busy = ref(false)
const reverseDate = ref(todayISO())

const columns = computed(() => [
  { key: 'account', label: t('accounting.account') },
  { key: 'debit', label: t('accounting.debit'), align: 'right' },
  { key: 'credit', label: t('accounting.credit'), align: 'right' },
])

const canAdjust = computed(
  () => entry.value && entry.value.status === 'posted' && MANUAL.includes(entry.value.source_type)
)

watch(
  () => [props.show, props.entryId],
  async ([open, id]) => {
    if (!open || !id) return

    entry.value = null
    loading.value = true
    reverseDate.value = todayISO()

    try {
      entry.value = (await store.fetchEntry(id)).data.data
    } catch (err) {
      notifyError(err)
      emit('close')
    } finally {
      loading.value = false
    }
  },
  { immediate: true }
)

function confirm(message) {
  return dialogStore.openDialog({
    title: t('general.are_you_sure'),
    message,
    yesLabel: t('general.ok'),
    noLabel: t('general.cancel'),
    variant: 'danger',
    hideNoButton: false,
    size: 'lg',
  })
}

async function act(call, success) {
  busy.value = true

  try {
    await call()
    notifySuccess(success)
    emit('changed')
    emit('close')
  } catch (err) {
    notifyError(err)
  } finally {
    busy.value = false
  }
}

async function voidEntry() {
  if (await confirm(t('accounting.confirm_void'))) {
    act(() => store.voidEntry(entry.value.id), t('accounting.entry_voided'))
  }
}

async function reverse() {
  if (await confirm(t('accounting.confirm_reverse', { date: formatDate(reverseDate.value) }))) {
    act(() => store.reverseEntry(entry.value.id, reverseDate.value), t('accounting.entry_reversed'))
  }
}
</script>
