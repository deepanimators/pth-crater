<template>
  <BaseModal :show="show" @close="$emit('close')">
    <template #header>
      <div class="flex justify-between w-full">
        {{ $t(`accounting.notes.settle_${kind.toLowerCase()}`) }}
        <BaseIcon name="XIcon" class="w-6 h-6 text-gray-500 cursor-pointer" @click="$emit('close')" />
      </div>
    </template>

    <form @submit.prevent="save">
      <div class="grid gap-4 p-6 md:grid-cols-2">
        <p class="text-sm text-gray-600 md:col-span-2">
          {{ label }} · {{ $t('accounting.notes.balance') }}: <BaseFormatMoney :amount="balance" :currency="currency" />
        </p>

        <BaseInputGroup v-if="kind === 'APPLY'" :label="$t('accounting.notes.invoice')" required :error="error" class="md:col-span-2">
          <BaseMultiselect
            v-model="form.invoice_id"
            :options="invoices"
            value-prop="id"
            label="label"
            track-by="label"
            searchable
            :placeholder="$t('accounting.notes.select_invoice')"
            @update:modelValue="onInvoice"
          />
        </BaseInputGroup>

        <BaseInputGroup :label="$t('payments.amount')" required>
          <BaseMoney v-model="amount" :currency="currency" />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('accounting.notes.date')">
          <BaseDatePicker v-model="form.settle_date" :calendar-button="true" calendar-button-icon="calendar" />
        </BaseInputGroup>

        <template v-if="kind !== 'APPLY'">
          <BaseInputGroup :label="$t('payments.payment_mode')">
            <BaseMultiselect v-model="form.payment_method_id" :options="methods" value-prop="id" label="name" track-by="name" searchable :placeholder="$t('payments.select_payment_mode')" />
          </BaseInputGroup>
          <BaseInputGroup :label="$t('purchases.reference')">
            <BaseInput v-model="form.reference" type="text" />
          </BaseInputGroup>
        </template>
      </div>

      <div class="flex justify-end p-4 border-t border-gray-200">
        <BaseButton variant="primary-outline" class="mr-3" type="button" @click="$emit('close')">{{ $t('general.cancel') }}</BaseButton>
        <BaseButton :loading="saving" :disabled="saving" variant="primary" type="submit">{{ $t('general.save') }}</BaseButton>
      </div>
    </form>
  </BaseModal>
</template>

<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import axios from 'axios'
import moment from 'moment'
import { useSalesNoteStore } from '@/scripts/admin/stores/sales-notes'

const props = defineProps({
  show: { type: Boolean, default: false },
  /** APPLY | REFUND | RECEIPT */
  kind: { type: String, default: 'APPLY' },
  /** credit_note | debit_note | payment */
  sourceType: { type: String, default: 'credit_note' },
  sourceId: { type: [Number, String], default: null },
  customerId: { type: [Number, String], default: null },
  balance: { type: Number, default: 0 },
  label: { type: String, default: '' },
  currency: { type: Object, default: null },
})
const emit = defineEmits(['close', 'saved'])

const store = useSalesNoteStore()
const saving = ref(false)
const error = ref('')
const minor = ref(0)
const amount = computed({
  get: () => (Number(minor.value) || 0) / 100,
  set: (v) => (minor.value = Math.round((Number(v) || 0) * 100)),
})
const invoices = ref([])
const methods = ref([])

const form = reactive({ invoice_id: null, settle_date: moment().format('YYYY-MM-DD'), payment_method_id: null, reference: '' })

onMounted(async () => {
  try {
    const res = await axios.get('/api/v1/payment-methods', { params: { limit: 'all' } })
    methods.value = res.data.data
  } catch (e) { /* optional */ }
})

watch(
  () => props.show,
  async (open) => {
    if (!open) return
    minor.value = props.balance
    form.invoice_id = null
    error.value = ''
    if (props.kind === 'APPLY' && props.customerId) {
      const res = await axios.get('/api/v1/invoices', { params: { customer_id: props.customerId, limit: 'all', status: 'DUE' } })
      invoices.value = res.data.data
        .filter((i) => Number(i.due_amount) > 0 && i.status !== 'DRAFT')
        .map((i) => ({ id: i.id, due: Number(i.due_amount), label: `${i.invoice_number} (${(Number(i.due_amount) / 100).toFixed(2)})` }))
    }
  }
)

function onInvoice(id) {
  const inv = invoices.value.find((i) => i.id === id)
  if (inv) minor.value = Math.min(props.balance, inv.due)
}

async function save() {
  error.value = ''
  if (props.kind === 'APPLY' && !form.invoice_id) {
    error.value = 'required'
    return
  }
  saving.value = true
  try {
    await store.settle({
      source_type: props.sourceType,
      source_id: props.sourceId,
      kind: props.kind,
      invoice_id: props.kind === 'APPLY' ? form.invoice_id : null,
      amount: minor.value,
      settle_date: form.settle_date,
      payment_method_id: props.kind === 'APPLY' ? null : form.payment_method_id,
      reference: form.reference || null,
    })
    emit('saved')
    emit('close')
  } catch (e) {
    /* toast shown by the store */
  } finally {
    saving.value = false
  }
}
</script>
