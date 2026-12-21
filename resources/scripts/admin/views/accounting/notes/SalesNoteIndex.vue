<template>
  <BasePage>
    <BasePageHeader :title="$t(`accounting.notes.${kindKey}s`)">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem :title="$t('general.home')" to="/admin/dashboard" />
        <BaseBreadcrumbItem :title="$t(`accounting.notes.${kindKey}s`)" to="#" active />
      </BaseBreadcrumb>
      <template #actions>
        <router-link :to="`/admin/accounting/${kindKey}-notes/create`">
          <BaseButton variant="primary">
            <template #left="slotProps"><BaseIcon name="PlusIcon" :class="slotProps.class" /></template>
            {{ $t(`accounting.notes.new_${kindKey}`) }}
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

      <BaseEmptyPlaceholder v-show="total === 0 && !filters.search" :title="$t(`accounting.notes.no_${kindKey}s`)" :description="$t('accounting.notes.list_description')">
        <template #actions>
          <BaseButton variant="primary-outline" @click="$router.push(`/admin/accounting/${kindKey}-notes/create`)">{{ $t(`accounting.notes.new_${kindKey}`) }}</BaseButton>
        </template>
      </BaseEmptyPlaceholder>

      <div v-show="!(total === 0 && !filters.search)" class="relative mt-5 table-container">
        <BaseTable ref="tableComponent" :data="fetchData" :columns="columns">
          <template #cell-note_date="{ row }">{{ row.data.formatted_note_date }}</template>
          <template #cell-note_number="{ row }">
            <router-link :to="`/admin/accounting/sales-notes/${row.data.id}/view`" class="font-medium text-primary-500">{{ row.data.note_number }}</router-link>
          </template>
          <template #cell-customer="{ row }">{{ row.data.customer ? row.data.customer.name : '-' }}</template>
          <template #cell-invoice="{ row }">{{ row.data.original_invoice_number || '-' }}</template>
          <template #cell-total="{ row }"><BaseFormatMoney :amount="row.data.total" :currency="row.data.currency" /></template>
          <template #cell-balance="{ row }"><BaseFormatMoney :amount="row.data.balance" :currency="row.data.currency" /></template>
          <template #cell-status="{ row }">{{ $t(`accounting.notes.status.${row.data.status}`) }}</template>
          <template #cell-actions="{ row }">
            <BaseDropdown>
              <template #activator><BaseIcon name="DotsHorizontalIcon" class="h-5 text-gray-500" /></template>
              <router-link :to="`/admin/accounting/sales-notes/${row.data.id}/view`">
                <BaseDropdownItem><BaseIcon name="EyeIcon" class="w-5 h-5 mr-3 text-gray-400" />{{ $t('general.view') }}</BaseDropdownItem>
              </router-link>
              <BaseDropdownItem @click="remove(row.data)">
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
import { computed, reactive, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { debouncedWatch } from '@vueuse/core'
import { useSalesNoteStore } from '@/scripts/admin/stores/sales-notes'
import { useDialogStore } from '@/scripts/stores/dialog'
import { handleError } from '@/scripts/helpers/error-handling'
import { getModuleLock } from '@/scripts/helpers/module-locked'
import ModuleLockedState from '@/scripts/components/ModuleLockedState.vue'

const { t } = useI18n()
const route = useRoute()
const store = useSalesNoteStore()
const dialogStore = useDialogStore()
const tableComponent = ref(null)
const total = ref(null)
const lock = ref(null)
const filters = reactive({ search: '' })

// route meta.noteType: 'credit' | 'debit'
const kindKey = computed(() => (route.meta.noteType === 'debit' ? 'debit' : 'credit'))

const columns = computed(() => [
  { key: 'note_date', label: t('accounting.notes.date'), thClass: 'extra', tdClass: 'font-medium text-gray-900' },
  { key: 'note_number', label: t('accounting.notes.number') },
  { key: 'customer', label: t('customers.customer'), sortable: false },
  { key: 'invoice', label: t('accounting.notes.invoice'), sortable: false },
  { key: 'total', label: t('invoices.total') },
  { key: 'balance', label: t('accounting.notes.balance') },
  { key: 'status', label: t('accounting.notes.status_label'), sortable: false },
  { key: 'actions', sortable: false, tdClass: 'text-right text-sm font-medium' },
])

debouncedWatch(filters, () => tableComponent.value && tableComponent.value.refresh(), { debounce: 400 })
watch(kindKey, () => tableComponent.value && tableComponent.value.refresh())

async function fetchData({ page, sort }) {
  try {
    const response = await store.list({
      ...filters,
      note_type: kindKey.value.toUpperCase(),
      orderByField: sort.fieldName || 'note_date',
      orderBy: sort.order || 'desc',
      page,
    })
    total.value = response.data.meta[`${kindKey.value}_note_count`]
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

function remove(note) {
  dialogStore
    .openDialog({ title: t('general.are_you_sure'), message: t('accounting.notes.confirm_delete'), yesLabel: t('general.ok'), noLabel: t('general.cancel'), variant: 'danger', size: 'lg', hideNoButton: false })
    .then(async (res) => {
      if (!res) return
      try {
        await store.remove(note.id)
        tableComponent.value && tableComponent.value.refresh()
      } catch (e) { /* toast shown */ }
    })
}
</script>
