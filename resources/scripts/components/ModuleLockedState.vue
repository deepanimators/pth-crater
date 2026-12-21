<template>
  <div
    class="flex flex-col items-center justify-center px-6 py-16 text-center bg-white rounded-lg shadow"
  >
    <BaseIcon name="LockClosedIcon" class="w-10 h-10 mb-4 text-primary-400" />
    <h3 class="text-lg font-medium text-gray-900">
      {{ $t('modules.locked_title') }}
    </h3>
    <p class="max-w-md mt-2 text-sm text-gray-500">
      {{ lock && lock.message ? lock.message : $t('modules.locked_description') }}
    </p>
    <div class="flex flex-wrap items-center justify-center gap-3 mt-6">
      <a
        v-if="lock && lock.buy_url"
        :href="lock.buy_url"
        target="_blank"
        rel="noopener"
      >
        <BaseButton variant="primary">{{ $t('modules.buy_module') }}</BaseButton>
      </a>
      <router-link :to="manageTo">
        <BaseButton variant="primary-outline">
          {{ $t('modules.manage_modules') }}
        </BaseButton>
      </router-link>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue'

const props = defineProps({
  lock: {
    type: Object,
    default: null,
  },
})

// Deep link into Settings -> Modules, highlighting the module that is locked.
const manageTo = computed(() => {
  const base = (props.lock && props.lock.manage_url) || '/admin/modules'
  const slug = props.lock && props.lock.module

  if (!slug || base.includes('module=')) return base

  return `${base}${base.includes('?') ? '&' : '?'}module=${encodeURIComponent(slug)}`
})
</script>
