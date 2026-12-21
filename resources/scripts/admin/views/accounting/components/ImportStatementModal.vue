<template>
  <BaseModal :show="show" @close="close">
    <template #header>
      <div class="flex justify-between w-full">
        {{ $t('banking.import_statement') }}{{ account ? ` — ${account.name}` : '' }}
        <BaseIcon name="XIcon" class="w-6 h-6 text-gray-500 cursor-pointer" @click="close" />
      </div>
    </template>

    <div class="p-6">
      <!-- step 1: choose the file -->
      <div v-if="step === 'file'">
        <p class="text-sm text-gray-500">{{ $t('banking.import_help') }}</p>

        <label
          class="
            flex
            flex-col
            items-center
            justify-center
            px-4
            py-10
            mt-4
            text-sm text-gray-500
            border-2 border-gray-300 border-dashed
            rounded-lg
            cursor-pointer
            hover:border-primary-400
          "
        >
          <BaseIcon name="UploadIcon" class="w-8 h-8 mb-2 text-gray-400" />
          {{ $t('banking.choose_statement') }}
          <input type="file" class="hidden" accept=".csv,.txt,.ofx,.qfx,text/csv" @change="onFile" />
        </label>

        <p v-if="readError" class="mt-3 text-sm text-red-600">{{ readError }}</p>
      </div>

      <!-- step 2: check the mapping -->
      <div v-else-if="step === 'preview'">
        <p class="text-sm text-gray-600">
          <span class="font-medium">{{ fileName }}</span>
          — {{ $t('banking.rows_ready', { count: rows.length }) }}
        </p>

        <div v-if="format === 'csv'" class="grid gap-3 mt-4 sm:grid-cols-2 lg:grid-cols-3">
          <BaseInputGroup v-for="field in mappingFields" :key="field.key" :label="field.label" :required="field.required">
            <BaseMultiselect
              v-model="mapping[field.key]"
              :options="columnOptions"
              value-prop="value"
              label="label"
              track-by="label"
              :can-clear="!field.required"
              :can-deselect="!field.required"
              :placeholder="$t('banking.not_mapped')"
            />
          </BaseInputGroup>
        </div>

        <div class="mt-3">
          <button
            v-if="format === 'csv'"
            type="button"
            class="text-sm text-primary-500 hover:underline"
            :disabled="detecting"
            @click="detectOnServer"
          >
            {{ detecting ? $t('banking.detecting') : $t('banking.detect_on_server') }}
          </button>
        </div>

        <p v-if="!mappingOk" class="mt-3 text-sm text-red-600">{{ $t('banking.mapping_incomplete') }}</p>

        <div v-if="rows.length" class="mt-4 overflow-x-auto border border-gray-200 rounded-md">
          <table class="min-w-full text-sm divide-y divide-gray-200">
            <thead class="bg-gray-50">
              <tr class="text-xs text-left text-gray-500 uppercase">
                <th class="px-3 py-2">{{ $t('banking.date') }}</th>
                <th class="px-3 py-2">{{ $t('banking.description') }}</th>
                <th class="px-3 py-2 text-right">{{ $t('banking.amount') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
              <tr v-for="(r, i) in rows.slice(0, 6)" :key="i">
                <td class="px-3 py-2 whitespace-nowrap">{{ r.date }}</td>
                <td class="px-3 py-2">{{ r.description }}</td>
                <td class="px-3 py-2 text-right whitespace-nowrap">{{ amountOf(r) }}</td>
              </tr>
            </tbody>
          </table>
        </div>

        <p class="mt-3 text-xs text-gray-400">{{ $t('banking.batches_note', { count: batchCount }) }}</p>
      </div>

      <!-- step 3: progress / result -->
      <div v-else>
        <div v-if="importing" class="text-center">
          <BaseSpinner class="inline w-6 h-6 text-primary-500" />
          <p class="mt-3 text-sm text-gray-600">
            {{ $t('banking.importing_progress', { done: doneBatches, total: batchCount }) }}
          </p>
        </div>

        <div v-else>
          <p class="text-sm font-medium text-gray-900">{{ $t('banking.import_done') }}</p>
          <dl class="grid grid-cols-2 gap-3 mt-3 text-sm sm:grid-cols-3">
            <div v-for="item in resultItems" :key="item.key" class="p-3 bg-gray-50 rounded">
              <dt class="text-gray-500">{{ item.label }}</dt>
              <dd class="text-lg font-semibold text-gray-900">{{ result[item.key] }}</dd>
            </div>
          </dl>

          <ul v-if="result.errors.length" class="mt-4 text-sm text-red-600 list-disc list-inside">
            <li v-for="(e, i) in result.errors.slice(0, 8)" :key="i">
              {{ $t('banking.row_error', { row: e.row, message: e.message }) }}
            </li>
          </ul>
        </div>
      </div>
    </div>

    <div class="z-0 flex justify-end p-4 border-t border-gray-200 border-solid">
      <BaseButton variant="primary-outline" class="mr-3" @click="close">
        {{ step === 'done' && !importing ? $t('banking.close') : $t('general.cancel') }}
      </BaseButton>
      <BaseButton v-if="step === 'preview'" variant="primary" :disabled="!mappingOk || !rows.length" @click="runImport">
        {{ $t('banking.import_n_rows', { count: rows.length }) }}
      </BaseButton>
    </div>
  </BaseModal>
</template>

<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useBankingStore } from '@/scripts/admin/stores/accounting/banking'
import { notifyError, notifySuccess } from '@/scripts/helpers/accounting'
import {
  addOccurrences,
  analyzeCsv,
  closingFromRows,
  isOfx,
  makeBatches,
  parseOfx,
  rowsFromTable,
} from '@/scripts/helpers/statement-parser'

const props = defineProps({
  show: { type: Boolean, default: false },
  account: { type: Object, default: null },
})

const emit = defineEmits(['close', 'imported'])
const { t } = useI18n()
const store = useBankingStore()

const MAX_FILE = 5 * 1024 * 1024

const step = ref('file')
const fileName = ref('')
const format = ref('csv')
const readError = ref('')
const detecting = ref(false)
const importing = ref(false)
const doneBatches = ref(0)
const sourceText = ref('')
const table = ref([])
const headerRow = ref(0)
const headers = ref([])
const mapping = reactive({})
const ofxRows = ref([])
const ofxClosing = ref(null)
const result = reactive({ inserted: 0, duplicates: 0, categorized: 0, suggested: 0, matched: 0, errors: [] })

const mappingFields = computed(() => [
  { key: 'date', label: t('banking.date'), required: true },
  { key: 'description', label: t('banking.description'), required: true },
  { key: 'amount', label: t('banking.amount_signed') },
  { key: 'debit', label: t('banking.debit_column') },
  { key: 'credit', label: t('banking.credit_column') },
  { key: 'balance', label: t('banking.balance') },
  { key: 'reference', label: t('banking.reference') },
])

const columnOptions = computed(() =>
  headers.value.map((h, i) => ({ value: i, label: h || t('banking.column_n', { n: i + 1 }) }))
)

const rows = computed(() => {
  if (format.value === 'ofx') return addOccurrences(ofxRows.value)
  if (!table.value.length) return []

  return addOccurrences(rowsFromTable(table.value, headerRow.value, { ...mapping }))
})

const mappingOk = computed(() => {
  if (format.value === 'ofx') return true

  const has = (k) => mapping[k] !== undefined && mapping[k] !== null && mapping[k] !== ''

  return has('date') && (has('amount') || has('debit') || has('credit'))
})

const batchCount = computed(() => makeBatches(rows.value).length)

const resultItems = computed(() => [
  { key: 'inserted', label: t('banking.inserted') },
  { key: 'duplicates', label: t('banking.duplicates') },
  { key: 'categorized', label: t('banking.auto_categorized') },
  { key: 'suggested', label: t('banking.suggested') },
  { key: 'matched', label: t('banking.matched') },
])

watch(
  () => props.show,
  (open) => {
    if (open) reset()
  }
)

function reset() {
  step.value = 'file'
  fileName.value = ''
  readError.value = ''
  sourceText.value = ''
  table.value = []
  headers.value = []
  ofxRows.value = []
  ofxClosing.value = null
  Object.keys(mapping).forEach((k) => delete mapping[k])
  Object.assign(result, { inserted: 0, duplicates: 0, categorized: 0, suggested: 0, matched: 0, errors: [] })
}

function close() {
  if (importing.value) return

  emit('close')
}

function amountOf(r) {
  if (r.amount !== undefined) return r.amount
  const parts = []
  if (r.debit) parts.push(`- ${r.debit}`)
  if (r.credit) parts.push(`+ ${r.credit}`)

  return parts.join(' ')
}

async function onFile(e) {
  const file = e.target.files && e.target.files[0]
  e.target.value = ''
  readError.value = ''

  if (!file) return
  if (file.size > MAX_FILE) {
    readError.value = t('banking.file_too_large')

    return
  }

  const text = await file.text()
  fileName.value = file.name
  sourceText.value = text

  if (isOfx(text)) {
    const parsed = parseOfx(text)
    format.value = 'ofx'
    ofxRows.value = parsed.rows
    ofxClosing.value = parsed.closingBalance ? { balance: parsed.closingBalance, date: parsed.closingDate } : null
  } else {
    const a = analyzeCsv(text)
    format.value = 'csv'
    table.value = a.table
    headerRow.value = a.headerRow
    headers.value = a.headers
    Object.keys(mapping).forEach((k) => delete mapping[k])
    Object.assign(mapping, a.mapping)
  }

  if (format.value === 'ofx' ? !ofxRows.value.length : table.value.length < 2) {
    readError.value = t('banking.nothing_found')

    return
  }

  step.value = 'preview'
}

async function detectOnServer() {
  detecting.value = true

  try {
    const { data } = await store.importPreview(props.account.id, {
      text: sourceText.value.slice(0, 40000),
      format: 'csv',
    })
    const m = data.mapping || {}

    Object.keys(mapping).forEach((k) => delete mapping[k])
    ;['date', 'description', 'debit', 'credit', 'amount', 'balance', 'reference'].forEach((k) => {
      if (m[k] !== undefined && m[k] !== null && m[k] !== '') mapping[k] = Number(m[k])
    })

    if (data.headers && data.headers.length) {
      const idx = table.value.findIndex(
        (cells) => cells.length >= data.headers.length && data.headers.every((h, i) => String(cells[i]).trim() === String(h).trim())
      )

      if (idx !== -1) {
        headerRow.value = idx
        headers.value = table.value[idx].map((h) => String(h).trim())
      }
    }
  } catch (err) {
    notifyError(err)
  } finally {
    detecting.value = false
  }
}

async function runImport() {
  const all = rows.value
  const batches = makeBatches(all)
  const closing = format.value === 'ofx' ? ofxClosing.value : closingFromRows(all)

  step.value = 'done'
  importing.value = true
  doneBatches.value = 0

  try {
    for (let i = 0; i < batches.length; i++) {
      const payload = { rows: batches[i], source: format.value }

      if (i === batches.length - 1 && closing && closing.balance) {
        payload.closing_balance = String(closing.balance)
        if (closing.date) payload.closing_date = closing.date
      }

      const { data } = await store.importRows(props.account.id, payload)

      result.inserted += data.inserted || 0
      result.duplicates += data.duplicates || 0
      result.categorized += data.categorized || 0
      result.suggested += data.suggested || 0
      result.matched += data.matched || 0
      result.errors.push(...(data.errors || []))
      doneBatches.value = i + 1
    }

    notifySuccess(t('banking.import_done'))
    emit('imported')
  } catch (err) {
    notifyError(err)
  } finally {
    importing.value = false
  }
}
</script>
