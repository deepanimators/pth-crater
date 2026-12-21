<template>
  <BaseMultiselect
    :model-value="modelValue"
    :options="options"
    value-prop="id"
    label="display"
    track-by="display"
    searchable
    :can-deselect="canDeselect"
    :disabled="disabled"
    :invalid="invalid"
    :placeholder="placeholder || $t('accounting.select_account')"
    @update:modelValue="onInput"
  />
</template>

<script setup>
import { computed, onMounted } from 'vue'
import { useAccountingStore } from '@/scripts/admin/stores/accounting/accounting'

const props = defineProps({
  modelValue: {
    type: [Number, String],
    default: null,
  },
  /** limit to these account types (asset, liability, ...) */
  types: {
    type: Array,
    default: () => [],
  },
  /** group accounts cannot be posted to: show them only when picking a parent */
  includeGroups: {
    type: Boolean,
    default: false,
  },
  includeInactive: {
    type: Boolean,
    default: false,
  },
  excludeId: {
    type: [Number, String],
    default: null,
  },
  placeholder: {
    type: String,
    default: '',
  },
  disabled: {
    type: Boolean,
    default: false,
  },
  invalid: {
    type: Boolean,
    default: false,
  },
  canDeselect: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['update:modelValue'])
const store = useAccountingStore()

onMounted(() => {
  // access errors are surfaced by the page itself; the selector just stays empty
  store.ensureAccounts().catch(() => {})
})

const options = computed(() =>
  store.accounts
    .filter((a) => props.includeInactive || a.is_active)
    .filter((a) => props.includeGroups || a.subtype !== 'group')
    .filter((a) => !props.types.length || props.types.includes(a.type))
    .filter((a) => !props.excludeId || Number(a.id) !== Number(props.excludeId))
    .map((a) => ({ id: a.id, display: `${a.code} · ${a.name}` }))
)

function onInput(value) {
  emit('update:modelValue', value)
}
</script>
