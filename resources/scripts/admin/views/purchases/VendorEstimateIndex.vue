<template>
  <BasePage>
    <BasePageHeader :title="$t('navigation.estimates_received')">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem :title="$t('general.home')" to="/admin/dashboard" />
        <BaseBreadcrumbItem :title="$t('navigation.estimates_received')" to="#" active />
      </BaseBreadcrumb>
      <template #actions>
        <router-link to="/admin/purchases/estimates/create">
          <BaseButton variant="primary">
            <template #left="slotProps"><BaseIcon name="PlusIcon" :class="slotProps.class" /></template>
            {{ $t('purchases.new_estimate') }}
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
        <BaseInputGroup :label="$t('estimates.status')">
          <select v-model="filters.status" class="w-full text-sm border-gray-200 rounded-md">
            <option value="">{{ $t('general.all') }}</option>
            <option v-for="s in statuses" :key="s" :value="s">{{ s }}</option>
          </select>
        </BaseInputGroup>
      </div>

      <BaseEmptyPlaceholder v-show="total === 0 && !filters.search && !filters.status" :title="$t('purchases.no_estimates')" :description="$t('purchases.list_of_estimates')">
        <template #actions>
          <BaseButton variant="primary-outline" @click="$router.push('/admin/purchases/estimates/create')">{{ $t('purchases.new_estimate') }}</BaseButton>
        </template>
      </BaseEmptyPlaceholder>

      <div v-show="!(total === 0 && !filters.search && !filters.status)" class="relative mt-5 table-container">
        <BaseTable ref="tableComponent" :data="fetchData" :columns="columns">
          <template #cell-estimate_date="{ row }">{{ row.data.formatted_estimate_date }}</template>
          <template #cell-estimate_number="{ row }">
            <router-link :to="`/admin/purchases/estimates/${row.data.id}/edit`" class="font-medium text-primary-500">{{ row.data.estimate_number }}</router-link>
          </template>
          <template #cell-vendor="{ row }">{{ row.data.vendor ? row.data.vendor.name : '-' }}</template>
          <template #cell-status="{ row }"><PurchaseStatusBadge :status="row.data.status" /></template>
          <template #cell-total="{ row }"><BaseFormatMoney :amount="row.data.total" :currency="row.data.currency" /></template>
          <template #cell-actions="{ row }">
            <BaseDropdown>
              <template #activator><BaseIcon name="DotsHorizontalIcon" class="h-5 text-gray-500" /></template>
              <router-link :to="`/admin/purchases/estimates/${row.data.id}/edit`">
                <BaseDropdownItem><BaseIcon name="PencilIcon" class="w-5 h-5 mr-3 text-gray-400" />{{ $t('general.edit') }}</BaseDropdownItem>
              </router-link>
              <BaseDropdownItem v-if="row.data.status !== 'CONVERTED'" @click="convert(row.data)">
                <BaseIcon name="SwitchHorizontalIcon" class="w-5 h-5 mr-3 text-gray-400" />{{ $t('purchases.convert_to_bill') }}
              </BaseDropdownItem>
              <BaseDropdownItem @click="removeEstimate(row.data)">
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
const statuses = ['DRAFT', 'RECEIVED', 'ACCEPTED', 'REJECTED', 'CONVERTED']
const filters = reactive({ search: '', status: '' })

const columns = computed(() => [
  { key: 'estimate_date', label: t('estimates.date'), thClass: 'extra', tdClass: 'font-medium text-gray-900' },
  { key: 'estimate_number', label: t('estimates.number') },
  { key: 'vendor', label: t('purchases.vendor'), sortable: false },
  { key: 'status', label: t('estimates.status'), sortable: false },
  { key: 'total', label: t('estimates.total') },
  { key: 'actions', sortable: false, tdClass: 'text-right text-sm font-medium' },
])

debouncedWatch(filters, () => refresh(), { debounce: 400 })
function refresh() { tableComponent.value && tableComponent.value.refresh() }

async function fetchData({ page, sort }) {
  try {
    const response = await store.list('vendor-estimates', { ...filters, orderByField: sort.fieldName || 'sequence_number', orderBy: sort.order || 'desc', page })
    total.value = response.data.meta.estimate_total_count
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

async function convert(est) {
  try {
    const { data } = await store.action('vendor-estimates', est.id, 'convert')
    notificationStore.showNotification({ type: 'success', message: t('purchases.converted_message') })
    router.push(`/admin/purchases/bills/${data.data.id}/edit`)
  } catch (e) { /* toast shown */ }
}

function removeEstimate(est) {
  dialogStore
    .openDialog({ title: t('general.are_you_sure'), message: t('estimates.confirm_delete'), yesLabel: t('general.ok'), noLabel: t('general.cancel'), variant: 'danger', size: 'lg', hideNoButton: false })
    .then(async (res) => {
      if (!res) return
      try { await store.remove('vendor-estimates', est.id); refresh() } catch (e) { /* toast shown */ }
    })
}
</script>
