<template>
  <div v-if="gate" class="max-w-2xl mx-auto mt-10">
    <div class="p-8 text-center bg-white border border-gray-200 rounded-lg shadow">
      <div
        class="
          flex
          items-center
          justify-center
          w-12
          h-12
          mx-auto
          mb-4
          rounded-full
          bg-primary-50
          text-primary-500
        "
      >
        <BaseIcon :name="gate.kind === 'licence' ? 'PuzzleIcon' : 'LockClosedIcon'" class="w-6 h-6" />
      </div>

      <h2 class="text-lg font-semibold text-gray-900">{{ title }}</h2>
      <p class="mt-2 text-sm text-gray-500">{{ message }}</p>

      <p v-if="gate.graceUntil" class="mt-2 text-sm text-gray-500">
        {{ $t('accounting.gate.grace_until', { date: formatDate(gate.graceUntil) }) }}
      </p>

      <div v-if="gate.kind === 'licence'" class="flex flex-wrap justify-center gap-3 mt-6">
        <a
          v-if="gate.buyUrl"
          :href="gate.buyUrl"
          target="_blank"
          rel="noopener"
          class="
            inline-flex
            items-center
            px-4
            py-2
            text-sm
            font-medium
            text-white
            rounded-md
            bg-primary-500
            hover:bg-primary-600
          "
        >
          {{ $t('accounting.gate.buy_module') }}
        </a>
        <router-link
          :to="gate.manageUrl"
          class="
            inline-flex
            items-center
            px-4
            py-2
            text-sm
            font-medium
            border border-solid
            rounded-md
            text-primary-500
            border-primary-500
            hover:bg-primary-50
          "
        >
          {{ $t('accounting.gate.manage_modules') }}
        </router-link>
      </div>
    </div>
  </div>
  <slot v-else />
</template>

<script setup>
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { formatDate } from '@/scripts/helpers/accounting'

const props = defineProps({
  gate: {
    type: Object,
    default: null,
  },
})

const { t } = useI18n()

const title = computed(() => {
  switch (props.gate && props.gate.kind) {
    case 'licence':
      return t('accounting.gate.licence_title')
    case 'disabled':
      return t('accounting.gate.disabled_title')
    default:
      return t('accounting.gate.owner_only_title')
  }
})

const message = computed(() => {
  switch (props.gate && props.gate.kind) {
    case 'licence':
      return props.gate.message || t('accounting.gate.licence_message')
    case 'disabled':
      return t('accounting.gate.disabled_message')
    default:
      return t('accounting.gate.owner_only_message')
  }
})
</script>
