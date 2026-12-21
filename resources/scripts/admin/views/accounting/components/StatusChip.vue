<template>
  <span
    class="inline-flex items-center px-2 py-0.5 text-xs font-medium rounded-full"
    :class="ok ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'"
  >
    {{ ok ? okText : badText }}
  </span>
</template>

<script setup>
defineProps({
  ok: { type: Boolean, default: false },
  okText: { type: String, default: '' },
  badText: { type: String, default: '' },
})
</script>
