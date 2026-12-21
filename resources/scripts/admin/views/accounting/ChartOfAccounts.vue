<template>
  <BasePage>
    <BasePageHeader :title="$t('accounting.chart_of_accounts')">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem :title="$t('general.home')" to="/admin/dashboard" />
        <BaseBreadcrumbItem :title="$t('accounting.chart_of_accounts')" to="#" active />
      </BaseBreadcrumb>

      <template #actions>
        <BaseButton v-if="!gate" variant="primary" @click="openCreate(null)">
          <template #left="slotProps">
            <BaseIcon name="PlusIcon" :class="slotProps.class" />
          </template>
          {{ $t('accounting.new_account') }}
        </BaseButton>
      </template>
    </BasePageHeader>

    <AccountingGate :gate="gate">
      <div class="flex flex-wrap items-center gap-3 mt-6">
        <div class="w-full sm:w-72">
          <BaseInput v-model="search" :placeholder="$t('accounting.search_accounts')">
            <template #left="slotProps">
              <BaseIcon name="SearchIcon" :class="slotProps.class" />
            </template>
          </BaseInput>
        </div>

        <div class="flex flex-wrap gap-2">
          <button
            v-for="opt in typeFilters"
            :key="opt.value"
            type="button"
            class="px-3 py-1 text-xs font-medium border border-solid rounded-full"
            :class="
              typeFilter === opt.value
                ? 'bg-primary-500 border-primary-500 text-white'
                : 'bg-white border-gray-300 text-gray-600 hover:bg-gray-50'
            "
            @click="typeFilter = opt.value"
          >
            {{ opt.label }}
          </button>
        </div>

        <BaseSwitch v-model="showInactive" :label-right="$t('accounting.show_inactive')" class="ml-auto" />
      </div>

      <AccTable
        class="mt-4"
        :columns="columns"
        :rows="rows"
        :loading="loading"
        :row-class="(r) => (r.is_active ? '' : 'opacity-60')"
      >
        <template #cell-code="{ row }">
          <span class="font-mono text-gray-600">{{ row.code }}</span>
        </template>

        <template #cell-name="{ row }">
          <span class="inline-flex items-center" :style="indent(row)">
            <button
              v-if="row.children && row.children.length && !filtering"
              type="button"
              class="mr-1 text-gray-400 hover:text-gray-600"
              @click="toggle(row.id)"
            >
              <BaseIcon :name="collapsed[row.id] ? 'ChevronRightIcon' : 'ChevronDownIcon'" class="w-4 h-4" />
            </button>
            <span v-else-if="!filtering" class="inline-block w-5" />

            <span :class="row.children && row.children.length ? 'font-semibold text-gray-900' : ''">
              {{ row.name }}
            </span>

            <BaseIcon
              v-if="row.is_system"
              name="LockClosedIcon"
              class="w-4 h-4 ml-2 text-gray-400"
              :title="$t('accounting.system_account')"
            />
            <span
              v-if="!row.is_active"
              class="px-2 ml-2 text-xs text-gray-500 bg-gray-100 rounded"
            >
              {{ $t('accounting.inactive') }}
            </span>
          </span>
        </template>

        <template #cell-type="{ row }">
          <BaseBadge
            :bg-color="TYPE_STYLES[row.type].bg"
            :color="TYPE_STYLES[row.type].color"
            class="!normal-case !text-xs rounded"
          >
            {{ $t(`accounting.types.${row.type}`) }}
          </BaseBadge>
        </template>

        <template #cell-balance="{ row }">
          <span :class="row.balance < 0 ? 'text-red-600' : ''">{{ formatMinor(row.balance) }}</span>
        </template>

        <template #cell-actions="{ row }">
          <div class="flex items-center justify-end space-x-3 text-gray-500">
            <button type="button" :title="$t('general.edit')" class="hover:text-primary-500" @click="openEdit(row)">
              <BaseIcon name="PencilIcon" class="w-5 h-5" />
            </button>
            <button type="button" :title="$t('accounting.add_sub_account')" class="hover:text-primary-500" @click="openCreate(row)">
              <BaseIcon name="PlusCircleIcon" class="w-5 h-5" />
            </button>
            <button
              v-if="!row.is_system"
              type="button"
              :title="row.is_active ? $t('accounting.deactivate') : $t('accounting.activate')"
              class="hover:text-primary-500"
              @click="toggleActive(row)"
            >
              <BaseIcon :name="row.is_active ? 'BanIcon' : 'CheckCircleIcon'" class="w-5 h-5" />
            </button>
            <button
              v-if="!row.is_system"
              type="button"
              :title="$t('general.delete')"
              class="hover:text-red-600"
              @click="remove(row)"
            >
              <BaseIcon name="TrashIcon" class="w-5 h-5" />
            </button>
          </div>
        </template>
      </AccTable>
    </AccountingGate>

    <AccountFormModal
      :show="modal.show"
      :account="modal.account"
      :parent="modal.parent"
      @close="modal.show = false"
      @saved="load"
    />
  </BasePage>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAccountingStore } from '@/scripts/admin/stores/accounting/accounting'
import { useDialogStore } from '@/scripts/stores/dialog'
import {
  ACCOUNT_TYPES,
  TYPE_STYLES,
  formatMinor,
  notifyError,
  notifySuccess,
  useGate,
} from '@/scripts/helpers/accounting'
import AccTable from './components/AccTable.vue'
import AccountingGate from './components/AccountingGate.vue'
import AccountFormModal from './components/AccountFormModal.vue'

const { t } = useI18n()
const store = useAccountingStore()
const dialogStore = useDialogStore()
const { gate, run } = useGate()

const loading = ref(true)
const search = ref('')
const typeFilter = ref('')
const showInactive = ref(false)
const collapsed = reactive({})
const modal = reactive({ show: false, account: null, parent: null })

const typeFilters = computed(() => [
  { value: '', label: t('accounting.all_types') },
  ...ACCOUNT_TYPES.map((value) => ({ value, label: t(`accounting.types.${value}`) })),
])

const columns = computed(() => [
  { key: 'code', label: t('accounting.code') },
  { key: 'name', label: t('accounting.name') },
  { key: 'type', label: t('accounting.type') },
  { key: 'balance', label: t('accounting.balance'), align: 'right' },
  { key: 'actions', label: '', align: 'right' },
])

const filtering = computed(() => !!search.value.trim() || !!typeFilter.value)

const rows = computed(() => {
  const out = []
  const term = search.value.trim().toLowerCase()

  const walk = (nodes, level) => {
    for (const n of nodes) {
      if (!showInactive.value && !n.is_active) continue

      if (filtering.value) {
        const hit =
          (!term || n.name.toLowerCase().includes(term) || n.code.toLowerCase().includes(term)) &&
          (!typeFilter.value || n.type === typeFilter.value)

        if (hit) out.push({ ...n, level: 0 })
        walk(n.children || [], 0)
      } else {
        out.push({ ...n, level })
        if (n.children && n.children.length && !collapsed[n.id]) walk(n.children, level + 1)
      }
    }
  }

  walk(store.tree, 0)

  return out
})

const indent = (row) => ({ paddingLeft: `${(row.level || 0) * 1.25}rem` })
const toggle = (id) => (collapsed[id] = !collapsed[id])

async function load() {
  loading.value = true
  await run(() => store.fetchTree())
  loading.value = false
}

function openCreate(parent) {
  modal.account = null
  modal.parent = parent
  modal.show = true
}

function openEdit(row) {
  modal.account = row
  modal.parent = null
  modal.show = true
}

async function toggleActive(row) {
  try {
    await store.updateAccount(row.id, { is_active: !row.is_active })
    notifySuccess(t('accounting.account_saved'))
    load()
  } catch (err) {
    notifyError(err)
  }
}

function remove(row) {
  dialogStore
    .openDialog({
      title: t('general.are_you_sure'),
      message: t('accounting.confirm_delete_account', { name: row.name }),
      yesLabel: t('general.ok'),
      noLabel: t('general.cancel'),
      variant: 'danger',
      hideNoButton: false,
      size: 'lg',
    })
    .then(async (confirmed) => {
      if (!confirmed) return

      try {
        await store.deleteAccount(row.id)
        notifySuccess(t('accounting.account_deleted'))
        load()
      } catch (err) {
        notifyError(err)
      }
    })
}

onMounted(load)
</script>
