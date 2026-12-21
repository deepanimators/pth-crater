<template>
  <div
    class="flex flex-col items-center justify-center px-6 py-16 text-center bg-white rounded-lg shadow"
  >
    <div
      v-if="justPurchased"
      class="w-full max-w-md px-4 py-3 mb-6 text-sm text-left text-green-800 bg-green-50 border border-green-200 rounded-md"
      role="status"
    >
      <p class="font-medium">{{ $t('modules.checkout_success_title') }}</p>
      <p class="mt-1">{{ $t('modules.checkout_success_description') }}</p>
      <BaseButton
        class="mt-3"
        variant="primary-outline"
        size="sm"
        :loading="checking"
        @click="checkLicence"
      >
        {{ $t('modules.check_licence_now') }}
      </BaseButton>
    </div>

    <BaseIcon name="LockClosedIcon" class="w-10 h-10 mb-4 text-primary-400" />
    <h3 class="text-lg font-medium text-gray-900">
      {{ $t('modules.locked_title') }}
    </h3>
    <p class="max-w-md mt-2 text-sm text-gray-500">
      {{ lock && lock.message ? lock.message : $t('modules.locked_description') }}
    </p>
    <div class="flex flex-wrap items-center justify-center gap-3 mt-6">
      <a v-if="buyHref" :href="buyHref" rel="noopener">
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
import { computed, ref } from 'vue'
import { useRoute } from 'vue-router'
import axios from 'axios'

const props = defineProps({
  lock: {
    type: Object,
    default: null,
  },
})

const route = useRoute()
const checking = ref(false)

// The marketplace sends the buyer back with ?checkout=success (return_url): show the banner and let
// them pull the new licence immediately instead of waiting for the next scheduled refresh.
const justPurchased = computed(() => route.query.checkout === 'success')

// Buy CTA: add return_url (this page + checkout=success) when the server link does not carry one.
// The marketplace only honours return URLs that match the registered installation domain.
const buyHref = computed(() => {
  const url = props.lock && props.lock.buy_url
  if (!url) return ''

  try {
    const u = new URL(url, window.location.origin)
    if (!u.searchParams.has('return_url')) {
      const back = new URL(window.location.href)
      back.searchParams.set('checkout', 'success')
      u.searchParams.set('return_url', back.toString())
    }
    return u.toString()
  } catch (e) {
    return url
  }
})

async function checkLicence() {
  checking.value = true
  try {
    await axios.post('/api/v1/modules/refresh')
  } catch (e) {
    // the banner stays; the user can retry
  } finally {
    checking.value = false
    window.location.reload()
  }
}

// Deep link into Settings -> Modules, highlighting the module that is locked.
const manageTo = computed(() => {
  const base = (props.lock && props.lock.manage_url) || '/admin/modules'
  const slug = props.lock && props.lock.module

  if (!slug || base.includes('module=')) return base

  return `${base}${base.includes('?') ? '&' : '?'}module=${encodeURIComponent(slug)}`
})
</script>
