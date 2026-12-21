<template>
  <BasePage>
    <BasePageHeader :title="$t('navigation.payments_paid')">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem :title="$t('general.home')" to="/admin/dashboard" />
        <BaseBreadcrumbItem :title="$t('navigation.payments_paid')" to="#" active />
      </BaseBreadcrumb>
      <template #actions>
        <router-link to="/admin/purchases/payments/create">
          <BaseButton variant="primary">
            <template #left="slotProps"><BaseIcon name="PlusIcon" :class="slotProps.class" /></template>
            {{ $t('purchases.new_payment') }}
          </BaseButton>
        </router-link>
      </template>
    </BasePageHeader>

    <ModuleLockedState v-if="lock" :lock="lock" class="mt-6" />
    <template v-else>
      <div class="grid grid-cols-1 gap-4 mt-5 md:grid-cols-3">
        <BaseInputGroup :label="$t('general.search')">
          <BaseInput v-model="filters.search" type="text" :placeholder="$t('general.search')" />
        </BaseInputGroup>
      </div>

      <BaseEmptyPlaceholder v-show="total === 0 && !filters.search" :title="$t('payments.no_payments')" :description="$t('purchases.list_of_payments')">
        <template #actions>
          <BaseButton variant="primary-outline" @click="$router.push('/admin/purchases/payments/create')">{{ $t('purchases.new_payment') }}</BaseButton>
        </template>
      </BaseEmptyPlaceholder>

      <div v-show="!(total === 0 && !filters.search)" class="relative mt-5 table-container">
        <BaseTable ref="tableComponent" :data="fetchData" :columns="columns">
          <template #cell-payment_date="{ row }">{{ row.data.formatted_payment_date }}</template>
          <template #cell-vendor="{ row }">{{ row.data.vendor ? row.data.vendor.name : '-' }}</template>
          <template #cell-bill="{ row }">
            <router-link v-if="row.data.bill" :to="`/admin/purchases/bills/${row.data.bill.id}/view`" class="text-primary-500">{{ row.data.bill.bill_number }}</router-link>
          </template>
          <template #cell-method="{ row }">{{ row.data.payment_method ? row.data.payment_method.name : '-' }}</template>
          <template #cell-amount="{ row }"><BaseFormatMoney :amount="row.data.amount" :currency="row.data.currency" /></template>
          <template #cell-actions="{ row }">
            <BaseDropdown>
              <template #activator><BaseIcon name="DotsHorizontalIcon" class="h-5 text-gray-500" /></template>
              <router-link :to="`/admin/purchases/payments/${row.data.id}/edit`">
                <BaseDropdownItem><BaseIcon name="PencilIcon" class="w-5 h-5 mr-3 text-gray-400" />{{ $t('general.edit') }}</BaseDropdownItem>
              </router-link>
              <BaseDropdownItem @click="removePayment(row.data)">
                <BaseIcon name="TrashIcon" class="w-5 h-5 mr-3 text-gray-400" />{{ $t('general.delete') }}
              </BaseDropdownItem>
            </BaseDropdown>
          </template>
        </BaseTable>
      </div>
    </template>
  </BasePage>
</template>

<script setup>
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { debouncedWatch } from '@vueuse/core'
import { usePurchaseStore } from '@/scripts/admin/stores/purchases'
import { useDialogStore } from '@/scripts/stores/dialog'
import { handleError } from '@/scripts/helpers/error-handling'
import { getModuleLock } from '@/scripts/helpers/module-locked'
import ModuleLockedState from '@/scripts/components/ModuleLockedState.vue'

const { t } = useI18n()
const store = usePurchaseStore()
const dialogStore = useDialogStore()
const tableComponent = ref(null)
const total = ref(null)
const lock = ref(null)
const filters = reactive({ search: '' })

const columns = computed(() => [
  { key: 'payment_date', label: t('payments.date'), thClass: 'extra', tdClass: 'font-medium text-gray-900' },
  { key: 'payment_number', label: t('payments.payment_number') },
  { key: 'vendor', label: t('purchases.vendor'), sortable: false },
  { key: 'bill', label: t('purchases.bill'), sortable: false },
  { key: 'method', label: t('payments.payment_mode'), sortable: false },
  { key: 'amount', label: t('payments.amount') },
  { key: 'actions', sortable: false, tdClass: 'text-right text-sm font-medium' },
])

debouncedWatch(filters, () => tableComponent.value && tableComponent.value.refresh(), { debounce: 400 })

async function fetchData({ page, sort }) {
  try {
    const response = await store.list('bill-payments', { ...filters, orderByField: sort.fieldName || 'payment_date', orderBy: sort.order || 'desc', page })
    total.value = response.data.meta.payment_total_count
    return {
      data: response.data.data,
      pagination: { totalPages: response.data.meta.last_page, currentPage: page, totalCount: response.data.meta.total, limit: 10 },
    }
  } catch (err) {
    lock.value = getModuleLock(err)
    if (!lock.value) handleError(err)
    return { data: [], pagination: { totalPages: 1, currentPage: 1, totalCount: 0, limit: 10 } }
  }
}

function removePayment(p) {
  dialogStore
    .openDialog({ title: t('general.are_you_sure'), message: t('payments.confirm_delete'), yesLabel: t('general.ok'), noLabel: t('general.cancel'), variant: 'danger', size: 'lg', hideNoButton: false })
    .then(async (res) => {
      if (!res) return
      try {
        await store.remove('bill-payments', p.id)
        tableComponent.value && tableComponent.value.refresh()
      } catch (e) { /* toast shown */ }
    })
}
</script>
