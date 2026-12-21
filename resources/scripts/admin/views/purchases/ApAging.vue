<template>
  <BasePage>
    <BasePageHeader :title="$t('purchases.ap_aging')">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem :title="$t('general.home')" to="/admin/dashboard" />
        <BaseBreadcrumbItem :title="$t('navigation.vendors')" to="/admin/purchases/vendors" />
        <BaseBreadcrumbItem :title="$t('purchases.ap_aging')" to="#" active />
      </BaseBreadcrumb>
      <template #actions>
        <BaseButton variant="primary-outline" :loading="exporting" @click="exportCsv">{{ $t('purchases.export_csv') }}</BaseButton>
      </template>
    </BasePageHeader>

    <ModuleLockedState v-if="lock" :lock="lock" class="mt-6" />
    <template v-else>
      <div class="flex flex-wrap items-end gap-4 mt-5">
        <BaseInputGroup :label="$t('purchases.as_of')">
          <BaseDatePicker v-model="asOf" :calendar-button="true" calendar-button-icon="calendar" />
        </BaseInputGroup>
        <BaseButton variant="primary" @click="load">{{ $t('reports.update_report') }}</BaseButton>
      </div>

      <div v-if="report" class="mt-5 overflow-x-auto bg-white rounded-md shadow">
        <table class="min-w-full text-sm">
          <thead class="text-left text-gray-500 bg-gray-50">
            <tr>
              <th class="px-4 py-2">{{ $t('purchases.vendor') }}</th>
              <th v-for="b in buckets" :key="b.key" class="px-4 py-2 text-right">{{ b.label }}</th>
              <th class="px-4 py-2 text-right">{{ $t('invoices.total') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="v in report.vendors" :key="v.vendor_id || v.vendor_name" class="border-t">
              <td class="px-4 py-2 font-medium">{{ v.vendor_name }}</td>
              <td v-for="b in buckets" :key="b.key" class="px-4 py-2 text-right"><BaseFormatMoney :amount="v[b.key] || 0" /></td>
              <td class="px-4 py-2 font-semibold text-right"><BaseFormatMoney :amount="v.total || 0" /></td>
            </tr>
            <tr v-if="!report.vendors.length"><td :colspan="buckets.length + 2" class="px-4 py-6 text-center text-gray-500">{{ $t('purchases.no_bills') }}</td></tr>
          </tbody>
          <tfoot v-if="report.vendors.length" class="font-semibold border-t-2 bg-gray-50">
            <tr>
              <td class="px-4 py-2">{{ $t('invoices.total') }}</td>
              <td v-for="b in buckets" :key="b.key" class="px-4 py-2 text-right"><BaseFormatMoney :amount="report.totals[b.key] || 0" /></td>
              <td class="px-4 py-2 text-right"><BaseFormatMoney :amount="report.totals.total || 0" /></td>
            </tr>
          </tfoot>
        </table>
      </div>

      <div v-if="report" class="p-4 mt-4 text-sm bg-white rounded-md shadow">
        <div class="flex justify-between"><span class="text-gray-500">{{ $t('purchases.ledger_payable') }}</span><BaseFormatMoney :amount="report.ledger_ap_balance || 0" /></div>
        <div class="flex justify-between mt-1"><span class="text-gray-500">{{ $t('purchases.difference') }}</span><BaseFormatMoney :amount="report.difference || 0" /></div>
      </div>
    </template>
  </BasePage>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import axios from 'axios'
import moment from 'moment'
import { usePurchaseStore } from '@/scripts/admin/stores/purchases'
import { handleError } from '@/scripts/helpers/error-handling'
import { getModuleLock } from '@/scripts/helpers/module-locked'
import ModuleLockedState from '@/scripts/components/ModuleLockedState.vue'

const { t } = useI18n()
const store = usePurchaseStore()
const asOf = ref(moment().format('YYYY-MM-DD'))
const report = ref(null)
const lock = ref(null)
const exporting = ref(false)

const buckets = computed(() => [
  { key: 'current', label: t('purchases.current') },
  { key: 'd1_30', label: '1–30' },
  { key: 'd31_60', label: '31–60' },
  { key: 'd61_90', label: '61–90' },
  { key: 'd90_plus', label: '90+' },
])

async function load() {
  try {
    const { data } = await store.apAging({ as_of: asOf.value, format: 'json' })
    report.value = data.data
  } catch (err) {
    lock.value = getModuleLock(err)
    if (!lock.value) handleError(err)
  }
}

// authenticated download (session cookie) -> blob -> file
async function exportCsv() {
  exporting.value = true
  try {
    const res = await axios.get('/api/v1/accounting/reports/ap-aging', { params: { as_of: asOf.value, format: 'csv' }, responseType: 'blob' })
    const url = URL.createObjectURL(res.data)
    const a = document.createElement('a')
    a.href = url
    a.download = `ap-aging-${asOf.value}.csv`
    document.body.appendChild(a)
    a.click()
    a.remove()
    URL.revokeObjectURL(url)
  } catch (err) {
    handleError(err)
  } finally {
    exporting.value = false
  }
}

onMounted(load)
</script>
