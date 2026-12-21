<template>
  <BasePage class="relative">
    <BasePageHeader :title="isEdit ? $t('accounting.notes.edit_note') : $t(`accounting.notes.new_${kindKey}`)" class="mb-5">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem :title="$t('general.home')" to="/admin/dashboard" />
        <BaseBreadcrumbItem :title="$t(`accounting.notes.${kindKey}s`)" :to="`/admin/accounting/${kindKey}-notes`" />
        <BaseBreadcrumbItem :title="isEdit ? $t('accounting.notes.edit_note') : $t(`accounting.notes.new_${kindKey}`)" to="#" active />
      </BaseBreadcrumb>
      <template #actions>
        <BaseButton :loading="saving" :disabled="saving" variant="primary" @click="save">{{ $t('general.save') }}</BaseButton>
      </template>
    </BasePageHeader>

    <div class="grid gap-4 p-4 bg-white rounded-md shadow md:grid-cols-4 md:p-6">
      <BaseInputGroup :label="$t('customers.customer')" required :error="errors.customer_id" class="md:col-span-2">
        <BaseMultiselect
          v-model="form.customer_id"
          :options="searchCustomers"
          value-prop="id"
          label="name"
          track-by="name"
          :filter-results="false"
          resolve-on-load
          :delay="300"
          searchable
          :disabled="isEdit"
          :placeholder="$t('customers.select_a_customer')"
          @update:modelValue="onCustomer"
        />
      </BaseInputGroup>
      <BaseInputGroup :label="$t('accounting.notes.invoice')" class="md:col-span-2">
        <BaseMultiselect v-model="form.invoice_id" :options="invoices" value-prop="id" label="label" track-by="label" searchable :can-clear="true" :placeholder="$t('accounting.notes.select_invoice')" />
      </BaseInputGroup>
      <BaseInputGroup :label="$t('accounting.notes.number')">
        <BaseInput v-model="form.note_number" type="text" />
      </BaseInputGroup>
      <BaseInputGroup :label="$t('accounting.notes.date')" required>
        <BaseDatePicker v-model="form.note_date" :calendar-button="true" calendar-button-icon="calendar" />
      </BaseInputGroup>
      <BaseInputGroup :label="$t('accounting.notes.reason')" class="md:col-span-2">
        <BaseMultiselect v-model="form.reason_code" :options="reasonOptions" value-prop="id" label="label" track-by="label" />
      </BaseInputGroup>
      <BaseInputGroup :label="$t('accounting.notes.recipient_gstin')" :error="errors.recipient_gstin">
        <BaseInput v-model="form.recipient_gstin" type="text" maxlength="15" />
      </BaseInputGroup>
      <BaseInputGroup :label="$t('accounting.notes.place_of_supply')">
        <BaseInput v-model="form.place_of_supply" type="text" maxlength="2" />
      </BaseInputGroup>
      <BaseInputGroup :label="$t('accounting.notes.hsn_sac')">
        <BaseInput v-model="hsn" type="text" maxlength="20" />
      </BaseInputGroup>
      <BaseInputGroup :label="$t('accounting.notes.reason_note')" class="md:col-span-2">
        <BaseInput v-model="form.reason" type="text" />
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
        <div v-if="kindKey === 'credit' && !isEdit" class="flex items-center mt-4">
          <BaseSwitch v-model="form.apply_to_invoice" />
          <span class="ml-3 text-sm text-gray-700">{{ $t('accounting.notes.apply_to_invoice') }}</span>
        </div>
      </div>

      <div class="p-4 bg-white rounded-md shadow">
        <div class="flex items-center justify-between text-sm">
          <span class="font-medium text-gray-500 uppercase">{{ $t('general.subtotal') }}</span>
          <BaseFormatMoney :amount="totals.subTotal" :currency="currency" />
        </div>
        <div v-for="tax in totals.taxes" :key="tax.name + tax.percent" class="flex items-center justify-between mt-3 text-sm">
          <span class="font-medium text-gray-500 uppercase">{{ tax.name }} ({{ tax.percent }}%)</span>
          <BaseFormatMoney :amount="tax.amount" :currency="currency" />
        </div>
        <div class="flex items-center justify-between pt-3 mt-4 text-base font-semibold border-t border-gray-200">
          <span class="uppercase">{{ $t('general.total_amount') }}</span>
          <span class="text-primary-500"><BaseFormatMoney :amount="totals.total" :currency="currency" /></span>
        </div>
        <p v-if="billOfSupply" class="mt-3 text-xs text-gray-500">{{ $t('accounting.notes.bos_no_tax') }}</p>
      </div>
    </div>
  </BasePage>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import axios from 'axios'
import moment from 'moment'
import { useSalesNoteStore } from '@/scripts/admin/stores/sales-notes'
import { useTaxTypeStore } from '@/scripts/admin/stores/tax-type'
import { useCompanyStore } from '@/scripts/admin/stores/company'
import { useNotificationStore } from '@/scripts/stores/notification'
import BillItemsEditor from '@/scripts/admin/components/BillItemsEditor.vue'
import { blankItem, computeTotals, itemsFromApi, itemsToPayload } from '@/scripts/helpers/bill-totals'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const store = useSalesNoteStore()
const taxTypeStore = useTaxTypeStore()
const companyStore = useCompanyStore()
const notificationStore = useNotificationStore()

const kindKey = computed(() => (route.meta.noteType === 'debit' ? 'debit' : 'credit'))
const isEdit = computed(() => !!route.params.id)
const saving = ref(false)
const items = ref([blankItem()])
const invoices = ref([])
const hsn = ref('')
const billOfSupply = ref(false)
const errors = reactive({ customer_id: '', items: '', recipient_gstin: '' })

const form = reactive({
  customer_id: route.query.customer_id ? Number(route.query.customer_id) : null,
  invoice_id: route.query.invoice_id ? Number(route.query.invoice_id) : null,
  note_number: '',
  note_date: moment().format('YYYY-MM-DD'),
  reason_code: 'sales_return',
  reason: '',
  recipient_gstin: '',
  place_of_supply: '',
  notes: '',
  apply_to_invoice: true,
})

const reasonOptions = computed(() =>
  ['sales_return', 'post_sale_discount', 'deficiency_in_services', 'correction_in_invoice', 'change_in_pos', 'finalization_of_provisional_assessment', 'others'].map((id) => ({
    id,
    label: t(`accounting.notes.reasons.${id}`),
  }))
)
const currency = computed(() => companyStore.selectedCompanyCurrency)
const totals = computed(() => computeTotals(items.value, billOfSupply.value ? [] : taxTypeStore.taxTypes, 'fixed', 0))

onMounted(async () => {
  await taxTypeStore.fetchTaxTypes({ limit: 'all' })
  if (isEdit.value) {
    const { data } = await store.show(route.params.id)
    const n = data.data
    Object.keys(form).forEach((k) => {
      if (n[k] !== undefined && n[k] !== null) form[k] = n[k]
    })
    form.note_date = String(n.note_date).slice(0, 10)
    items.value = itemsFromApi(n.items)
    hsn.value = (n.items[0] && n.items[0].hsn_sac) || ''
    billOfSupply.value = n.document_type === 'BILL_OF_SUPPLY'
    await loadInvoices()
  } else {
    form.note_number = await store.nextNumber(kindKey.value.toUpperCase())
    if (form.customer_id) onCustomer(form.customer_id)
  }
})

async function searchCustomers(search) {
  const res = await axios.get('/api/v1/customers', { params: { search, limit: 20 } })
  return res.data.data
}

async function loadInvoices() {
  if (!form.customer_id) return
  const res = await axios.get('/api/v1/invoices', { params: { customer_id: form.customer_id, limit: 'all' } })
  invoices.value = res.data.data
    .filter((i) => i.status !== 'DRAFT')
    .map((i) => ({ id: i.id, label: i.invoice_number, number: i.invoice_number }))
  const inv = invoices.value.find((i) => i.id === form.invoice_id)
  billOfSupply.value = !!(inv && String(inv.number).indexOf('BOS-') === 0)
}

async function onCustomer(id) {
  if (!id) return
  await loadInvoices()
}

async function save() {
  errors.customer_id = form.customer_id ? '' : t('validation.required')
  errors.items = items.value.some((i) => i.name && Number(i.quantity) > 0) ? '' : t('validation.required')
  errors.recipient_gstin =
    !form.recipient_gstin || /^[0-9]{2}[A-Za-z]{5}[0-9]{4}[A-Za-z][1-9A-Za-z][Zz][0-9A-Za-z]$/.test(form.recipient_gstin) ? '' : t('accounting.notes.invalid_gstin')
  if (errors.customer_id || errors.items || errors.recipient_gstin) return

  const payload = {
    ...form,
    note_type: kindKey.value.toUpperCase(),
    invoice_id: form.invoice_id || null,
    tax_per_item: 'YES',
    items: itemsToPayload(items.value.filter((i) => i.name), true).map((i) => ({ ...i, hsn_sac: hsn.value || null })),
  }

  saving.value = true
  try {
    const res = isEdit.value ? await store.update(route.params.id, payload) : await store.create(payload)
    notificationStore.showNotification({ type: 'success', message: t('accounting.notes.saved') })
    router.push(`/admin/accounting/sales-notes/${res.data.data.id}/view`)
  } catch (e) {
    /* toast shown by the store */
  } finally {
    saving.value = false
  }
}
</script>
