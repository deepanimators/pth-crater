<template>
  <BasePage>
    <BasePageHeader :title="bill ? bill.bill_number : ''">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem :title="$t('general.home')" to="/admin/dashboard" />
        <BaseBreadcrumbItem :title="$t('navigation.bill_pay')" to="/admin/purchases/bills" />
        <BaseBreadcrumbItem :title="bill ? bill.bill_number : ''" to="#" active />
      </BaseBreadcrumb>
      <template v-if="bill" #actions>
        <BaseButton v-if="bill.status === 'DRAFT'" variant="primary" class="mr-3" @click="receive">
          {{ $t('purchases.mark_received') }}
        </BaseButton>
        <router-link v-if="bill.status !== 'DRAFT' && bill.due_amount > 0" :to="`/admin/purchases/payments/create?bill_id=${bill.id}`">
          <BaseButton variant="primary" class="mr-3">{{ $t('purchases.record_payment') }}</BaseButton>
        </router-link>
        <router-link :to="`/admin/purchases/bills/${bill.id}/edit`">
          <BaseButton variant="primary-outline" class="mr-3">{{ $t('general.edit') }}</BaseButton>
        </router-link>
        <BaseButton variant="primary-outline" @click="cloneBill">{{ $t('invoices.clone_invoice') }}</BaseButton>
      </template>
    </BasePageHeader>

    <div v-if="bill" class="grid gap-4 mt-5 md:grid-cols-3">
      <div class="p-4 bg-white rounded-md shadow md:col-span-2">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div>
            <div class="text-xs text-gray-500 uppercase">{{ $t('purchases.vendor') }}</div>
            <router-link v-if="bill.vendor" :to="`/admin/purchases/vendors/${bill.vendor.id}/view`" class="text-lg font-semibold text-primary-500">
              {{ bill.vendor.name }}
            </router-link>
          </div>
          <PurchaseStatusBadge :status="bill.status" :paid-status="bill.paid_status" :overdue="bill.overdue" />
        </div>
        <dl class="grid gap-3 mt-4 text-sm md:grid-cols-3">
          <div><dt class="text-gray-500">{{ $t('purchases.bill_date') }}</dt><dd class="font-medium">{{ bill.formatted_bill_date }}</dd></div>
          <div><dt class="text-gray-500">{{ $t('invoices.due_date') }}</dt><dd class="font-medium">{{ bill.formatted_due_date || '-' }}</dd></div>
          <div><dt class="text-gray-500">{{ $t('purchases.vendor_bill_number') }}</dt><dd class="font-medium">{{ bill.vendor_bill_number || '-' }}</dd></div>
        </dl>
      </div>
      <div class="p-4 bg-white rounded-md shadow">
        <div class="flex justify-between text-sm"><span class="text-gray-500">{{ $t('general.subtotal') }}</span><BaseFormatMoney :amount="bill.sub_total" :currency="bill.currency" /></div>
        <div v-if="bill.discount_val" class="flex justify-between mt-2 text-sm"><span class="text-gray-500">{{ $t('general.discount') }}</span><span>- <BaseFormatMoney :amount="bill.discount_val" :currency="bill.currency" /></span></div>
        <div v-for="tx in billTaxes" :key="tx.key" class="flex justify-between mt-2 text-sm">
          <span class="text-gray-500">{{ tx.name }} ({{ Number(tx.percent) }}%)</span><BaseFormatMoney :amount="tx.amount" :currency="bill.currency" />
        </div>
        <div class="flex justify-between pt-3 mt-3 font-semibold border-t"><span>{{ $t('invoices.total') }}</span><BaseFormatMoney :amount="bill.total" :currency="bill.currency" /></div>
        <div class="flex justify-between mt-2 text-sm"><span class="text-gray-500">{{ $t('invoices.amount_due') }}</span><span class="font-semibold text-red-600"><BaseFormatMoney :amount="bill.due_amount" :currency="bill.currency" /></span></div>
      </div>
    </div>

    <div v-if="bill" class="mt-4 overflow-x-auto bg-white rounded-md shadow">
      <table class="min-w-full text-sm">
        <thead class="text-left text-gray-500 bg-gray-50">
          <tr>
            <th class="px-4 py-2">{{ $t('items.name') }}</th>
            <th class="px-4 py-2 text-right">{{ $t('purchases.quantity') }}</th>
            <th class="px-4 py-2 text-right">{{ $t('items.price') }}</th>
            <th class="px-4 py-2 text-right">{{ $t('items.taxes') }}</th>
            <th class="px-4 py-2 text-right">{{ $t('invoices.amount') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="item in bill.items" :key="item.id" class="border-t">
            <td class="px-4 py-2"><div class="font-medium">{{ item.name }}</div><div v-if="item.description" class="text-xs text-gray-500">{{ item.description }}</div></td>
            <td class="px-4 py-2 text-right">{{ Number(item.quantity) }}</td>
            <td class="px-4 py-2 text-right"><BaseFormatMoney :amount="item.price" :currency="bill.currency" /></td>
            <td class="px-4 py-2 text-right">{{ (item.taxes || []).map((tx) => `${tx.name} ${Number(tx.percent)}%`).join(', ') || '-' }}</td>
            <td class="px-4 py-2 text-right"><BaseFormatMoney :amount="item.total" :currency="bill.currency" /></td>
          </tr>
        </tbody>
      </table>
    </div>

    <div v-if="bill" class="grid gap-4 mt-4 md:grid-cols-2">
      <div class="p-4 bg-white rounded-md shadow">
        <h3 class="mb-2 text-sm font-semibold text-gray-900">{{ $t('navigation.payments_paid') }}</h3>
        <div v-for="p in bill.payments || []" :key="p.id" class="flex justify-between py-1 text-sm border-b last:border-b-0">
          <span>{{ p.payment_number }} · {{ p.formatted_payment_date }}</span>
          <BaseFormatMoney :amount="p.amount" :currency="bill.currency" />
        </div>
        <p v-if="!(bill.payments || []).length" class="text-sm text-gray-500">{{ $t('payments.no_payments') }}</p>
      </div>
      <div class="p-4 bg-white rounded-md shadow">
        <h3 class="mb-2 text-sm font-semibold text-gray-900">{{ $t('purchases.attachments') }}</h3>
        <div v-for="a in attachments" :key="a.id" class="flex items-center justify-between py-1 text-sm">
          <a :href="a.url" target="_blank" rel="noopener" class="truncate text-primary-500">{{ a.name }}</a>
          <button type="button" class="ml-3 text-gray-400 hover:text-red-500" @click="removeAttachment(a)">
            <BaseIcon name="TrashIcon" class="w-4 h-4" />
          </button>
        </div>
        <label class="inline-block mt-2 text-sm cursor-pointer text-primary-500">
          <input type="file" class="hidden" @change="addAttachment" />
          + {{ $t('purchases.add_attachment') }}
        </label>
        <p class="mt-1 text-xs text-gray-400">{{ $t('purchases.attachment_limit') }}</p>
        <p v-if="bill.notes" class="mt-4 text-sm text-gray-600 whitespace-pre-line">{{ bill.notes }}</p>
      </div>
    </div>
  </BasePage>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import axios from 'axios'
import { usePurchaseStore } from '@/scripts/admin/stores/purchases'
import { useNotificationStore } from '@/scripts/stores/notification'
import { handleError } from '@/scripts/helpers/error-handling'
import { compressImage } from '@/scripts/helpers/compress-image'
import PurchaseStatusBadge from '@/scripts/admin/components/PurchaseStatusBadge.vue'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const store = usePurchaseStore()
const notificationStore = useNotificationStore()

const bill = ref(null)
const attachments = ref([])

// bill-level taxes plus the per-item ones, merged by name+rate for display
const billTaxes = computed(() => {
  if (!bill.value) return []
  const map = {}
  const rows = [...(bill.value.taxes || [])]
  ;(bill.value.items || []).forEach((i) => rows.push(...(i.taxes || [])))
  rows.forEach((tx) => {
    const key = tx.name + '|' + tx.percent
    if (!map[key]) map[key] = { key, name: tx.name, percent: tx.percent, amount: 0 }
    map[key].amount += Number(tx.amount) || 0
  })
  return Object.values(map)
})

async function load() {
  const { data } = await store.show('bills', route.params.id)
  bill.value = data.data
  attachments.value = data.data.attachments || []
}

onMounted(load)

async function receive() {
  try {
    await store.action('bills', bill.value.id, 'receive')
    notificationStore.showNotification({ type: 'success', message: t('purchases.bill_received') })
    load()
  } catch (e) { /* toast shown */ }
}

async function cloneBill() {
  try {
    const { data } = await store.action('bills', bill.value.id, 'clone')
    router.push(`/admin/purchases/bills/${data.data.id}/edit`)
  } catch (e) { /* toast shown */ }
}

async function addAttachment(event) {
  const picked = event.target.files && event.target.files[0]
  event.target.value = ''
  if (!picked) return
  // the hosting edge rejects bodies over ~64 KB: shrink images, refuse big documents
  const file = await compressImage(picked, 48 * 1024)
  if (!file) {
    notificationStore.showNotification({ type: 'error', message: t('purchases.attachment_limit') })
    return
  }
  const body = new FormData()
  body.append('file', file, file.name)
  try {
    const { data } = await axios.post(`/api/v1/purchases/bills/${bill.value.id}/attachments`, body)
    attachments.value.push(data.attachment)
  } catch (err) {
    handleError(err)
  }
}

async function removeAttachment(a) {
  try {
    await store.remove(`bills/${bill.value.id}/attachments`, a.id)
    attachments.value = attachments.value.filter((x) => x.id !== a.id)
  } catch (e) { /* toast shown */ }
}
</script>
