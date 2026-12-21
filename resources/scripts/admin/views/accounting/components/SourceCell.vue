<template>
  <span class="inline-flex flex-wrap items-center gap-1">
    <router-link v-if="link" :to="link" class="font-medium text-primary-500">
      {{ label }}
    </router-link>
    <span v-else>{{ label }}</span>
  </span>
</template>

<script setup>
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { SOURCE_ROUTES } from '@/scripts/helpers/accounting'

const props = defineProps({
  type: { type: String, default: null },
  id: { type: [Number, String], default: null },
})

const { t, te } = useI18n()

const label = computed(() => {
  const key = props.type || 'manual'

  return te(`accounting.sources.${key}`) ? t(`accounting.sources.${key}`) : key
})

const link = computed(() =>
  props.type && props.id && SOURCE_ROUTES[props.type] ? SOURCE_ROUTES[props.type](props.id) : null
)
</script>
