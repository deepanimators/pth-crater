<template>
  <BasePage>
    <BasePageHeader :title="note ? note.note_number : ''">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem :title="$t('general.home')" to="/admin/dashboard" />
        <BaseBreadcrumbItem :title="$t(`accounting.notes.${kindKey}s`)" :to="`/admin/accounting/${kindKey}-notes`" />
        <BaseBreadcrumbItem :title="note ? note.note_number : ''" to="#" active />
      </BaseBreadcrumb>
      <template v-if="note" #actions>
        <BaseButton variant="primary-outline" class="mr-3" @click="openPdf">{{ $t('accounting.notes.pdf') }}</BaseButton>
        <BaseButton v-if="isCredit && note.balance > 0" variant="primary" class="mr-3" @click="settle('APPLY')">{{ $t('accounting.notes.settle_apply') }}</BaseButton>
        <BaseButton v-if="isCredit && note.balance > 0" variant="primary-outline" class="mr-3" @click="settle('REFUND')">{{ $t('accounting.notes.settle_refund') }}</BaseButton>
        <BaseButton v-if="!isCredit && note.balance > 0" variant="primary" class="mr-3" @click="settle('RECEIPT')">{{ $t('accounting.notes.settle_receipt') }}</BaseButton>
        <router-link v-if="!note.settlements || !note.settlements.length" :to="`/admin/accounting/sales-notes/${note.id}/edit`">
          <BaseButton variant="primary-outline">{{ $t('general.edit') }}</BaseButton>
        </router-link>
      </template>
    </BasePageHeader>

    <div v-if="note" class="grid gap-4 mt-5 md:grid-cols-3">
      <div class="p-4 bg-white rounded-md shadow md:col-span-2">
        <div class="text-xs text-gray-500 uppercase">{{ $t('customers.customer') }}</div>
        <div class="text-lg font-semibold">{{ note.customer ? note.customer.name : '-' }}</div>
        <dl class="grid gap-3 mt-4 text-sm md:grid-cols-3">
          <div><dt class="text-gray-500">{{ $t('accounting.notes.date') }}</dt><dd class="font-medium">{{ note.formatted_note_date }}</dd></div>
          <div><dt class="text-gray-500">{{ $t('accounting.notes.invoice') }}</dt><dd class="font-medium">{{ note.original_invoice_number || '-' }}</dd></div>
          <div><dt class="text-gray-500">{{ $t('accounting.notes.reason') }}</dt><dd class="font-medium">{{ $t(`accounting.notes.reasons.${note.reason_code}`) }}</dd></div>
          <div><dt class="text-gray-500">{{ $t('accounting.notes.recipient_gstin') }}</dt><dd class="font-medium">{{ note.recipient_gstin || '-' }}</dd></div>
          <div><dt class="text-gray-500">{{ $t('accounting.notes.place_of_supply') }}</dt><dd class="font-medium">{{ note.place_of_supply || '-' }}</dd></div>
          <div><dt class="text-gray-500">{{ $t('accounting.notes.status_label') }}</dt><dd class="font-medium">{{ $t(`accounting.notes.status.${note.status}`) }}</dd></div>
        </dl>
      </div>
      <div class="p-4 bg-white rounded-md shadow">
        <div class="flex justify-between text-sm"><span class="text-gray-500">{{ $t('general.subtotal') }}</span><BaseFormatMoney :amount="note.sub_total" :currency="note.currency" /></div>
        <div v-if="note.cgst_amount" class="flex justify-between mt-2 text-sm"><span class="text-gray-500">CGST</span><BaseFormatMoney :amount="note.cgst_amount" :currency="note.currency" /></div>
        <div v-if="note.sgst_amount" class="flex justify-between mt-2 text-sm"><span class="text-gray-500">SGST</span><BaseFormatMoney :amount="note.sgst_amount" :currency="note.currency" /></div>
        <div v-if="note.igst_amount" class="flex justify-between mt-2 text-sm"><span class="text-gray-500">IGST</span><BaseFormatMoney :amount="note.igst_amount" :currency="note.currency" /></div>
        <div v-if="note.other_tax_amount || note.cess_amount" class="flex justify-between mt-2 text-sm"><span class="text-gray-500">{{ $t('items.taxes') }}</span><BaseFormatMoney :amount="Number(note.other_tax_amount) + Number(note.cess_amount)" :currency="note.currency" /></div>
        <div class="flex justify-between pt-3 mt-3 font-semibold border-t"><span>{{ $t('invoices.total') }}</span><BaseFormatMoney :amount="note.total" :currency="note.currency" /></div>
        <div class="flex justify-between mt-2 text-sm"><span class="text-gray-500">{{ $t('accounting.notes.balance') }}</span><span class="font-semibold"><BaseFormatMoney :amount="note.balance" :currency="note.currency" /></span></div>
      </div>
    </div>

    <div v-if="note" class="mt-4 overflow-x-auto bg-white rounded-md shadow">
      <table class="min-w-full text-sm">
        <thead class="text-left text-gray-500 bg-gray-50">
          <tr>
            <th class="px-4 py-2">{{ $t('items.name') }}</th>
            <th class="px-4 py-2">{{ $t('accounting.notes.hsn_sac') }}</th>
            <th class="px-4 py-2 text-right">{{ $t('purchases.quantity') }}</th>
            <th class="px-4 py-2 text-right">{{ $t('items.price') }}</th>
            <th class="px-4 py-2 text-right">{{ $t('invoices.amount') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="item in note.items" :key="item.id" class="border-t">
            <td class="px-4 py-2">{{ item.name }}</td>
            <td class="px-4 py-2">{{ item.hsn_sac || '-' }}</td>
            <td class="px-4 py-2 text-right">{{ Number(item.quantity) }}</td>
            <td class="px-4 py-2 text-right"><BaseFormatMoney :amount="item.price" :currency="note.currency" /></td>
            <td class="px-4 py-2 text-right"><BaseFormatMoney :amount="item.total" :currency="note.currency" /></td>
          </tr>
        </tbody>
      </table>
    </div>

    <div v-if="note && note.settlements && note.settlements.length" class="mt-4 overflow-x-auto bg-white rounded-md shadow">
      <h3 class="px-4 pt-4 text-base font-medium text-gray-900">{{ $t('accounting.notes.settlements') }}</h3>
      <table class="min-w-full mt-2 text-sm">
        <tbody>
          <tr v-for="s in note.settlements" :key="s.id" class="border-t">
            <td class="px-4 py-2">{{ $t(`accounting.notes.settle_${s.kind.toLowerCase()}`) }}</td>
            <td class="px-4 py-2">{{ String(s.settle_date).slice(0, 10) }}</td>
            <td class="px-4 py-2">{{ s.invoice ? s.invoice.invoice_number : (s.reference || '') }}</td>
            <td class="px-4 py-2 text-right"><BaseFormatMoney :amount="s.amount" :currency="note.currency" /></td>
            <td class="px-4 py-2 text-right"><a class="cursor-pointer text-primary-500" @click="undo(s)">{{ $t('accounting.notes.undo') }}</a></td>
          </tr>
        </tbody>
      </table>
    </div>

    <SettleModal
      v-if="note"
      :show="modal.show"
      :kind="modal.kind"
      :source-type="isCredit ? 'credit_note' : 'debit_note'"
      :source-id="note.id"
      :customer-id="note.customer_id"
      :balance="Number(note.balance)"
      :label="note.note_number"
      :currency="note.currency"
      @close="modal.show = false"
      @saved="load"
    />
  </BasePage>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import axios from 'axios'
import { useSalesNoteStore } from '@/scripts/admin/stores/sales-notes'
import { useDialogStore } from '@/scripts/stores/dialog'
import SettleModal from './../components/SettleModal.vue'

const { t } = useI18n()
const route = useRoute()
const store = useSalesNoteStore()
const dialogStore = useDialogStore()
const note = ref(null)
const modal = reactive({ show: false, kind: 'APPLY' })

const isCredit = computed(() => note.value && note.value.note_type === 'CREDIT')
const kindKey = computed(() => (isCredit.value === false ? 'debit' : 'credit'))

onMounted(load)

async function load() {
  const { data } = await store.show(route.params.id)
  note.value = data.data
}

function settle(kind) {
  modal.kind = kind
  modal.show = true
}

async function openPdf() {
  // the endpoint needs the auth + company headers, so fetch it as a blob instead of a plain link
  const res = await axios.get(`/api/v1/accounting/sales-notes/${note.value.id}/pdf`, { responseType: 'blob' })
  window.open(URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' })), '_blank')
}

function undo(s) {
  dialogStore
    .openDialog({ title: t('general.are_you_sure'), message: t('accounting.notes.confirm_undo'), yesLabel: t('general.ok'), noLabel: t('general.cancel'), variant: 'danger', size: 'lg', hideNoButton: false })
    .then(async (res) => {
      if (!res) return
      try {
        await store.undoSettlement(s.id)
        await load()
      } catch (e) { /* toast shown */ }
    })
}
</script>
