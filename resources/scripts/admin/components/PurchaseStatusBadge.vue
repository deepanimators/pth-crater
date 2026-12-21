<template>
  <BaseBadge :bg-color="style.bg" :color="style.fg">{{ label }}</BaseBadge>
</template>

<script setup>
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

const props = defineProps({
  status: { type: String, default: '' },
  paidStatus: { type: String, default: '' },
  overdue: { type: [Boolean, Number], default: false },
})

const { t } = useI18n()

const key = computed(() => {
  if (props.status === 'DRAFT') return 'DRAFT'
  if (props.paidStatus === 'PAID') return 'PAID'
  if (props.overdue) return 'OVERDUE'
  if (props.paidStatus === 'PARTIALLY_PAID') return 'PARTIAL'
  return props.status === 'RECEIVED' ? 'RECEIVED' : props.status || 'UNPAID'
})

const label = computed(
  () =>
    ({
      DRAFT: t('general.draft'),
      PAID: t('invoices.paid'),
      OVERDUE: t('invoices.overdue'),
      PARTIAL: t('invoices.partially_paid'),
      RECEIVED: t('purchases.received'),
      UNPAID: t('invoices.unpaid'),
      COMPLETED: t('invoices.completed'),
      ACCEPTED: t('estimates.accepted'),
      REJECTED: t('estimates.rejected'),
      CONVERTED: t('purchases.converted'),
    }[key.value] || key.value)
)

const style = computed(
  () =>
    ({
      DRAFT: { bg: '#E5E7EB', fg: '#374151' },
      PAID: { bg: '#D1FAE5', fg: '#065F46' },
      COMPLETED: { bg: '#D1FAE5', fg: '#065F46' },
      ACCEPTED: { bg: '#D1FAE5', fg: '#065F46' },
      CONVERTED: { bg: '#DBEAFE', fg: '#1E40AF' },
      OVERDUE: { bg: '#FEE2E2', fg: '#991B1B' },
      REJECTED: { bg: '#FEE2E2', fg: '#991B1B' },
      PARTIAL: { bg: '#FEF3C7', fg: '#92400E' },
      RECEIVED: { bg: '#DBEAFE', fg: '#1E40AF' },
      UNPAID: { bg: '#FEF3C7', fg: '#92400E' },
    }[key.value] || { bg: '#E5E7EB', fg: '#374151' })
)
</script>
