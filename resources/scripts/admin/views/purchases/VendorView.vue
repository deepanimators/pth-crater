<template>
  <BasePage>
    <BasePageHeader :title="vendor ? vendor.name : ''">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem :title="$t('general.home')" to="/admin/dashboard" />
        <BaseBreadcrumbItem :title="$t('navigation.vendors')" to="/admin/purchases/vendors" />
        <BaseBreadcrumbItem :title="vendor ? vendor.name : ''" to="#" active />
      </BaseBreadcrumb>
      <template #actions>
        <router-link :to="`/admin/purchases/bills/create?vendor_id=${$route.params.id}`">
          <BaseButton variant="primary-outline" class="mr-3">{{ $t('purchases.new_bill') }}</BaseButton>
        </router-link>
        <router-link :to="`/admin/purchases/vendors/${$route.params.id}/edit`">
          <BaseButton variant="primary">{{ $t('general.edit') }}</BaseButton>
        </router-link>
      </template>
    </BasePageHeader>

    <div v-if="vendor" class="grid gap-4 mt-5 md:grid-cols-4">
      <div v-for="card in cards" :key="card.label" class="p-4 bg-white rounded-md shadow">
        <div class="text-xs font-medium text-gray-500 uppercase">{{ card.label }}</div>
        <div class="mt-1 text-xl font-semibold" :class="card.warn ? 'text-red-600' : 'text-gray-900'">
          <BaseFormatMoney :amount="card.value" :currency="vendor.currency" />
        </div>
      </div>
    </div>

    <div v-if="vendor" class="grid gap-4 mt-4 md:grid-cols-3">
      <div class="p-4 bg-white rounded-md shadow">
        <h3 class="mb-2 text-sm font-semibold text-gray-900">{{ $t('customers.basic_info') }}</h3>
        <dl class="space-y-1 text-sm text-gray-700">
          <div v-if="vendor.contact_name">{{ vendor.contact_name }}</div>
          <div v-if="vendor.email">{{ vendor.email }}</div>
          <div v-if="vendor.phone">{{ vendor.phone }}</div>
          <div v-if="vendor.gstin">{{ $t('purchases.gstin') }}: {{ vendor.gstin }}</div>
          <div v-if="vendor.pan">{{ $t('purchases.pan') }}: {{ vendor.pan }}</div>
          <div>{{ $t('purchases.payment_terms_days') }}: {{ vendor.payment_terms_days }}</div>
        </dl>
      </div>
      <div class="p-4 bg-white rounded-md shadow">
        <h3 class="mb-2 text-sm font-semibold text-gray-900">{{ $t('customers.billing_address') }}</h3>
        <BaseCustomerAddressDisplay v-if="vendor.billing" :address="vendor.billing" />
      </div>
      <div class="p-4 bg-white rounded-md shadow">
        <h3 class="mb-2 text-sm font-semibold text-gray-900">{{ $t('customers.shipping_address') }}</h3>
        <BaseCustomerAddressDisplay v-if="vendor.shipping" :address="vendor.shipping" />
      </div>
    </div>

    <h3 class="mt-8 mb-2 text-lg font-medium text-gray-900">{{ $t('purchases.bills') }}</h3>
    <div class="overflow-x-auto bg-white rounded-md shadow">
      <table class="min-w-full text-sm">
        <thead class="text-left text-gray-500 bg-gray-50">
          <tr>
            <th class="px-4 py-2">{{ $t('purchases.bill_number') }}</th>
            <th class="px-4 py-2">{{ $t('purchases.bill_date') }}</th>
            <th class="px-4 py-2">{{ $t('estimates.status') }}</th>
            <th class="px-4 py-2 text-right">{{ $t('invoices.amount_due') }}</th>
            <th class="px-4 py-2 text-right">{{ $t('invoices.total') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="b in bills" :key="b.id" class="border-t">
            <td class="px-4 py-2">
              <router-link :to="`/admin/purchases/bills/${b.id}/view`" class="font-medium text-primary-500">{{ b.bill_number }}</router-link>
            </td>
            <td class="px-4 py-2">{{ b.formatted_bill_date }}</td>
            <td class="px-4 py-2"><PurchaseStatusBadge :status="b.status" :paid-status="b.paid_status" :overdue="b.overdue" /></td>
            <td class="px-4 py-2 text-right"><BaseFormatMoney :amount="b.due_amount" :currency="b.currency" /></td>
            <td class="px-4 py-2 text-right"><BaseFormatMoney :amount="b.total" :currency="b.currency" /></td>
          </tr>
          <tr v-if="!bills.length"><td colspan="5" class="px-4 py-6 text-center text-gray-500">{{ $t('purchases.no_bills') }}</td></tr>
        </tbody>
      </table>
    </div>

    <h3 class="mt-8 mb-2 text-lg font-medium text-gray-900">{{ $t('navigation.payments_paid') }}</h3>
    <div class="overflow-x-auto bg-white rounded-md shadow">
      <table class="min-w-full text-sm">
        <thead class="text-left text-gray-500 bg-gray-50">
          <tr>
            <th class="px-4 py-2">{{ $t('payments.payment_number') }}</th>
            <th class="px-4 py-2">{{ $t('payments.date') }}</th>
            <th class="px-4 py-2">{{ $t('purchases.bill') }}</th>
            <th class="px-4 py-2 text-right">{{ $t('payments.amount') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="p in payments" :key="p.id" class="border-t">
            <td class="px-4 py-2">{{ p.payment_number }}</td>
            <td class="px-4 py-2">{{ p.formatted_payment_date }}</td>
            <td class="px-4 py-2">{{ p.bill ? p.bill.bill_number : '-' }}</td>
            <td class="px-4 py-2 text-right"><BaseFormatMoney :amount="p.amount" :currency="p.currency" /></td>
          </tr>
          <tr v-if="!payments.length"><td colspan="4" class="px-4 py-6 text-center text-gray-500">{{ $t('payments.no_payments') }}</td></tr>
        </tbody>
      </table>
    </div>
  </BasePage>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { usePurchaseStore } from '@/scripts/admin/stores/purchases'
import PurchaseStatusBadge from '@/scripts/admin/components/PurchaseStatusBadge.vue'

const { t } = useI18n()
const route = useRoute()
const store = usePurchaseStore()
const vendor = ref(null)
const stats = ref({})
const bills = ref([])
const payments = ref([])

const cards = computed(() => [
  { label: t('purchases.total_billed'), value: stats.value.total_billed || 0 },
  { label: t('purchases.total_paid'), value: stats.value.total_paid || 0 },
  { label: t('purchases.amount_payable'), value: stats.value.due_amount || 0 },
  { label: t('purchases.overdue_amount'), value: stats.value.overdue_amount || 0, warn: true },
])

onMounted(async () => {
  const id = route.params.id
  const [v, s, b, p] = await Promise.all([
    store.show('vendors', id),
    store.vendorStats(id),
    store.list('bills', { vendor_id: id, limit: 50 }),
    store.list('bill-payments', { vendor_id: id, limit: 50 }),
  ])
  vendor.value = v.data.data
  stats.value = s.data.data || {}
  bills.value = b.data.data
  payments.value = p.data.data
})
</script>
