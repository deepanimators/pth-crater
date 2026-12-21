<template>
  <div
    v-if="variant === 'segmented' || variant === 'mini'"
    class="inline-flex p-1 rounded-lg bg-gray-100 border border-gray-200"
    role="radiogroup"
    :aria-label="$t('general.appearance')"
  >
    <button
      v-for="item in items"
      :key="item.value"
      type="button"
      role="radio"
      :title="$t(item.label)"
      :aria-checked="mode === item.value"
      :class="[
        'flex items-center px-3 py-1.5 text-sm font-medium rounded-md transition focus:outline-none focus:ring-2 focus:ring-primary-400',
        mode === item.value
          ? 'bg-white text-primary-600 shadow-sm'
          : 'text-gray-500 hover:text-gray-700',
      ]"
      @click="choose(item.value)"
    >
      <component
        :is="item.icon"
        :class="variant === 'mini' ? 'w-4 h-4' : 'w-4 h-4 mr-1.5'"
        aria-hidden="true"
      />
      <span v-if="variant !== 'mini'">{{ $t(item.label) }}</span>
      <span v-else class="sr-only">{{ $t(item.label) }}</span>
    </button>
  </div>

  <button
    v-else
    type="button"
    :title="$t('general.appearance') + ': ' + $t(current.label)"
    :aria-label="$t('general.appearance') + ': ' + $t(current.label)"
    class="
      flex
      items-center
      justify-center
      w-9
      h-9
      text-gray-500
      border border-gray-200
      rounded-md
      bg-white
      hover:text-primary-500
      focus:outline-none focus:ring-2 focus:ring-primary-400
    "
    @click="cycle"
  >
    <component :is="current.icon" class="w-5 h-5" aria-hidden="true" />
  </button>
</template>

<script setup>
import { computed } from 'vue'
import { SunIcon, MoonIcon, DesktopComputerIcon } from '@heroicons/vue/outline'
import { useTheme } from '@/scripts/helpers/theme'
import { useUserStore } from '@/scripts/admin/stores/user'

const props = defineProps({
  variant: {
    type: String,
    default: 'segmented', // 'segmented' | 'mini' | 'icon'
  },
})

const { mode, setThemeMode } = useTheme()
const userStore = useUserStore()

const items = [
  { value: 'light', label: 'general.theme_light', icon: SunIcon },
  { value: 'dark', label: 'general.theme_dark', icon: MoonIcon },
  { value: 'system', label: 'general.theme_system', icon: DesktopComputerIcon },
]

const current = computed(
  () => items.find((i) => i.value === mode.value) || items[0]
)

async function choose(value) {
  setThemeMode(value)

  // persist on the profile when signed in (localStorage already applied it instantly)
  if (userStore.currentUser && userStore.currentUser.id) {
    try {
      await userStore.updateUserSettings({ settings: { theme: value } })
    } catch (e) {
      // keep the local choice; saving the profile can fail offline
    }
  }
}

function cycle() {
  const order = ['light', 'dark', 'system']
  choose(order[(order.indexOf(mode.value) + 1) % order.length])
}
</script>
