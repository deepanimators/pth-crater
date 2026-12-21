<template>
  <BasePage class="relative">
    <BasePageHeader :title="isEdit ? $t('purchases.edit_estimate') : $t('purchases.new_estimate')" class="mb-5">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem :title="$t('general.home')" to="/admin/dashboard" />
        <BaseBreadcrumbItem :title="$t('navigation.estimates_received')" to="/admin/purchases/estimates" />
        <BaseBreadcrumbItem :title="isEdit ? $t('purchases.edit_estimate') : $t('purchases.new_estimate')" to="#" active />
      </BaseBreadcrumb>
      <template #actions>
        <BaseButton :loading="saving" :disabled="saving" variant="primary" @click="save">{{ $t('general.save') }}</BaseButton>
      </template>
    </BasePageHeader>

    <div class="grid gap-4 p-4 bg-white rounded-md shadow md:grid-cols-4 md:p-6">
      <BaseInputGroup :label="$t('purchases.vendor')" required :error="errors.vendor_id" class="md:col-span-2">
        <BaseMultiselect v-model="form.vendor_id" :options="searchVendors" value-prop="id" label="name" track-by="name" :filter-results="false" resolve-on-load :delay="300" searchable :placeholder="$t('purchases.select_vendor')" />
      </BaseInputGroup>
      <BaseInputGroup :label="$t('estimates.estimate_number')"><BaseInput v-model="form.estimate_number" type="text" /></BaseInputGroup>
      <BaseInputGroup :label="$t('purchases.vendor_reference')"><BaseInput v-model="form.vendor_reference" type="text" /></BaseInputGroup>
      <BaseInputGroup :label="$t('estimates.date')" required><BaseDatePicker v-model="form.estimate_date" :calendar-button="true" calendar-button-icon="calendar" /></BaseInputGroup>
      <BaseInputGroup :label="$t('estimates.expiry_date')"><BaseDatePicker v-model="form.expiry_date" :calendar-button="true" calendar-button-icon="calendar" /></BaseInputGroup>
      <BaseInputGroup :label="$t('estimates.status')">
        <select v-model="form.status" class="w-full text-sm border-gray-200 rounded-md">
          <option v-for="s in ['DRAFT', 'RECEIVED', 'ACCEPTED', 'REJECTED']" :key="s" :value="s">{{ s }}</option>
        </select>
      </BaseInputGroup>
    </div>

    <h3 class="mt-6 mb-2 text-lg font-medium text-gray-900">{{ $t('invoices.item') }}</h3>
    <BillItemsEditor v-model="items" :tax-types="taxTypeStore.taxTypes" :currency="currency" />
    <p v-if="errors.items" class="mt-1 text-sm text-red-500">{{ errors.items }}</p>

    <div class="grid gap-6 mt-6 md:grid-cols-2">
      <div class="p-4 bg-white rounded-md shadow">
        <BaseInputGroup :label="$t('general.note')"><BaseTextarea v-model="form.notes" :row="4" /></BaseInputGroup>
      </div>
      <div class="p-4 bg-white rounded-md shadow">
        <div class="flex justify-between text-sm"><span class="font-medium text-gray-500 uppercase">{{ $t('general.subtotal') }}</span><BaseFormatMoney :amount="totals.subTotal" :currency="currency" /></div>
        <div v-for="tax in totals.taxes" :key="tax.name + tax.percent" class="flex justify-between mt-3 text-sm">
          <span class="font-medium text-gray-500 uppercase">{{ tax.name }} ({{ tax.percent }}%)</span><BaseFormatMoney :amount="tax.amount" :currency="currency" />
        </div>
        <div class="flex justify-between pt-3 mt-4 text-base font-semibold border-t border-gray-200"><span class="uppercase">{{ $t('general.total_amount') }}</span><span class="text-primary-500"><BaseFormatMoney :amount="totals.total" :currency="currency" /></span></div>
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
const items = ref([blankItem()])
const errors = reactive({ vendor_id: '', items: '' })
const form = reactive({
  vendor_id: null, estimate_number: '', vendor_reference: '', estimate_date: moment().format('YYYY-MM-DD'),
  expiry_date: '', status: 'RECEIVED', notes: '',
})
const currency = computed(() => companyStore.selectedCompanyCurrency)
const totals = computed(() => computeTotals(items.value, taxTypeStore.taxTypes, 'fixed', 0))

onMounted(async () => {
  await taxTypeStore.fetchTaxTypes({ limit: 'all' })
  if (isEdit.value) {
    const { data } = await store.show('vendor-estimates', route.params.id)
    const e = data.data
    Object.keys(form).forEach((k) => { if (e[k] !== undefined && e[k] !== null) form[k] = e[k] })
    form.estimate_date = String(e.estimate_date).slice(0, 10)
    form.expiry_date = e.expiry_date ? String(e.expiry_date).slice(0, 10) : ''
    items.value = itemsFromApi(e.items)
  } else {
    form.estimate_number = await store.nextNumber('vendor_estimate')
  }
})

async function searchVendors(search) {
  const res = await store.list('vendors', { search, limit: 20, is_active: 1 })
  return res.data.data
}

async function save() {
  errors.vendor_id = form.vendor_id ? '' : t('validation.required')
  errors.items = items.value.some((i) => i.name && Number(i.quantity) > 0) ? '' : t('validation.required')
  if (errors.vendor_id || errors.items) return
  const payload = { ...form, expiry_date: form.expiry_date || null, items: itemsToPayload(items.value.filter((i) => i.name)) }
  saving.value = true
  try {
    if (isEdit.value) await store.update('vendor-estimates', route.params.id, payload)
    else await store.create('vendor-estimates', payload)
    notificationStore.showNotification({ type: 'success', message: t('estimates.created_message') })
    router.push('/admin/purchases/estimates')
  } catch (e) { /* toast shown */ } finally { saving.value = false }
}
</script>
