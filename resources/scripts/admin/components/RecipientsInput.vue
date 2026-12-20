<template>
  <div>
    <BaseInput
      :model-value="modelValue"
      type="text"
      :invalid="invalid"
      :placeholder="placeholder"
      @update:model-value="$emit('update:modelValue', $event)"
      @input="$emit('touch')"
    />
    <div v-if="choices.length" class="flex flex-wrap mt-2 -mb-1">
      <button
        v-for="c in choices"
        :key="c.email"
        type="button"
        class="px-2 py-1 mb-1 mr-2 text-xs border rounded-full focus:outline-none"
        :class="
          isSelected(c.email)
            ? 'bg-primary-500 border-primary-500 text-white'
            : 'bg-white border-gray-300 text-gray-600'
        "
        :title="c.email"
        @click="toggle(c.email)"
      >
        {{ c.name }} &lt;{{ c.email }}&gt;
      </button>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue'
import { parseEmails } from '@/scripts/helpers/email-list'

const props = defineProps({
  modelValue: { type: [String, null], default: '' },
  choices: { type: Array, default: () => [] },
  invalid: { type: Boolean, default: false },
  placeholder: { type: String, default: 'name@example.com, other@example.com' },
})

const emit = defineEmits(['update:modelValue', 'touch'])

const selected = computed(() =>
  parseEmails(props.modelValue).map((e) => e.toLowerCase())
)

function isSelected(email) {
  return selected.value.includes(email.toLowerCase())
}

function toggle(email) {
  const list = parseEmails(props.modelValue)
  const next = isSelected(email)
    ? list.filter((e) => e.toLowerCase() !== email.toLowerCase())
    : [...list, email]
  emit('update:modelValue', next.join(', '))
  emit('touch')
}
</script>
