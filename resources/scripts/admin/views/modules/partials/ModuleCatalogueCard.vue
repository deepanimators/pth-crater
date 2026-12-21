<template>
  <div
    ref="root"
    class="flex flex-col h-full bg-white border rounded-lg shadow-sm"
    :class="
      highlighted
        ? 'border-primary-400 ring-2 ring-primary-300'
        : 'border-gray-200'
    "
    :data-module="module.slug"
  >
    <div class="flex items-start justify-between p-5">
      <div class="flex items-center min-w-0">
        <span
          class="flex items-center justify-center w-11 h-11 mr-3 rounded-lg shrink-0 bg-primary-50 text-primary-500"
        >
          <BaseIcon :name="iconName" class="w-6 h-6" />
        </span>
        <div class="min-w-0">
          <h3 class="text-base font-semibold text-gray-900 truncate">
            {{ module.name }}
          </h3>
          <p class="text-xs text-gray-500">
            {{ $t('modules.version') }}
            {{ module.installed_module_version || module.latest_module_version || '-' }}
            <span v-if="module.update_available" class="ml-1 text-primary-500">
              · {{ $t('modules.update_available') }}
            </span>
          </p>
        </div>
      </div>
      <ModuleStatusBadge :module="module" class="ml-2" />
    </div>

    <p class="px-5 text-sm text-gray-600 line-clamp-3 min-h-[3.75rem]">
      {{ module.short_description }}
    </p>

    <p v-if="reasonText" class="px-5 mt-2 text-xs text-yellow-700">
      {{ reasonText }}
    </p>
    <p v-else-if="module.expires_at && module.entitled" class="px-5 mt-2 text-xs text-gray-500">
      {{ $t('modules.expires_on', { date: formatDate(module.expires_at) }) }}
    </p>

    <div class="px-5 mt-3 text-sm font-medium text-gray-900">
      {{ priceText }}
    </div>

    <div
      class="flex flex-wrap items-center justify-between gap-3 px-5 py-4 mt-auto border-t border-gray-100"
    >
      <div v-if="canToggle" class="flex items-center">
        <BaseSwitch
          :model-value="module.enabled"
          :disabled="busy"
          :aria-label="module.enabled ? $t('modules.disable') : $t('modules.enable')"
          @update:model-value="$emit('toggle', module)"
        />
        <span class="ml-2 text-sm text-gray-600">
          {{ module.enabled ? $t('modules.module_enabled') : $t('modules.module_disabled') }}
        </span>
      </div>
      <div v-else class="text-sm text-gray-500">
        <BaseButton
          v-if="module.status !== 'not_installed'"
          variant="primary"
          size="sm"
          :loading="busy"
          @click="$emit('buy', module)"
        >
          <template #left="slotProps">
            <BaseIcon name="ShoppingCartIcon" :class="slotProps.class" />
          </template>
          {{ $t('modules.buy_upgrade') }}
        </BaseButton>
      </div>

      <div class="flex items-center gap-2">
        <BaseButton
          v-if="canToggle && needsRenewal"
          variant="primary-outline"
          size="sm"
          :loading="busy"
          @click="$emit('buy', module)"
        >
          {{ $t('modules.buy_upgrade') }}
        </BaseButton>
        <router-link :to="`/admin/modules/${module.slug}`">
          <BaseButton variant="gray" size="sm" type="button">
            {{ $t('modules.details') }}
          </BaseButton>
        </router-link>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, ref, watch, nextTick } from 'vue'
import { useI18n } from 'vue-i18n'
import ModuleStatusBadge from './ModuleStatusBadge.vue'

const props = defineProps({
  module: { type: Object, required: true },
  busy: { type: Boolean, default: false },
  highlighted: { type: Boolean, default: false },
})

defineEmits(['toggle', 'buy'])

const { t } = useI18n()
const root = ref(null)

const ICONS = {
  accounting: 'BookOpenIcon',
  banking: 'LibraryIcon',
  purchases: 'ShoppingCartIcon',
  'audit-log': 'ShieldCheckIcon',
  'ai-assistant': 'SparklesIcon',
}

const iconName = computed(() => ICONS[props.module.slug] || 'PuzzleIcon')

// The switch is offered only when the licence covers the module for this company.
const canToggle = computed(
  () =>
    props.module.bundled &&
    props.module.entitled &&
    props.module.status !== 'suspended' &&
    props.module.status !== 'not_installed'
)

const needsRenewal = computed(() =>
  ['expired', 'grace', 'trial'].includes(props.module.status)
)

const reasonText = computed(() => {
  if (props.module.reason === 'dependency_missing' && props.module.depends_on.length) {
    return t('modules.requires_modules', {
      modules: props.module.depends_on.join(', '),
    })
  }
  return ''
})

const priceText = computed(() => {
  const m = props.module
  if (m.source === 'grandfathered') return ''
  const fmt = (n) =>
    new Intl.NumberFormat('en-IN', {
      style: 'currency',
      currency: 'INR',
      maximumFractionDigits: 0,
    }).format(n)

  if (m.monthly_price) return `${fmt(m.monthly_price)} ${t('modules.per_month')}`
  if (m.yearly_price) return `${fmt(m.yearly_price)} ${t('modules.per_year')}`
  return m.entitled ? '' : t('modules.price_on_marketplace')
})

function formatDate(iso) {
  return iso ? new Date(iso).toLocaleDateString() : ''
}

// Deep link from a locked screen: bring this card into view.
watch(
  () => props.highlighted,
  (on) => {
    if (on) {
      nextTick(() => {
        if (root.value && root.value.scrollIntoView) {
          root.value.scrollIntoView({ behavior: 'smooth', block: 'center' })
        }
      })
    }
  },
  { immediate: true }
)
</script>
