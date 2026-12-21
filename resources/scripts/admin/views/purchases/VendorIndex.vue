<template>
  <BasePage>
    <BasePageHeader :title="$t('navigation.vendors')">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem :title="$t('general.home')" to="/admin/dashboard" />
        <BaseBreadcrumbItem :title="$t('navigation.vendors')" to="#" active />
      </BaseBreadcrumb>

      <template #actions>
        <router-link to="/admin/purchases/ap-aging">
          <BaseButton variant="primary-outline" class="mr-3">
            {{ $t('purchases.ap_aging') }}
          </BaseButton>
        </router-link>
        <router-link to="/admin/purchases/vendors/create">
          <BaseButton variant="primary">
            <template #left="slotProps">
              <BaseIcon name="PlusIcon" :class="slotProps.class" />
            </template>
            {{ $t('purchases.new_vendor') }}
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
        <BaseInputGroup :label="$t('general.select_a_status')">
          <select v-model="filters.is_active" class="w-full text-sm border-gray-200 rounded-md">
            <option value="">{{ $t('general.all') }}</option>
            <option value="1">{{ $t('purchases.active') }}</option>
            <option value="0">{{ $t('purchases.inactive') }}</option>
          </select>
        </BaseInputGroup>
      </div>

      <BaseEmptyPlaceholder
        v-show="showEmptyScreen"
        :title="$t('purchases.no_vendors')"
        :description="$t('purchases.list_of_vendors')"
      >
        <template #actions>
          <BaseButton variant="primary-outline" @click="$router.push('/admin/purchases/vendors/create')">
            {{ $t('purchases.new_vendor') }}
          </BaseButton>
        </template>
      </BaseEmptyPlaceholder>

      <div v-show="!showEmptyScreen" class="relative mt-5 table-container">
        <BaseTable ref="tableComponent" :data="fetchData" :columns="columns">
          <template #cell-name="{ row }">
            <router-link :to="`/admin/purchases/vendors/${row.data.id}/view`" class="font-medium text-primary-500">
              {{ row.data.name }}
            </router-link>
            <div v-if="row.data.gstin" class="text-xs text-gray-500">{{ row.data.gstin }}</div>
          </template>
          <template #cell-contact="{ row }">
            <div>{{ row.data.phone || '-' }}</div>
            <div class="text-xs text-gray-500">{{ row.data.email || '' }}</div>
          </template>
          <template #cell-total_billed="{ row }">
            <BaseFormatMoney :amount="row.data.total_billed || 0" :currency="row.data.currency" />
          </template>
          <template #cell-due_amount="{ row }">
            <BaseFormatMoney :amount="row.data.due_amount || 0" :currency="row.data.currency" />
          </template>
          <template #cell-is_active="{ row }">
            <BaseBadge
              :bg-color="row.data.is_active ? '#D1FAE5' : '#E5E7EB'"
              :color="row.data.is_active ? '#065F46' : '#374151'"
            >
              {{ row.data.is_active ? $t('purchases.active') : $t('purchases.inactive') }}
            </BaseBadge>
          </template>
          <template #cell-actions="{ row }">
            <BaseDropdown>
              <template #activator>
                <BaseIcon name="DotsHorizontalIcon" class="h-5 text-gray-500" />
              </template>
              <router-link :to="`/admin/purchases/vendors/${row.data.id}/view`">
                <BaseDropdownItem>
                  <BaseIcon name="EyeIcon" class="w-5 h-5 mr-3 text-gray-400" />
                  {{ $t('general.view') }}
                </BaseDropdownItem>
              </router-link>
              <router-link :to="`/admin/purchases/vendors/${row.data.id}/edit`">
                <BaseDropdownItem>
                  <BaseIcon name="PencilIcon" class="w-5 h-5 mr-3 text-gray-400" />
                  {{ $t('general.edit') }}
                </BaseDropdownItem>
              </router-link>
              <BaseDropdownItem @click="removeVendor(row.data)">
                <BaseIcon name="TrashIcon" class="w-5 h-5 mr-3 text-gray-400" />
                {{ $t('general.delete') }}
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
import { useNotificationStore } from '@/scripts/stores/notification'
import { handleError } from '@/scripts/helpers/error-handling'
import { getModuleLock } from '@/scripts/helpers/module-locked'
import ModuleLockedState from '@/scripts/components/ModuleLockedState.vue'

const { t } = useI18n()
const store = usePurchaseStore()
const dialogStore = useDialogStore()
const notificationStore = useNotificationStore()

const tableComponent = ref(null)
const total = ref(null)
const lock = ref(null)
const filters = reactive({ search: '', is_active: '' })

const showEmptyScreen = computed(() => total.value === 0 && !filters.search && filters.is_active === '')

const columns = computed(() => [
  { key: 'name', label: t('customers.display_name'), thClass: 'extra', tdClass: 'font-medium text-gray-900' },
  { key: 'contact', label: t('customers.contact_name'), sortable: false },
  { key: 'total_billed', label: t('purchases.total_billed'), sortable: false },
  { key: 'due_amount', label: t('purchases.amount_payable'), sortable: false },
  { key: 'is_active', label: t('estimates.status'), sortable: false },
  { key: 'actions', sortable: false, tdClass: 'text-right text-sm font-medium' },
])

debouncedWatch(filters, () => tableComponent.value && tableComponent.value.refresh(), { debounce: 400 })

async function fetchData({ page, sort }) {
  try {
    const response = await store.list('vendors', {
      ...filters,
      orderByField: sort.fieldName || 'name',
      orderBy: sort.order || 'asc',
      page,
    })
    total.value = response.data.meta.total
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

function removeVendor(vendor) {
  dialogStore
    .openDialog({
      title: t('general.are_you_sure'),
      message: t('purchases.confirm_delete_vendor'),
      yesLabel: t('general.ok'),
      noLabel: t('general.cancel'),
      variant: 'danger',
      size: 'lg',
      hideNoButton: false,
    })
    .then(async (res) => {
      if (!res) return
      try {
        await store.remove('vendors', vendor.id)
        notificationStore.showNotification({ type: 'success', message: t('purchases.vendor_deleted') })
        tableComponent.value && tableComponent.value.refresh()
      } catch (e) {
        /* handled */
      }
    })
}
</script>
