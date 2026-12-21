<template>
  <BasePage class="relative">
    <form @submit.prevent="submit">
      <BasePageHeader :title="isEdit ? $t('payments.edit_payment') : $t('purchases.new_payment')" class="mb-5">
        <BaseBreadcrumb>
          <BaseBreadcrumbItem :title="$t('general.home')" to="/admin/dashboard" />
          <BaseBreadcrumbItem :title="$t('navigation.payments_paid')" to="/admin/purchases/payments" />
          <BaseBreadcrumbItem :title="isEdit ? $t('payments.edit_payment') : $t('purchases.new_payment')" to="#" active />
        </BaseBreadcrumb>
        <template #actions>
          <BaseButton :loading="saving" :disabled="saving" variant="primary" type="submit">{{ $t('payments.save_payment') }}</BaseButton>
        </template>
      </BasePageHeader>

      <div class="grid gap-4 p-4 bg-white rounded-md shadow md:grid-cols-2 md:p-6">
        <BaseInputGroup :label="$t('purchases.bill')" required :error="errors.bill_id" class="md:col-span-2">
          <BaseMultiselect
            v-model="form.bill_id"
            :options="searchBills"
            value-prop="id"
            label="label"
            track-by="label"
            :filter-results="false"
            resolve-on-load
            :delay="300"
            searchable
            :disabled="isEdit"
            :placeholder="$t('purchases.select_bill')"
            @update:modelValue="onBillChange"
          />
        </BaseInputGroup>
        <div v-if="bill" class="text-sm text-gray-600 md:col-span-2">
          {{ bill.vendor ? bill.vendor.name : '' }} ·
          {{ $t('invoices.amount_due') }}: <BaseFormatMoney :amount="bill.due_amount" :currency="bill.currency" />
        </div>
        <BaseInputGroup :label="$t('payments.amount')" required :error="errors.amount">
          <BaseMoney v-model="amount" :currency="bill ? bill.currency : null" />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('payments.date')">
          <BaseDatePicker v-model="form.payment_date" :calendar-button="true" calendar-button-icon="calendar" />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('payments.payment_mode')">
          <BaseMultiselect v-model="form.payment_method_id" :options="methods" value-prop="id" label="name" track-by="name" searchable :placeholder="$t('payments.select_payment_mode')" />
        </BaseInputGroup>
        <BaseInputGroup v-if="accounts.length" :label="$t('purchases.paid_from')">
          <BaseMultiselect v-model="form.account_id" :options="accounts" value-prop="id" label="label" track-by="label" searchable :can-clear="true" />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('purchases.reference')">
          <BaseInput v-model="form.reference" type="text" />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('payments.note')" class="md:col-span-2">
          <BaseTextarea v-model="form.notes" :row="3" />
        </BaseInputGroup>
      </div>
    </form>
  </BasePage>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import axios from 'axios'
import moment from 'moment'
import { usePurchaseStore } from '@/scripts/admin/stores/purchases'
import { useNotificationStore } from '@/scripts/stores/notification'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const store = usePurchaseStore()
const notificationStore = useNotificationStore()

const isEdit = computed(() => !!route.params.id)
const saving = ref(false)
const bill = ref(null)
const methods = ref([])
const accounts = ref([])
const errors = reactive({ bill_id: '', amount: '' })
const form = reactive({
  bill_id: route.query.bill_id ? Number(route.query.bill_id) : null,
  amount: 0,
  payment_date: moment().format('YYYY-MM-DD'),
  payment_method_id: null,
  account_id: null,
  reference: '',
  notes: '',
})

// BaseMoney uses major units; the API wants integer paise.
const amount = computed({
  get: () => (Number(form.amount) || 0) / 100,
  set: (v) => (form.amount = Math.round((Number(v) || 0) * 100)),
})

onMounted(async () => {
  try {
    const m = await axios.get('/api/v1/payment-methods', { params: { limit: 'all' } })
    methods.value = m.data.data
  } catch (e) { /* optional */ }
  try {
    const a = await axios.get('/api/v1/accounting/accounts', { params: { is_active: 1 } })
    accounts.value = a.data.data
      .filter((x) => ['bank', 'cash'].includes(x.subtype))
      .map((x) => ({ id: x.id, label: `${x.code} ${x.name}` }))
  } catch (e) { /* accounting module optional */ }

  if (isEdit.value) {
    const { data } = await store.show('bill-payments', route.params.id)
    const p = data.data
    Object.assign(form, {
      bill_id: p.bill_id, amount: p.amount, payment_date: String(p.payment_date).slice(0, 10),
      payment_method_id: p.payment_method_id, account_id: p.account_id, reference: p.reference || '', notes: p.notes || '',
    })
    await onBillChange(p.bill_id, true)
  } else if (form.bill_id) {
    await onBillChange(form.bill_id)
  }
})

async function searchBills(search) {
  const res = await store.list('bills', { search, limit: 20, status: 'DUE' })
  return res.data.data.map((b) => ({ id: b.id, label: `${b.bill_number} — ${b.vendor ? b.vendor.name : ''}` }))
}

async function onBillChange(id, keepAmount = false) {
  if (!id) { bill.value = null; return }
  try {
    const { data } = await store.show('bills', id)
    bill.value = data.data
    if (!keepAmount && !Number(form.amount)) form.amount = data.data.due_amount
  } catch (e) { /* toast shown */ }
}

async function submit() {
  errors.bill_id = form.bill_id ? '' : t('validation.required')
  errors.amount = Number(form.amount) > 0 ? '' : t('payments.invalid_amount_message')
  if (errors.bill_id || errors.amount) return
  const payload = { ...form, account_id: form.account_id || null, payment_method_id: form.payment_method_id || null }
  saving.value = true
  try {
    if (isEdit.value) await store.update('bill-payments', route.params.id, payload)
    else await store.create('bill-payments', payload)
    notificationStore.showNotification({ type: 'success', message: t('payments.created_message') })
    router.push('/admin/purchases/payments')
  } catch (e) { /* toast shown */ } finally { saving.value = false }
}
</script>
