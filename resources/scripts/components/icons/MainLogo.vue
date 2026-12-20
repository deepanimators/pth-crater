<template>
  <img
    :src="isWhite ? whiteLogo : colorLogo"
    alt="TUC Now Solutions"
    class="object-contain"
  />
</template>

<script setup>
import { computed } from 'vue'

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

const isWhite = computed(
  () => props.lightColor === 'white' && props.darkColor === 'white'
)
</script>
