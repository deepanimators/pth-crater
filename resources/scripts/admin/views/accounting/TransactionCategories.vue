<template>
  <BasePage>
    <BasePageHeader :title="$t('banking.transaction_categories')">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem :title="$t('general.home')" to="/admin/dashboard" />
        <BaseBreadcrumbItem :title="$t('banking.transaction_categories')" to="#" active />
      </BaseBreadcrumb>

      <template #actions>
        <BaseButton v-if="!gate" variant="primary" @click="tab === 'categories' ? openCategory(null) : openRule(null)">
          <template #left="slotProps">
            <BaseIcon name="PlusIcon" :class="slotProps.class" />
          </template>
          {{ tab === 'categories' ? $t('banking.new_category') : $t('banking.new_rule') }}
        </BaseButton>
      </template>
    </BasePageHeader>

    <AccountingGate :gate="gate">
      <div class="flex mt-6 border-b border-gray-200">
        <button
          v-for="name in ['categories', 'rules']"
          :key="name"
          type="button"
          class="px-5 py-2 -mb-px text-sm font-medium border-b-2"
          :class="tab === name ? 'border-primary-500 text-gray-900' : 'border-transparent text-gray-500 hover:text-gray-700'"
          @click="tab = name"
        >
          {{ $t(`banking.tab_${name}`) }}
        </button>
      </div>

      <!-- categories -->
      <div v-if="tab === 'categories'">
        <div class="w-full mt-5 sm:w-72">
          <BaseInput v-model="search" :placeholder="$t('banking.search_categories')">
            <template #left="slotProps">
              <BaseIcon name="SearchIcon" :class="slotProps.class" />
            </template>
          </BaseInput>
        </div>

        <AccTable class="mt-4" :columns="categoryColumns" :rows="filteredCategories" :loading="loading">
          <template #cell-code="{ row }"><span class="font-mono text-gray-600">{{ row.code }}</span></template>
          <template #cell-type="{ row }">
            <BaseBadge :bg-color="TYPE_STYLES[row.type].bg" :color="TYPE_STYLES[row.type].color" class="!normal-case !text-xs rounded">
              {{ $t(`accounting.types.${row.type}`) }}
            </BaseBadge>
          </template>
          <template #cell-actions="{ row }">
            <div v-if="!row.is_system" class="flex items-center justify-end space-x-3 text-gray-500">
              <button type="button" class="hover:text-primary-500" :title="$t('general.edit')" @click="openCategory(row)">
                <BaseIcon name="PencilIcon" class="w-5 h-5" />
              </button>
              <button type="button" class="hover:text-red-600" :title="$t('general.delete')" @click="removeCategory(row)">
                <BaseIcon name="TrashIcon" class="w-5 h-5" />
              </button>
            </div>
            <BaseIcon v-else name="LockClosedIcon" class="inline w-4 h-4 text-gray-400" />
          </template>
        </AccTable>
      </div>

      <!-- rules -->
      <div v-else>
        <p class="mt-5 text-sm text-gray-500">{{ $t('banking.rules_help') }}</p>

        <AccTable class="mt-4" :columns="ruleColumns" :rows="store.rules" :loading="loading" :empty-text="$t('banking.no_rules')">
          <template #cell-rule="{ row }">
            <span class="font-medium text-gray-900">{{ row.name }}</span>
            <span class="block text-xs text-gray-500">
              {{ $t(`banking.match_types.${row.match_type}`) }}: <code class="px-1 bg-gray-100 rounded">{{ row.pattern }}</code>
            </span>
          </template>
          <template #cell-direction="{ row }">{{ $t(`banking.directions.${row.direction}`) }}</template>
          <template #cell-account="{ row }">{{ row.account ? `${row.account.code} · ${row.account.name}` : '—' }}</template>
          <template #cell-is_active="{ row }">
            <BaseSwitch :model-value="row.is_active" @update:modelValue="toggleRule(row, $event)" />
          </template>
          <template #cell-actions="{ row }">
            <div class="flex items-center justify-end space-x-3 text-gray-500">
              <button type="button" class="hover:text-primary-500" :title="$t('general.edit')" @click="openRule(row)">
                <BaseIcon name="PencilIcon" class="w-5 h-5" />
              </button>
              <button type="button" class="hover:text-red-600" :title="$t('general.delete')" @click="removeRule(row)">
                <BaseIcon name="TrashIcon" class="w-5 h-5" />
              </button>
            </div>
          </template>
        </AccTable>
      </div>
    </AccountingGate>

    <CategoryFormModal :show="modals.category" :category="current" @close="modals.category = false" @saved="load" />
    <RuleFormModal :show="modals.rule" :rule="current" @close="modals.rule = false" @saved="load" />
  </BasePage>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useBankingStore } from '@/scripts/admin/stores/accounting/banking'
import { useDialogStore } from '@/scripts/stores/dialog'
import { TYPE_STYLES, notifyError, notifySuccess, useGate } from '@/scripts/helpers/accounting'
import AccTable from './components/AccTable.vue'
import AccountingGate from './components/AccountingGate.vue'
import CategoryFormModal from './components/CategoryFormModal.vue'
import RuleFormModal from './components/RuleFormModal.vue'

const { t } = useI18n()
const store = useBankingStore()
const dialogStore = useDialogStore()
const { gate, run } = useGate()

const tab = ref('categories')
const loading = ref(true)
const search = ref('')
const current = ref(null)
const modals = reactive({ category: false, rule: false })

const categoryColumns = computed(() => [
  { key: 'code', label: t('accounting.code') },
  { key: 'name', label: t('accounting.name') },
  { key: 'type', label: t('accounting.type') },
  { key: 'usage_count', label: t('banking.usage'), align: 'right' },
  { key: 'actions', label: '', align: 'right' },
])

const ruleColumns = computed(() => [
  { key: 'priority', label: t('banking.priority') },
  { key: 'rule', label: t('banking.rule') },
  { key: 'direction', label: t('banking.direction') },
  { key: 'account', label: t('banking.category') },
  { key: 'times_applied', label: t('banking.applied'), align: 'right' },
  { key: 'is_active', label: t('banking.rule_active') },
  { key: 'actions', label: '', align: 'right' },
])

const filteredCategories = computed(() => {
  const term = search.value.trim().toLowerCase()

  return store.categories.filter(
    (c) => !term || c.name.toLowerCase().includes(term) || c.code.toLowerCase().includes(term)
  )
})

async function load() {
  loading.value = true
  await run(async () => {
    await store.fetchCategories()
    await store.fetchRules()
  })
  loading.value = false
}

function openCategory(row) {
  current.value = row
  modals.category = true
}

function openRule(row) {
  current.value = row
  modals.rule = true
}

async function toggleRule(row, value) {
  try {
    await store.updateRule(row.id, { is_active: value })
    row.is_active = value
  } catch (err) {
    notifyError(err)
  }
}

function confirmDelete(message) {
  return dialogStore.openDialog({
    title: t('general.are_you_sure'),
    message,
    yesLabel: t('general.ok'),
    noLabel: t('general.cancel'),
    variant: 'danger',
    hideNoButton: false,
    size: 'lg',
  })
}

async function removeCategory(row) {
  if (!(await confirmDelete(t('banking.confirm_delete_category', { name: row.name })))) return

  try {
    await store.deleteCategory(row.id)
    notifySuccess(t('banking.category_deleted'))
    load()
  } catch (err) {
    notifyError(err)
  }
}

async function removeRule(row) {
  if (!(await confirmDelete(t('banking.confirm_delete_rule')))) return

  try {
    await store.deleteRule(row.id)
    notifySuccess(t('banking.rule_deleted'))
    load()
  } catch (err) {
    notifyError(err)
  }
}

onMounted(load)
</script>
