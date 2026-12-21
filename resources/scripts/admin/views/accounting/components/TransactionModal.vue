<template>
  <BaseModal :show="show" @close="$emit('close')">
    <template #header>
      <div class="flex justify-between w-full">
        {{ $t('banking.review_transaction') }}
        <BaseIcon name="XIcon" class="w-6 h-6 text-gray-500 cursor-pointer" @click="$emit('close')" />
      </div>
    </template>

    <div v-if="!txn" class="p-10 text-center">
      <BaseSpinner class="inline w-6 h-6 text-primary-500" />
    </div>

    <div v-else class="p-6">
      <div class="flex items-start justify-between p-4 bg-gray-50 rounded-md">
        <div class="min-w-0">
          <p class="text-sm font-medium text-gray-900 break-words">{{ txn.description }}</p>
          <p class="text-xs text-gray-500">{{ formatDate(txn.txn_date) }} · {{ txn.bank_account && txn.bank_account.name }}</p>
        </div>
        <p class="ml-4 text-lg font-semibold whitespace-nowrap" :class="txn.amount >= 0 ? 'text-green-600' : 'text-red-600'">
          {{ txn.amount >= 0 ? '+' : '' }}{{ formatMinor(txn.amount) }}
        </p>
      </div>

      <div class="flex mt-5 border-b border-gray-200">
        <button
          v-for="tab in tabs"
          :key="tab"
          type="button"
          class="px-4 py-2 -mb-px text-sm font-medium border-b-2"
          :class="active === tab ? 'border-primary-500 text-gray-900' : 'border-transparent text-gray-500 hover:text-gray-700'"
          @click="active = tab"
        >
          {{ $t(`banking.tab_${tab}`) }}
        </button>
      </div>

      <!-- categorize -->
      <form v-if="active === 'categorize'" class="mt-5" @submit.prevent="categorize">
        <div v-if="txn.suggested_account && !form.account_id" class="mb-3 text-sm text-gray-600">
          {{ $t('banking.suggestion') }}:
          <button type="button" class="font-medium text-primary-500" @click="form.account_id = txn.suggested_account.id">
            {{ txn.suggested_account.code }} · {{ txn.suggested_account.name }}
          </button>
          <span v-if="txn.confidence" class="ml-2 px-2 py-0.5 text-xs bg-yellow-100 text-yellow-800 rounded-full">
            {{ txn.confidence }}%
          </span>
          <span v-if="txn.suggestion_reason" class="block text-xs text-gray-400">{{ txn.suggestion_reason }}</span>
        </div>

        <BaseInputGroup :label="$t('banking.category')" required>
          <BaseMultiselect
            v-model="form.account_id"
            :options="categoryOptions"
            value-prop="id"
            label="display"
            track-by="display"
            searchable
            :can-deselect="false"
            :placeholder="$t('banking.select_category')"
          />
        </BaseInputGroup>

        <BaseInputGroup :label="$t('accounting.memo')" class="mt-4">
          <BaseInput v-model="form.memo" type="text" maxlength="255" />
        </BaseInputGroup>

        <div class="mt-4">
          <BaseCheckbox v-model="form.create_rule" :label="$t('banking.create_rule')" :description="$t('banking.create_rule_help')" />
        </div>

        <div class="flex justify-end mt-6">
          <BaseButton type="submit" variant="primary" :loading="busy" :disabled="busy || !form.account_id">
            {{ $t('banking.categorize') }}
          </BaseButton>
        </div>
      </form>

      <!-- match -->
      <div v-else class="mt-5">
        <p v-if="!candidates.length" class="text-sm text-gray-500">{{ $t('banking.no_candidates') }}</p>

        <ul v-else class="space-y-3">
          <li v-for="c in candidates" :key="`${c.type}-${c.id}`" class="flex items-start justify-between p-3 border border-gray-200 rounded-md">
            <div class="min-w-0 text-sm">
              <p class="font-medium text-gray-900">
                <span class="px-2 py-0.5 mr-2 text-xs text-blue-800 bg-blue-100 rounded">{{ $t(`accounting.sources.${c.type}`) }}</span>
                {{ c.label }}
              </p>
              <p class="text-xs text-gray-500">
                {{ formatDate(c.date) }} · {{ formatMinor(c.amount) }}
                <span v-if="c.customer || c.category"> · {{ c.customer || c.category }}</span>
                <span v-if="c.document"> · {{ c.document }}</span>
              </p>
              <p class="text-xs text-gray-400">{{ $t('banking.match_score', { score: c.score }) }}</p>
            </div>
            <BaseButton size="sm" variant="primary-outline" :loading="busy" @click="match(c)">
              {{ $t('banking.match') }}
            </BaseButton>
          </li>
        </ul>
      </div>
    </div>
  </BaseModal>
</template>

<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useBankingStore } from '@/scripts/admin/stores/accounting/banking'
import { formatDate, formatMinor, notifyError, notifySuccess } from '@/scripts/helpers/accounting'

const props = defineProps({
  show: { type: Boolean, default: false },
  transactionId: { type: [Number, String], default: null },
  /** which tab to open first */
  initialTab: { type: String, default: 'categorize' },
})

const emit = defineEmits(['close', 'changed'])
const { t } = useI18n()
const store = useBankingStore()

const tabs = ['categorize', 'match']
const active = ref('categorize')
const txn = ref(null)
const candidates = ref([])
const busy = ref(false)
const form = reactive({ account_id: null, memo: '', create_rule: false })

const categoryOptions = computed(() =>
  store.categories.map((c) => ({ id: c.id, display: `${c.code} · ${c.name}` }))
)

watch(
  () => [props.show, props.transactionId],
  async ([open, id]) => {
    if (!open || !id) return

    txn.value = null
    candidates.value = []
    active.value = props.initialTab
    form.account_id = null
    form.memo = ''
    form.create_rule = false

    try {
      if (!store.categories.length) await store.fetchCategories({ include_assets: 1 })

      const res = await store.fetchTransaction(id)
      txn.value = res.data.data
      candidates.value = res.data.match_candidates || []

      if (txn.value.category_account_id) form.account_id = txn.value.category_account_id
    } catch (err) {
      notifyError(err)
      emit('close')
    }
  },
  { immediate: true }
)

async function categorize() {
  busy.value = true

  try {
    const res = await store.categorize(txn.value.id, {
      account_id: form.account_id,
      memo: form.memo || null,
      create_rule: form.create_rule,
    })

    notifySuccess(res.data.rule_created ? t('banking.categorized_rule') : t('banking.categorized'))
    emit('changed')
    emit('close')
  } catch (err) {
    notifyError(err)
  } finally {
    busy.value = false
  }
}

async function match(candidate) {
  busy.value = true

  try {
    await store.matchTransaction(txn.value.id, { type: candidate.type, id: candidate.id })
    notifySuccess(t('banking.matched_ok'))
    emit('changed')
    emit('close')
  } catch (err) {
    notifyError(err)
  } finally {
    busy.value = false
  }
}
</script>
