<template>
  <div class="space-y-4">
    <p class="text-sm text-gray-500">
      {{ $t('customers.contacts_help') }}
    </p>

    <div
      v-for="(contact, index) in contacts"
      :key="index"
      class="p-4 border border-gray-200 rounded-md bg-white"
    >
      <BaseInputGrid>
        <BaseInputGroup
          :label="$t('customers.contact_person_name')"
          required
          :error="errors[index] && errors[index].name"
        >
          <BaseInput
            v-model="contact.name"
            type="text"
            :invalid="!!(errors[index] && errors[index].name)"
          />
        </BaseInputGroup>

        <BaseInputGroup
          :label="$t('customers.email')"
          required
          :error="errors[index] && errors[index].email"
        >
          <BaseInput
            v-model.trim="contact.email"
            type="text"
            :invalid="!!(errors[index] && errors[index].email)"
          />
        </BaseInputGroup>

        <BaseInputGroup :label="$t('customers.phone_number')">
          <BaseInput v-model="contact.phone" type="text" />
        </BaseInputGroup>

        <BaseInputGroup :label="$t('customers.contact_position')">
          <BaseInput v-model="contact.position" type="text" />
        </BaseInputGroup>
      </BaseInputGrid>

      <div class="flex flex-wrap items-center justify-between mt-3">
        <div class="flex flex-wrap items-center">
          <label class="flex items-center mr-6 text-sm text-gray-700">
            <input
              type="radio"
              class="mr-2"
              :checked="contact.is_primary"
              @click="setPrimary(index)"
            />
            {{ $t('customers.contact_primary') }}
          </label>
          <label class="flex items-center text-sm text-gray-700">
            <input
              v-model="contact.receive_emails"
              type="checkbox"
              class="mr-2"
            />
            {{ $t('customers.contact_receives_emails') }}
          </label>
        </div>
        <button
          type="button"
          class="text-sm text-red-500 hover:text-red-700"
          @click="remove(index)"
        >
          {{ $t('general.remove') }}
        </button>
      </div>
    </div>

    <BaseButton type="button" variant="primary-outline" @click="add">
      <template #left="slotProps">
        <BaseIcon name="PlusIcon" :class="slotProps.class" />
      </template>
      {{ $t('customers.add_contact') }}
    </BaseButton>
  </div>
</template>

<script setup>
import { computed } from 'vue'

const props = defineProps({
  modelValue: { type: Array, default: () => [] },
  errors: { type: Object, default: () => ({}) },
})

const emit = defineEmits(['update:modelValue'])

const contacts = computed(() => props.modelValue)

function add() {
  emit('update:modelValue', [
    ...props.modelValue,
    {
      name: '',
      email: '',
      phone: '',
      position: '',
      is_primary: props.modelValue.length === 0,
      receive_emails: true,
    },
  ])
}

function remove(index) {
  const next = props.modelValue.filter((_, i) => i !== index)
  if (next.length && !next.some((c) => c.is_primary)) next[0].is_primary = true
  emit('update:modelValue', next)
}

function setPrimary(index) {
  props.modelValue.forEach((c, i) => (c.is_primary = i === index))
}
</script>
