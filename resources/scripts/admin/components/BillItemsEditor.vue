<template>
  <div class="bg-white border border-gray-200 border-solid rounded-md">
    <div
      v-for="(item, index) in modelValue"
      :key="item.key"
      class="p-4 border-b border-gray-200 border-solid last:border-b-0"
    >
      <div class="grid grid-cols-12 gap-3">
        <div class="col-span-12 md:col-span-4">
          <BaseInputGroup :label="$t('items.name')" required>
            <BaseInput v-model="item.name" type="text" @update:modelValue="emitUpdate" />
          </BaseInputGroup>
        </div>
        <div class="col-span-6 md:col-span-1">
          <BaseInputGroup :label="$t('purchases.quantity')">
            <BaseInput v-model="item.quantity" type="number" min="0" step="any" @update:modelValue="emitUpdate" />
          </BaseInputGroup>
        </div>
        <div class="col-span-6 md:col-span-2">
          <BaseInputGroup :label="$t('items.price')">
            <BaseMoney v-model="item.price" :currency="currency" @update:modelValue="emitUpdate" />
          </BaseInputGroup>
        </div>
        <div class="col-span-8 md:col-span-2">
          <BaseInputGroup :label="$t('general.discount')">
            <div class="flex">
              <BaseInput v-model="item.discount" type="number" min="0" step="any" class="w-full" @update:modelValue="emitUpdate" />
              <select
                v-model="item.discount_type"
                class="ml-1 text-sm border-gray-200 rounded-md"
                @change="emitUpdate"
              >
                <option value="fixed">{{ $t('general.fixed') }}</option>
                <option value="percentage">%</option>
              </select>
            </div>
          </BaseInputGroup>
        </div>
        <div class="col-span-4 md:col-span-2 text-right">
          <label class="block mb-1 text-sm font-medium text-gray-800">
            {{ $t('invoices.amount') }}
          </label>
          <div class="py-2 text-sm font-semibold">
            <BaseFormatMoney :amount="rows[index] ? rows[index].total : 0" :currency="currency" />
          </div>
        </div>
        <div class="col-span-12 md:col-span-1 flex items-end justify-end">
          <button
            v-if="modelValue.length > 1"
            type="button"
            class="p-2 text-gray-400 hover:text-red-500"
            @click="removeItem(index)"
          >
            <BaseIcon name="TrashIcon" class="w-5 h-5" />
          </button>
        </div>

        <div class="col-span-12 md:col-span-6">
          <BaseInputGroup :label="$t('items.description')">
            <BaseTextarea v-model="item.description" :row="1" autosize @update:modelValue="emitUpdate" />
          </BaseInputGroup>
        </div>
        <div class="col-span-12 md:col-span-6">
          <BaseInputGroup :label="$t('items.taxes')">
            <BaseMultiselect
              v-model="item.taxes"
              :options="taxOptions"
              mode="tags"
              label="tax_name"
              value-prop="id"
              track-by="tax_name"
              object
              searchable
              :can-clear="true"
              :placeholder="$t('general.select_a_tax')"
              @update:modelValue="emitUpdate"
            />
          </BaseInputGroup>
        </div>
      </div>
    </div>

    <button
      type="button"
      class="flex items-center justify-center w-full py-3 text-sm font-medium bg-gray-50 text-primary-400 hover:bg-gray-100"
      @click="addItem"
    >
      <BaseIcon name="PlusCircleIcon" class="w-5 h-5 mr-2" />
      {{ $t('general.add_new_item') }}
    </button>
  </div>
</template>

<script setup>
import { computed } from 'vue'
import { blankItem, computeTotals } from '@/scripts/helpers/bill-totals'

const props = defineProps({
  modelValue: { type: Array, required: true },
  taxTypes: { type: Array, default: () => [] },
  currency: { type: Object, default: null },
})

const emit = defineEmits(['update:modelValue'])

const taxOptions = computed(() =>
  props.taxTypes.map((t) => ({
    ...t,
    tax_type_id: t.id,
    tax_name: `${t.name} (${Number(t.percent)}%)`,
  }))
)

const rows = computed(
  () => computeTotals(props.modelValue, props.taxTypes, 'fixed', 0).rows
)

function emitUpdate() {
  emit('update:modelValue', props.modelValue)
}

function addItem() {
  emit('update:modelValue', [...props.modelValue, blankItem()])
}

function removeItem(index) {
  const items = [...props.modelValue]
  items.splice(index, 1)
  emit('update:modelValue', items)
}
</script>
