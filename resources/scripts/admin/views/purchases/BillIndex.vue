<template>
  <BasePage>
    <BasePageHeader :title="$t('navigation.bill_pay')">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem :title="$t('general.home')" to="/admin/dashboard" />
        <BaseBreadcrumbItem :title="$t('navigation.bill_pay')" to="#" active />
      </BaseBreadcrumb>
      <template #actions>
        <router-link to="/admin/purchases/bills/create">
          <BaseButton variant="primary">
            <template #left="slotProps">
              <BaseIcon name="PlusIcon" :class="slotProps.class" />
            </template>
            {{ $t('purchases.new_bill') }}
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
        <BaseInputGroup :label="$t('general.from_date')">
          <BaseDatePicker v-model="filters.from_date" :calendar-button="true" calendar-button-icon="calendar" />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('general.to_date')">
          <BaseDatePicker v-model="filters.to_date" :calendar-button="true" calendar-button-icon="calendar" />
        </BaseInputGroup>
      </div>

      <BaseEmptyPlaceholder
        v-show="showEmptyScreen"
        :title="$t('purchases.no_bills')"
        :description="$t('purchases.list_of_bills')"
      >
        <template #actions>
          <BaseButton variant="primary-outline" @click="$router.push('/admin/purchases/bills/create')">
            {{ $t('purchases.new_bill') }}
          </BaseButton>
        </template>
      </BaseEmptyPlaceholder>

      <div v-show="!showEmptyScreen" class="relative mt-5 table-container">
        <BaseTabGroup class="-mb-5" @change="setStatusFilter">
          <BaseTab :title="$t('general.all')" filter="" />
          <BaseTab :title="$t('general.draft')" filter="DRAFT" />
          <BaseTab :title="$t('purchases.received')" filter="RECEIVED" />
          <BaseTab :title="$t('general.due')" filter="DUE" />
          <BaseTab :title="$t('invoices.overdue')" filter="OVERDUE" />
          <BaseTab :title="$t('invoices.paid')" filter="PAID" />
        </BaseTabGroup>

        <BaseTable ref="tableComponent" :data="fetchData" :columns="columns" class="mt-10">
          <template #cell-bill_date="{ row }">{{ row.data.formatted_bill_date }}</template>
          <template #cell-bill_number="{ row }">
            <router-link :to="`/admin/purchases/bills/${row.data.id}/view`" class="font-medium text-primary-500">
              {{ row.data.bill_number }}
            </router-link>
            <div v-if="row.data.vendor_bill_number" class="text-xs text-gray-500">{{ row.data.vendor_bill_number }}</div>
          </template>
          <template #cell-vendor="{ row }">
            <BaseText :text="row.data.vendor ? row.data.vendor.name : '-'" :length="30" />
          </template>
          <template #cell-status="{ row }">
            <PurchaseStatusBadge :status="row.data.status" :paid-status="row.data.paid_status" :overdue="row.data.overdue" />
          </template>
          <template #cell-due_amount="{ row }">
            <BaseFormatMoney :amount="row.data.due_amount" :currency="row.data.currency" />
          </template>
          <template #cell-total="{ row }">
            <BaseFormatMoney :amount="row.data.total" :currency="row.data.currency" />
          </template>
          <template #cell-actions="{ row }">
            <BaseDropdown>
              <template #activator>
                <BaseIcon name="DotsHorizontalIcon" class="h-5 text-gray-500" />
              </template>
              <router-link :to="`/admin/purchases/bills/${row.data.id}/view`">
                <BaseDropdownItem><BaseIcon name="EyeIcon" class="w-5 h-5 mr-3 text-gray-400" />{{ $t('general.view') }}</BaseDropdownItem>
              </router-link>
              <router-link :to="`/admin/purchases/bills/${row.data.id}/edit`">
                <BaseDropdownItem><BaseIcon name="PencilIcon" class="w-5 h-5 mr-3 text-gray-400" />{{ $t('general.edit') }}</BaseDropdownItem>
              </router-link>
              <BaseDropdownItem v-if="row.data.status === 'DRAFT'" @click="receive(row.data)">
                <BaseIcon name="CheckCircleIcon" class="w-5 h-5 mr-3 text-gray-400" />{{ $t('purchases.mark_received') }}
              </BaseDropdownItem>
              <router-link v-if="row.data.status !== 'DRAFT' && row.data.due_amount > 0" :to="`/admin/purchases/payments/create?bill_id=${row.data.id}`">
                <BaseDropdownItem><BaseIcon name="CreditCardIcon" class="w-5 h-5 mr-3 text-gray-400" />{{ $t('purchases.record_payment') }}</BaseDropdownItem>
              </router-link>
              <BaseDropdownItem @click="cloneBill(row.data)">
                <BaseIcon name="DocumentDuplicateIcon" class="w-5 h-5 mr-3 text-gray-400" />{{ $t('invoices.clone_invoice') }}
              </BaseDropdownItem>
              <BaseDropdownItem @click="removeBill(row.data)">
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
import { useRouter } from 'vue-router'
import { debouncedWatch } from '@vueuse/core'
import { usePurchaseStore } from '@/scripts/admin/stores/purchases'
import { useDialogStore } from '@/scripts/stores/dialog'
import { useNotificationStore } from '@/scripts/stores/notification'
import { handleError } from '@/scripts/helpers/error-handling'
import { getModuleLock } from '@/scripts/helpers/module-locked'
import ModuleLockedState from '@/scripts/components/ModuleLockedState.vue'
import PurchaseStatusBadge from '@/scripts/admin/components/PurchaseStatusBadge.vue'

const { t } = useI18n()
const router = useRouter()
const store = usePurchaseStore()
const dialogStore = useDialogStore()
const notificationStore = useNotificationStore()

const tableComponent = ref(null)
const total = ref(null)
const lock = ref(null)
const filters = reactive({ search: '', from_date: '', to_date: '', status: '' })

const showEmptyScreen = computed(() => total.value === 0 && !filters.search && !filters.status && !filters.from_date)

const columns = computed(() => [
  { key: 'bill_date', label: t('purchases.bill_date'), thClass: 'extra', tdClass: 'font-medium text-gray-900' },
  { key: 'bill_number', label: t('purchases.bill_number'), tdClass: 'font-medium text-primary-500' },
  { key: 'vendor', label: t('purchases.vendor'), sortable: false },
  { key: 'status', label: t('estimates.status'), sortable: false },
  { key: 'due_amount', label: t('invoices.amount_due'), sortable: false },
  { key: 'total', label: t('invoices.total') },
  { key: 'actions', sortable: false, tdClass: 'text-right text-sm font-medium' },
])

debouncedWatch(filters, () => refresh(), { debounce: 400 })

function setStatusFilter(data) {
  filters.status = data.filter
}

function refresh() {
  tableComponent.value && tableComponent.value.refresh()
}

async function fetchData({ page, sort }) {
  try {
    const response = await store.list('bills', {
      ...filters,
      orderByField: sort.fieldName || 'bill_date',
      orderBy: sort.order || 'desc',
      page,
    })
    total.value = response.data.meta.bill_total_count
    return {
      data: response.data.data,
      pagination: {
        totalPages: response.data.meta.last_page,
        currentPage: page,
        totalCount: response.data.meta.total,
        limit: 10,
      },
    }
  } catch (err) {
    lock.value = getModuleLock(err)
    if (!lock.value) handleError(err)
    return { data: [], pagination: { totalPages: 1, currentPage: 1, totalCount: 0, limit: 10 } }
  }
}

async function receive(bill) {
  try {
    await store.action('bills', bill.id, 'receive')
    notificationStore.showNotification({ type: 'success', message: t('purchases.bill_received') })
    refresh()
  } catch (e) { /* toast shown */ }
}

async function cloneBill(bill) {
  try {
    const { data } = await store.action('bills', bill.id, 'clone')
    router.push(`/admin/purchases/bills/${data.data.id}/edit`)
  } catch (e) { /* toast shown */ }
}

function removeBill(bill) {
  dialogStore
    .openDialog({
      title: t('general.are_you_sure'),
      message: t('purchases.confirm_delete_bill'),
      yesLabel: t('general.ok'),
      noLabel: t('general.cancel'),
      variant: 'danger',
      size: 'lg',
      hideNoButton: false,
    })
    .then(async (res) => {
      if (!res) return
      try {
        await store.remove('bills', bill.id)
        refresh()
      } catch (e) { /* toast shown */ }
    })
}
</script>
