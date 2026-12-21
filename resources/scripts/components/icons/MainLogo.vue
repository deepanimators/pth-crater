<template>
  <img
    :src="isWhite || isDark ? whiteLogo : colorLogo"
    alt="TUC Now Solutions"
    class="object-contain"
  />
</template>

<script setup>
import { computed } from 'vue'
import { useTheme } from '@/scripts/helpers/theme'

const props = defineProps({
  darkColor: {
    type: String,
    default: 'rgba(var(--color-primary-500), var(--tw-text-opacity))',
  },
  lightColor: {
    type: String,
    default: 'rgba(var(--color-primary-400), var(--tw-text-opacity))',
  },
})

const colorLogo = '/build/img/tns-logo-color.png'
const whiteLogo = '/build/img/tns-logo-white.png'

const { isDark } = useTheme()

const isWhite = computed(
  () => props.lightColor === 'white' && props.darkColor === 'white'
)
</script>
