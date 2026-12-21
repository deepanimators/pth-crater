<template>
  <BasePage>
    <BasePageHeader :title="$t('accounting.reports')">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem :title="$t('general.home')" to="/admin/dashboard" />
        <BaseBreadcrumbItem :title="$t('accounting.reports')" to="#" active />
      </BaseBreadcrumb>
    </BasePageHeader>

    <p class="mt-4 text-sm text-gray-500">{{ $t('accounting.reports_intro') }}</p>

    <div class="grid gap-5 mt-6 sm:grid-cols-2 lg:grid-cols-3">
      <router-link
        v-for="r in reports"
        :key="r.slug"
        :to="`/admin/reports/accounting/${r.slug}`"
        class="flex items-start p-5 bg-white border border-gray-200 rounded-lg shadow hover:border-primary-400"
      >
        <span class="flex items-center justify-center w-10 h-10 mr-4 rounded-full shrink-0 bg-primary-50 text-primary-500">
          <BaseIcon :name="r.icon" class="w-5 h-5" />
        </span>
        <span>
          <span class="block font-semibold text-gray-900">{{ $t(`accounting.reports_list.${r.key}`) }}</span>
          <span class="block mt-1 text-sm text-gray-500">{{ $t(`accounting.reports_list.${r.key}_desc`) }}</span>
        </span>
      </router-link>
    </div>
  </BasePage>
</template>

<script setup>
const reports = [
  { slug: 'trial-balance', key: 'trial_balance', icon: 'ScaleIcon' },
  { slug: 'balance-sheet', key: 'balance_sheet', icon: 'ViewGridIcon' },
  { slug: 'income-statement', key: 'income_statement', icon: 'TrendingUpIcon' },
  { slug: 'cash-flow', key: 'cash_flow', icon: 'CashIcon' },
  { slug: 'general-ledger', key: 'general_ledger', icon: 'BookOpenIcon' },
  { slug: 'ar-aging', key: 'ar_aging', icon: 'ClockIcon' },
]
</script>
