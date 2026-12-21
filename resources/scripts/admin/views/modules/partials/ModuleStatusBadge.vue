<template>
  <span
    class="inline-flex items-center px-2.5 py-1 text-xs font-semibold rounded-full whitespace-nowrap"
    :class="badge.classes"
  >
    {{ badge.label }}
  </span>
</template>

<script setup>
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

const props = defineProps({
  module: {
    type: Object,
    required: true,
  },
})

const { t } = useI18n()

function daysLeft(iso) {
  if (!iso) return 0
  const ms = new Date(iso).getTime() - Date.now()
  return Math.max(0, Math.ceil(ms / 86400000))
}

// One badge per module, derived from the licence state the server computed.
const badge = computed(() => {
  const m = props.module
  const green = 'bg-green-100 text-green-800'
  const amber = 'bg-yellow-100 text-yellow-800'
  const red = 'bg-red-100 text-red-800'
  const grey = 'bg-gray-200 text-gray-700'
  const primary = 'bg-primary-100 text-primary-700'

  if (m.status === 'not_installed') {
    return { label: t('modules.status_not_installed'), classes: grey }
  }
  if (m.status === 'suspended') {
    return { label: t('modules.status_suspended'), classes: red }
  }
  if (!m.entitled) {
    return { label: t('modules.status_locked'), classes: grey }
  }
  if (m.status === 'expired') {
    return { label: t('modules.status_expired'), classes: red }
  }
  if (m.status === 'grace') {
    return { label: t('modules.status_grace'), classes: amber }
  }
  if (m.status === 'trial') {
    return {
      label: t('modules.status_trial_days', { days: daysLeft(m.expires_at) }),
      classes: amber,
    }
  }
  if (m.source === 'grandfathered') {
    return { label: t('modules.status_included'), classes: green }
  }

  return { label: t('modules.status_licensed'), classes: primary }
})
</script>
