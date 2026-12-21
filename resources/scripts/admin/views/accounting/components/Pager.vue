<template>
  <div v-if="lastPage > 1" class="flex items-center justify-between mt-4 text-sm text-gray-600">
    <span>{{ $t('accounting.page_of', { page, last: lastPage, total }) }}</span>
    <div class="flex space-x-2">
      <BaseButton variant="primary-outline" size="sm" :disabled="page <= 1" @click="$emit('change', page - 1)">
        {{ $t('accounting.previous') }}
      </BaseButton>
      <BaseButton variant="primary-outline" size="sm" :disabled="page >= lastPage" @click="$emit('change', page + 1)">
        {{ $t('accounting.next') }}
      </BaseButton>
    </div>
  </div>
</template>

<script setup>
defineProps({
  page: { type: Number, default: 1 },
  lastPage: { type: Number, default: 1 },
  total: { type: Number, default: 0 },
})

defineEmits(['change'])
</script>
