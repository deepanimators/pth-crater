<template>
  <BasePage>
    <BasePageHeader :title="$t('accounting.notes.customer_credits')">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem :title="$t('general.home')" to="/admin/dashboard" />
        <BaseBreadcrumbItem :title="$t('accounting.notes.customer_credits')" to="#" active />
      </BaseBreadcrumb>
    </BasePageHeader>

    <ModuleLockedState v-if="lock" :lock="lock" class="mt-6" />
    <template v-else>
      <p class="mt-3 text-sm text-gray-600">{{ $t('accounting.notes.credits_help') }}</p>

      <div v-if="recon" class="grid gap-4 mt-4 md:grid-cols-4">
        <div class="p-4 bg-white rounded-md shadow"><div class="text-xs text-gray-500 uppercase">{{ $t('accounting.notes.ledger_ar') }}</div><BaseFormatMoney :amount="recon.ledger_ar" :currency="currency" /></div>
        <div class="p-4 bg-white rounded-md shadow"><div class="text-xs text-gray-500 uppercase">{{ $t('accounting.notes.subledger_ar') }}</div><BaseFormatMoney :amount="recon.subledger_ar" :currency="currency" /></div>
        <div class="p-4 bg-white rounded-md shadow"><div class="text-xs text-gray-500 uppercase">{{ $t('accounting.difference') }}</div><span :class="recon.difference ? 'text-red-600' : 'text-green-700'"><BaseFormatMoney :amount="recon.difference" :currency="currency" /></span></div>
        <div class="p-4 bg-white rounded-md shadow"><div class="text-xs text-gray-500 uppercase">{{ $t('accounting.notes.unapplied_total') }}</div><BaseFormatMoney :amount="Number(recon.unapplied_credit_notes) + Number(recon.unapplied_advances)" :currency="currency" /></div>
      </div>

      <div class="mt-5 overflow-x-auto bg-white rounded-md shadow">
        <table class="min-w-full text-sm">
          <thead class="text-left text-gray-500 bg-gray-50">
            <tr>
              <th class="px-4 py-2">{{ $t('customers.customer') }}</th>
              <th class="px-4 py-2">{{ $t('accounting.notes.document') }}</th>
              <th class="px-4 py-2">{{ $t('accounting.notes.date') }}</th>
              <th class="px-4 py-2 text-right">{{ $t('accounting.notes.balance') }}</th>
              <th class="px-4 py-2" />
            </tr>
          </thead>
          <tbody>
            <tr v-if="!rows.length"><td colspan="5" class="px-4 py-6 text-center text-gray-500">{{ $t('accounting.notes.no_credits') }}</td></tr>
            <tr v-for="r in rows" :key="r.key" class="border-t">
              <td class="px-4 py-2">{{ r.customer_name }}</td>
              <td class="px-4 py-2">{{ $t(`accounting.notes.type_${r.kind}`) }} {{ r.number }}</td>
              <td class="px-4 py-2">{{ String(r.date).slice(0, 10) }}</td>
              <td class="px-4 py-2 text-right"><BaseFormatMoney :amount="Number(r.balance)" :currency="currency" /></td>
              <td class="px-4 py-2 text-right whitespace-nowrap">
                <a class="mr-4 cursor-pointer text-primary-500" @click="open(r, 'APPLY')">{{ $t('accounting.notes.settle_apply') }}</a>
                <a class="cursor-pointer text-primary-500" @click="open(r, 'REFUND')">{{ $t('accounting.notes.settle_refund') }}</a>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <SettleModal
        :show="modal.show"
        :kind="modal.kind"
        :source-type="modal.row ? modal.row.sourceType : 'payment'"
        :source-id="modal.row ? modal.row.sourceId : null"
        :customer-id="modal.row ? modal.row.customer_id : null"
        :balance="modal.row ? Number(modal.row.balance) : 0"
        :label="modal.row ? modal.row.number : ''"
        :currency="currency"
        @close="modal.show = false"
        @saved="load"
      />
    </template>
  </BasePage>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useSalesNoteStore } from '@/scripts/admin/stores/sales-notes'
import { useCompanyStore } from '@/scripts/admin/stores/company'
import { handleError } from '@/scripts/helpers/error-handling'
import { getModuleLock } from '@/scripts/helpers/module-locked'
import ModuleLockedState from '@/scripts/components/ModuleLockedState.vue'
import SettleModal from './components/SettleModal.vue'

const store = useSalesNoteStore()
const companyStore = useCompanyStore()
const lock = ref(null)
const credits = ref(null)
const recon = ref(null)
const modal = reactive({ show: false, kind: 'APPLY', row: null })
const currency = computed(() => companyStore.selectedCompanyCurrency)

const rows = computed(() => {
  if (!credits.value) return []
  const notes = credits.value.credit_notes.map((n) => ({ ...n, key: 'n' + n.id, kind: 'credit_note', sourceType: 'credit_note', sourceId: n.id, number: n.note_number, date: n.note_date }))
  const adv = credits.value.advances.map((a) => ({ ...a, key: 'a' + a.payment_id, kind: 'advance', sourceType: 'payment', sourceId: a.payment_id, number: a.payment_number, date: a.payment_date }))
  return notes.concat(adv)
})

onMounted(load)

async function load() {
  try {
    credits.value = (await store.openCredits()).data.data
    recon.value = (await store.reconciliation()).data.data
  } catch (err) {
    lock.value = getModuleLock(err)
    if (!lock.value) handleError(err)
  }
}

function open(row, kind) {
  modal.row = row
  modal.kind = kind
  modal.show = true
}
</script>
