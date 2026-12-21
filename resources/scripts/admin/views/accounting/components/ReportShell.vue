<template>
  <BasePage>
    <BasePageHeader :title="title">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem :title="$t('general.home')" to="/admin/dashboard" />
        <BaseBreadcrumbItem :title="$t('accounting.reports')" to="/admin/reports/accounting" />
        <BaseBreadcrumbItem :title="title" to="#" active />
      </BaseBreadcrumb>

      <template #actions>
        <div v-if="!gate" class="flex flex-wrap gap-2">
          <BaseButton variant="primary-outline" :disabled="!hasData" @click="$emit('download', 'csv')">
            <template #left="slotProps">
              <BaseIcon name="TableIcon" :class="slotProps.class" />
            </template>
            {{ $t('accounting.export_csv') }}
          </BaseButton>
          <BaseButton variant="primary" :disabled="!hasData" @click="$emit('download', 'pdf')">
            <template #left="slotProps">
              <BaseIcon name="DownloadIcon" :class="slotProps.class" />
            </template>
            {{ $t('general.download_pdf') }}
          </BaseButton>
        </div>
      </template>
    </BasePageHeader>

    <AccountingGate :gate="gate">
      <div class="p-5 mt-6 bg-white border border-gray-200 rounded-lg shadow">
        <div class="flex flex-wrap items-end gap-4">
          <slot name="filters" />
          <BaseButton variant="primary-outline" :loading="loading" @click="$emit('update')">
            {{ $t('accounting.update_report') }}
          </BaseButton>
        </div>
      </div>

      <div v-if="loading && !hasData" class="py-16 text-center">
        <BaseSpinner class="inline w-8 h-8 text-primary-500" />
      </div>

      <div v-else-if="hasData" class="mt-6" :class="loading ? 'opacity-60' : ''">
        <slot />
      </div>
    </AccountingGate>
  </BasePage>
</template>

<script setup>
import AccountingGate from './AccountingGate.vue'

defineProps({
  title: { type: String, required: true },
  gate: { type: Object, default: null },
  loading: { type: Boolean, default: false },
  hasData: { type: Boolean, default: false },
})

defineEmits(['update', 'download'])
</script>
