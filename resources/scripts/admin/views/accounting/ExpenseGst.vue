<template>
  <BasePage>
    <BasePageHeader :title="$t('accounting.expense_gst')">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem :title="$t('general.home')" to="/admin/dashboard" />
        <BaseBreadcrumbItem :title="$t('accounting.expense_gst')" to="#" active />
      </BaseBreadcrumb>
    </BasePageHeader>

    <ModuleLockedState v-if="lock" :lock="lock" class="mt-6" />
    <template v-else>
      <p class="mt-3 text-sm text-gray-600">{{ $t('accounting.notes.expense_gst_help') }}</p>

      <div class="mt-5 overflow-x-auto bg-white rounded-md shadow">
        <table class="min-w-full text-sm">
          <thead class="text-left text-gray-500 bg-gray-50">
            <tr>
              <th class="px-4 py-2">{{ $t('expenses.date') }}</th>
              <th class="px-4 py-2">{{ $t('expenses.category') }}</th>
              <th class="px-4 py-2 text-right">{{ $t('expenses.amount') }}</th>
              <th class="px-4 py-2" />
            </tr>
          </thead>
          <tbody>
            <tr v-for="e in expenses" :key="e.id" class="border-t">
              <td class="px-4 py-2">{{ e.formatted_expense_date }}</td>
              <td class="px-4 py-2">{{ e.expense_category ? e.expense_category.name : '-' }}</td>
              <td class="px-4 py-2 text-right"><BaseFormatMoney :amount="e.amount" :currency="e.currency" /></td>
              <td class="px-4 py-2 text-right"><a class="cursor-pointer text-primary-500" @click="edit(e)">{{ $t('accounting.notes.set_gst') }}</a></td>
            </tr>
          </tbody>
        </table>
      </div>

      <BaseModal :show="modal.show" @close="modal.show = false">
        <template #header>
          <div class="flex justify-between w-full">
            {{ $t('accounting.expense_gst') }}
            <BaseIcon name="XIcon" class="w-6 h-6 text-gray-500 cursor-pointer" @click="modal.show = false" />
          </div>
        </template>
        <div class="p-6">
          <BaseInputGroup :label="$t('items.taxes')">
            <BaseMultiselect v-model="modal.taxIds" :options="taxTypeStore.taxTypes" value-prop="id" label="name" track-by="name" mode="tags" searchable />
          </BaseInputGroup>
          <div class="flex items-center mt-4">
            <BaseSwitch v-model="modal.itc" />
            <span class="ml-3 text-sm text-gray-700">{{ $t('purchases.itc_eligible') }}</span>
          </div>
          <p v-if="modal.result" class="mt-4 text-sm text-gray-600">
            {{ $t('accounting.notes.net') }}: <BaseFormatMoney :amount="modal.result.net" :currency="modal.currency" /> ·
            GST: <BaseFormatMoney :amount="modal.result.gst" :currency="modal.currency" />
          </p>
        </div>
        <div class="flex justify-end p-4 border-t border-gray-200">
          <BaseButton variant="primary-outline" class="mr-3" @click="modal.show = false">{{ $t('general.cancel') }}</BaseButton>
          <BaseButton :loading="saving" variant="primary" @click="save">{{ $t('general.save') }}</BaseButton>
        </div>
      </BaseModal>
    </template>
  </BasePage>
</template>

<script setup>
import { onMounted, reactive, ref } from 'vue'
import axios from 'axios'
import { useSalesNoteStore } from '@/scripts/admin/stores/sales-notes'
import { useTaxTypeStore } from '@/scripts/admin/stores/tax-type'
import { handleError } from '@/scripts/helpers/error-handling'
import { getModuleLock } from '@/scripts/helpers/module-locked'
import ModuleLockedState from '@/scripts/components/ModuleLockedState.vue'

const store = useSalesNoteStore()
const taxTypeStore = useTaxTypeStore()
const expenses = ref([])
const lock = ref(null)
const saving = ref(false)
const modal = reactive({ show: false, id: null, taxIds: [], itc: true, result: null, currency: null })

onMounted(async () => {
  try {
    await taxTypeStore.fetchTaxTypes({ limit: 'all' })
    const res = await axios.get('/api/v1/expenses', { params: { limit: 50, orderByField: 'expense_date', orderBy: 'desc' } })
    expenses.value = res.data.data
  } catch (err) {
    lock.value = getModuleLock(err)
    if (!lock.value) handleError(err)
  }
})

async function edit(e) {
  modal.id = e.id
  modal.currency = e.currency
  try {
    const { data } = await store.expenseGst(e.id)
    modal.result = data.data.taxes.length ? data.data : null
    modal.taxIds = data.data.taxes.map((t) => t.tax_type_id)
    modal.itc = data.data.taxes.length ? data.data.taxes.every((t) => t.itc_eligible) : true
    modal.show = true
  } catch (err) {
    lock.value = getModuleLock(err)
  }
}

async function save() {
  saving.value = true
  try {
    const { data } = await store.saveExpenseGst(modal.id, modal.taxIds.map((id) => ({ tax_type_id: id, itc_eligible: modal.itc })))
    modal.result = data.data
    modal.show = false
  } catch (e) {
    /* toast shown by the store */
  } finally {
    saving.value = false
  }
}
</script>
