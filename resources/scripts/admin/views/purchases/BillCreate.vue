<template>
  <BasePage class="relative bill-create-page">
    <BasePageHeader :title="isEdit ? $t('purchases.edit_bill') : $t('purchases.new_bill')" class="mb-5">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem :title="$t('general.home')" to="/admin/dashboard" />
        <BaseBreadcrumbItem :title="$t('navigation.bill_pay')" to="/admin/purchases/bills" />
        <BaseBreadcrumbItem :title="isEdit ? $t('purchases.edit_bill') : $t('purchases.new_bill')" to="#" active />
      </BaseBreadcrumb>
      <template #actions>
        <BaseButton :loading="saving" :disabled="saving" variant="primary-outline" class="mr-3" @click="save(false)">
          {{ $t('purchases.save_draft') }}
        </BaseButton>
        <BaseButton :loading="saving" :disabled="saving" variant="primary" @click="save(true)">
          {{ $t('purchases.save_and_receive') }}
        </BaseButton>
      </template>
    </BasePageHeader>

    <div class="grid gap-4 p-4 bg-white rounded-md shadow md:grid-cols-4 md:p-6">
      <BaseInputGroup :label="$t('purchases.vendor')" required :error="errors.vendor_id" class="md:col-span-2">
        <BaseMultiselect
          v-model="form.vendor_id"
          :options="searchVendors"
          value-prop="id"
          label="name"
          track-by="name"
          :filter-results="false"
          resolve-on-load
          :delay="300"
          searchable
          :placeholder="$t('purchases.select_vendor')"
          @update:modelValue="onVendorChange"
        />
      </BaseInputGroup>
      <BaseInputGroup :label="$t('purchases.bill_number')">
        <BaseInput v-model="form.bill_number" type="text" />
      </BaseInputGroup>
      <BaseInputGroup :label="$t('purchases.vendor_bill_number')">
        <BaseInput v-model="form.vendor_bill_number" type="text" />
      </BaseInputGroup>
      <BaseInputGroup :label="$t('purchases.bill_date')" required>
        <BaseDatePicker v-model="form.bill_date" :calendar-button="true" calendar-button-icon="calendar" />
      </BaseInputGroup>
      <BaseInputGroup :label="$t('invoices.due_date')">
        <BaseDatePicker v-model="form.due_date" :calendar-button="true" calendar-button-icon="calendar" />
      </BaseInputGroup>
    </div>

    <h3 class="mt-6 mb-2 text-lg font-medium text-gray-900">{{ $t('invoices.item') }}</h3>
    <BillItemsEditor v-model="items" :tax-types="taxTypeStore.taxTypes" :currency="currency" />
    <p v-if="errors.items" class="mt-1 text-sm text-red-500">{{ errors.items }}</p>

    <div class="grid gap-6 mt-6 md:grid-cols-2">
      <div class="p-4 bg-white rounded-md shadow">
        <BaseInputGroup :label="$t('general.note')">
          <BaseTextarea v-model="form.notes" :row="4" />
        </BaseInputGroup>
        <div class="flex items-center mt-4">
          <BaseSwitch v-model="itc" />
          <span class="ml-3 text-sm text-gray-700">{{ $t('purchases.itc_eligible') }}</span>
        </div>
      </div>

      <div class="p-4 bg-white rounded-md shadow">
        <div class="flex items-center justify-between text-sm">
          <span class="font-medium text-gray-500 uppercase">{{ $t('general.subtotal') }}</span>
          <BaseFormatMoney :amount="totals.subTotal" :currency="currency" />
        </div>
        <div class="flex items-center justify-between mt-3 text-sm">
          <span class="font-medium text-gray-500 uppercase">{{ $t('general.discount') }}</span>
          <div class="flex items-center">
            <BaseInput v-model="form.discount" type="number" min="0" step="any" class="w-24" />
            <select v-model="form.discount_type" class="ml-1 text-sm border-gray-200 rounded-md">
              <option value="fixed">{{ $t('general.fixed') }}</option>
              <option value="percentage">%</option>
            </select>
          </div>
        </div>
        <div v-if="totals.discountVal" class="flex items-center justify-between mt-1 text-sm text-gray-600">
          <span />
          <span>- <BaseFormatMoney :amount="totals.discountVal" :currency="currency" /></span>
        </div>
        <div v-for="tax in totals.taxes" :key="tax.name + tax.percent" class="flex items-center justify-between mt-3 text-sm">
          <span class="font-medium text-gray-500 uppercase">{{ tax.name }} ({{ tax.percent }}%)</span>
          <BaseFormatMoney :amount="tax.amount" :currency="currency" />
        </div>
        <div class="flex items-center justify-between pt-3 mt-4 text-base font-semibold border-t border-gray-200">
          <span class="uppercase">{{ $t('general.total_amount') }}</span>
          <span class="text-primary-500"><BaseFormatMoney :amount="totals.total" :currency="currency" /></span>
        </div>
      </div>
    </div>
  </BasePage>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import moment from 'moment'
import { usePurchaseStore } from '@/scripts/admin/stores/purchases'
import { useTaxTypeStore } from '@/scripts/admin/stores/tax-type'
import { useCompanyStore } from '@/scripts/admin/stores/company'
import { useNotificationStore } from '@/scripts/stores/notification'
import BillItemsEditor from '@/scripts/admin/components/BillItemsEditor.vue'
import { blankItem, computeTotals, itemsFromApi, itemsToPayload } from '@/scripts/helpers/bill-totals'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const store = usePurchaseStore()
const taxTypeStore = useTaxTypeStore()
const companyStore = useCompanyStore()
const notificationStore = useNotificationStore()

const isEdit = computed(() => !!route.params.id)
const saving = ref(false)
const itc = ref(true)
const items = ref([blankItem()])
const vendorTerms = ref(30)
const errors = reactive({ vendor_id: '', items: '' })

const form = reactive({
  vendor_id: route.query.vendor_id ? Number(route.query.vendor_id) : null,
  bill_number: '',
  vendor_bill_number: '',
  bill_date: moment().format('YYYY-MM-DD'),
  due_date: '',
  discount_type: 'fixed',
  discount: 0,
  notes: '',
})

const currency = computed(() => companyStore.selectedCompanyCurrency)
const totals = computed(() => computeTotals(items.value, taxTypeStore.taxTypes, form.discount_type, form.discount))

onMounted(async () => {
  await taxTypeStore.fetchTaxTypes({ limit: 'all' })
  if (isEdit.value) {
    const { data } = await store.show('bills', route.params.id)
    const b = data.data
    Object.keys(form).forEach((k) => {
      if (b[k] !== undefined && b[k] !== null) form[k] = b[k]
    })
    form.discount =
      b.discount_type === 'percentage' ? Number(b.discount) : Number(b.discount) / 100
    form.bill_date = String(b.bill_date).slice(0, 10)
    form.due_date = b.due_date ? String(b.due_date).slice(0, 10) : ''
    items.value = itemsFromApi(b.items)
    itc.value = !b.items.some((i) => (i.taxes || []).some((tx) => tx.itc_eligible === false || tx.itc_eligible === 0))
  } else {
    form.bill_number = await store.nextNumber('bill')
    if (form.vendor_id) onVendorChange(form.vendor_id)
  }
})

async function searchVendors(search) {
  const res = await store.list('vendors', { search, limit: 20, is_active: 1 })
  return res.data.data
}

async function onVendorChange(id) {
  if (!id) return
  try {
    const { data } = await store.show('vendors', id)
    vendorTerms.value = Number(data.data.payment_terms_days) || 0
    if (!form.due_date) form.due_date = moment(form.bill_date).add(vendorTerms.value, 'days').format('YYYY-MM-DD')
  } catch (e) { /* toast shown */ }
}

async function save(receive) {
  errors.vendor_id = form.vendor_id ? '' : t('validation.required')
  errors.items = items.value.some((i) => i.name && Number(i.quantity) > 0) ? '' : t('validation.required')
  if (errors.vendor_id || errors.items) return

  const payload = {
    ...form,
    due_date: form.due_date || null,
    discount: form.discount_type === 'percentage' ? Number(form.discount) || 0 : Math.round((Number(form.discount) || 0) * 100),
    tax_per_item: 'YES',
    receive,
    items: itemsToPayload(items.value.filter((i) => i.name), itc.value),
  }

  saving.value = true
  try {
    const res = isEdit.value
      ? await store.update('bills', route.params.id, payload)
      : await store.create('bills', payload)
    notificationStore.showNotification({ type: 'success', message: t('purchases.bill_saved') })
    router.push(`/admin/purchases/bills/${res.data.data.id}/view`)
  } catch (e) {
    /* toast shown by the store */
  } finally {
    saving.value = false
  }
}
</script>
