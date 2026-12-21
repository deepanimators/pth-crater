<template>
  <BasePage>
    <BasePageHeader :title="$t('accounting.new_journal_entry')">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem :title="$t('general.home')" to="/admin/dashboard" />
        <BaseBreadcrumbItem :title="$t('accounting.journal_entries')" to="/admin/accounting/journal-entries" />
        <BaseBreadcrumbItem :title="$t('accounting.new_journal_entry')" to="#" active />
      </BaseBreadcrumb>
    </BasePageHeader>

    <AccountingGate :gate="gate">
      <form class="mt-6" @submit.prevent="submit">
        <div class="p-6 bg-white border border-gray-200 rounded-lg shadow">
          <div class="grid gap-4 sm:grid-cols-3">
            <BaseInputGroup :label="$t('accounting.entry_date')" required>
              <BaseDatePicker v-model="form.entry_date" />
            </BaseInputGroup>
            <BaseInputGroup :label="$t('accounting.memo')" class="sm:col-span-2">
              <BaseInput v-model="form.memo" type="text" maxlength="2000" />
            </BaseInputGroup>
          </div>

          <div class="mt-6 space-y-3">
            <div class="hidden text-xs font-medium tracking-wider text-gray-500 uppercase md:grid md:grid-cols-12 md:gap-3">
              <span class="md:col-span-5">{{ $t('accounting.account') }}</span>
              <span class="md:col-span-3">{{ $t('accounting.memo') }}</span>
              <span class="md:col-span-2 text-right">{{ $t('accounting.debit') }}</span>
              <span class="md:col-span-2 text-right">{{ $t('accounting.credit') }}</span>
            </div>

            <div
              v-for="(line, index) in lines"
              :key="line.key"
              class="grid gap-3 p-3 border border-gray-200 rounded-md md:grid-cols-12 md:border-0 md:p-0"
            >
              <div class="md:col-span-5">
                <AccountSelect v-model="line.account_id" :invalid="submitted && !line.account_id" />
              </div>
              <div class="md:col-span-3">
                <BaseInput v-model="line.memo" type="text" :placeholder="$t('accounting.memo')" />
              </div>
              <div class="md:col-span-2">
                <BaseInput
                  v-model="line.debit"
                  type="number"
                  step="0.01"
                  min="0"
                  :placeholder="$t('accounting.debit')"
                  class="text-right"
                  @input="line.credit = line.debit ? '' : line.credit"
                />
              </div>
              <div class="flex items-center md:col-span-2">
                <BaseInput
                  v-model="line.credit"
                  type="number"
                  step="0.01"
                  min="0"
                  :placeholder="$t('accounting.credit')"
                  class="flex-1 text-right"
                  @input="line.debit = line.credit ? '' : line.debit"
                />
                <button
                  v-if="lines.length > 2"
                  type="button"
                  class="ml-2 text-gray-400 hover:text-red-600"
                  :title="$t('accounting.remove_line')"
                  @click="lines.splice(index, 1)"
                >
                  <BaseIcon name="TrashIcon" class="w-5 h-5" />
                </button>
              </div>
            </div>
          </div>

          <BaseButton type="button" variant="primary-outline" size="sm" class="mt-4" @click="addLine">
            <template #left="slotProps">
              <BaseIcon name="PlusIcon" :class="slotProps.class" />
            </template>
            {{ $t('accounting.add_line') }}
          </BaseButton>

          <div class="flex flex-col items-end mt-6 space-y-1 text-sm">
            <div class="flex justify-between w-full sm:w-72">
              <span class="text-gray-500">{{ $t('accounting.total_debit') }}</span>
              <span class="font-medium">{{ formatMinor(totalDebit) }}</span>
            </div>
            <div class="flex justify-between w-full sm:w-72">
              <span class="text-gray-500">{{ $t('accounting.total_credit') }}</span>
              <span class="font-medium">{{ formatMinor(totalCredit) }}</span>
            </div>
            <div
              class="flex justify-between w-full pt-1 border-t border-gray-200 sm:w-72"
              :class="balanced ? 'text-green-700' : 'text-red-600'"
            >
              <span>{{ $t('accounting.difference') }}</span>
              <span class="font-semibold">{{ formatMinor(totalDebit - totalCredit) }}</span>
            </div>
          </div>

          <p v-if="submitted && message" class="mt-4 text-sm text-red-600">{{ message }}</p>
        </div>

        <div class="flex justify-end mt-6 space-x-3">
          <BaseButton type="button" variant="primary-outline" @click="$router.push('/admin/accounting/journal-entries')">
            {{ $t('general.cancel') }}
          </BaseButton>
          <BaseButton type="submit" variant="primary" :loading="saving" :disabled="saving">
            <template #left="slotProps">
              <BaseIcon v-if="!saving" name="SaveIcon" :class="slotProps.class" />
            </template>
            {{ $t('general.save') }}
          </BaseButton>
        </div>
      </form>
    </AccountingGate>
  </BasePage>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAccountingStore } from '@/scripts/admin/stores/accounting/accounting'
import { formatMinor, notifySuccess, toMinor, todayISO, useGate } from '@/scripts/helpers/accounting'
import AccountingGate from './components/AccountingGate.vue'
import AccountSelect from './components/AccountSelect.vue'

const { t } = useI18n()
const router = useRouter()
const store = useAccountingStore()
const { gate, run } = useGate()

onMounted(() => run(() => store.ensureAccounts()))

let keySeq = 0
const blank = () => ({ key: ++keySeq, account_id: null, memo: '', debit: '', credit: '' })

const form = reactive({ entry_date: todayISO(), memo: '' })
const lines = ref([blank(), blank()])
const saving = ref(false)
const submitted = ref(false)

const totalDebit = computed(() => lines.value.reduce((s, l) => s + toMinor(l.debit), 0))
const totalCredit = computed(() => lines.value.reduce((s, l) => s + toMinor(l.credit), 0))
const balanced = computed(() => totalDebit.value > 0 && totalDebit.value === totalCredit.value)

const used = computed(() => lines.value.filter((l) => l.account_id || toMinor(l.debit) || toMinor(l.credit)))

const message = computed(() => {
  if (used.value.length < 2) return t('accounting.min_two_lines')
  if (used.value.some((l) => !l.account_id)) return t('accounting.select_account')
  if (used.value.some((l) => !toMinor(l.debit) && !toMinor(l.credit))) return t('accounting.line_needs_amount')
  if (!balanced.value) return t('accounting.entry_unbalanced')

  return ''
})

function addLine() {
  lines.value.push(blank())
}

async function submit() {
  submitted.value = true

  if (message.value) return

  saving.value = true

  const done = await run(async () => {
    await store.createEntry({
      entry_date: form.entry_date,
      memo: form.memo || null,
      lines: used.value.map((l) => ({
        account_id: l.account_id,
        memo: l.memo || null,
        debit: toMinor(l.debit),
        credit: toMinor(l.credit),
      })),
    })

    return true
  })

  saving.value = false

  if (done) {
    notifySuccess(t('accounting.entry_saved'))
    router.push('/admin/accounting/journal-entries')
  }
}
</script>
