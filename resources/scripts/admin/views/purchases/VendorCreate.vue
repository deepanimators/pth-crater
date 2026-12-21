<template>
  <BasePage class="relative">
    <form @submit.prevent="submit">
      <BasePageHeader :title="isEdit ? $t('purchases.edit_vendor') : $t('purchases.new_vendor')" class="mb-5">
        <BaseBreadcrumb>
          <BaseBreadcrumbItem :title="$t('general.home')" to="/admin/dashboard" />
          <BaseBreadcrumbItem :title="$t('navigation.vendors')" to="/admin/purchases/vendors" />
          <BaseBreadcrumbItem :title="isEdit ? $t('purchases.edit_vendor') : $t('purchases.new_vendor')" to="#" active />
        </BaseBreadcrumb>
        <template #actions>
          <BaseButton :loading="saving" :disabled="saving" variant="primary" type="submit">
            <template #left="slotProps">
              <BaseIcon name="SaveIcon" :class="slotProps.class" />
            </template>
            {{ $t('general.save') }}
          </BaseButton>
        </template>
      </BasePageHeader>

      <div class="p-4 bg-white rounded-md shadow md:p-6 grid gap-4 md:grid-cols-2">
        <BaseInputGroup :label="$t('customers.display_name')" required :error="errors.name">
          <BaseInput v-model="form.name" type="text" />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('customers.contact_name')">
          <BaseInput v-model="form.contact_name" type="text" />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('customers.email')">
          <BaseInput v-model="form.email" type="email" />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('customers.phone')">
          <BaseInput v-model="form.phone" type="text" />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('purchases.gstin')">
          <BaseInput v-model="form.gstin" type="text" maxlength="15" placeholder="33ABCDE1234F1Z5" @update:modelValue="form.gstin = (form.gstin || '').toUpperCase()" />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('purchases.pan')">
          <BaseInput v-model="form.pan" type="text" maxlength="10" placeholder="ABCDE1234F" @update:modelValue="form.pan = (form.pan || '').toUpperCase()" />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('customers.website')">
          <BaseInput v-model="form.website" type="text" />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('purchases.payment_terms_days')">
          <BaseInput v-model="form.payment_terms_days" type="number" min="0" />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('purchases.opening_balance')">
          <BaseMoney v-model="openingBalance" />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('purchases.opening_balance_date')">
          <BaseDatePicker v-model="form.opening_balance_date" :calendar-button="true" calendar-button-icon="calendar" />
        </BaseInputGroup>
        <div class="flex items-center md:col-span-2">
          <BaseSwitch v-model="form.is_active" />
          <span class="ml-3 text-sm text-gray-700">{{ $t('purchases.active') }}</span>
        </div>
      </div>

      <div class="grid gap-6 mt-6 md:grid-cols-2">
        <div v-for="kind in ['billing', 'shipping']" :key="kind" class="p-4 bg-white rounded-md shadow md:p-6">
          <div class="flex items-center justify-between mb-4">
            <h3 class="text-lg font-medium text-gray-900">
              {{ kind === 'billing' ? $t('customers.billing_address') : $t('customers.shipping_address') }}
            </h3>
            <BaseButton v-if="kind === 'shipping'" type="button" variant="primary-outline" size="sm" @click="copyBilling">
              {{ $t('customers.copy_billing_address') }}
            </BaseButton>
          </div>
          <div class="grid gap-3">
            <BaseInputGroup :label="$t('general.street_1')">
              <BaseInput v-model="form[kind].address_street_1" type="text" />
            </BaseInputGroup>
            <BaseInputGroup :label="$t('general.street_2')">
              <BaseInput v-model="form[kind].address_street_2" type="text" />
            </BaseInputGroup>
            <div class="grid grid-cols-2 gap-3">
              <BaseInputGroup :label="$t('customers.city')">
                <BaseInput v-model="form[kind].city" type="text" />
              </BaseInputGroup>
              <BaseInputGroup :label="$t('customers.state')">
                <BaseInput v-model="form[kind].state" type="text" />
              </BaseInputGroup>
              <BaseInputGroup :label="$t('customers.zip_code')">
                <BaseInput v-model="form[kind].zip" type="text" />
              </BaseInputGroup>
              <BaseInputGroup :label="$t('customers.country')">
                <BaseMultiselect
                  v-model="form[kind].country_id"
                  :options="globalStore.countries"
                  label="name"
                  value-prop="id"
                  track-by="name"
                  searchable
                  :placeholder="$t('general.select_country')"
                />
              </BaseInputGroup>
            </div>
          </div>
        </div>
      </div>

      <div class="p-4 mt-6 bg-white rounded-md shadow md:p-6">
        <BaseInputGroup :label="$t('general.note')">
          <BaseTextarea v-model="form.notes" :row="3" />
        </BaseInputGroup>
      </div>
    </form>
  </BasePage>
</template>

<script setup>
import { computed, reactive, ref, onMounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { usePurchaseStore } from '@/scripts/admin/stores/purchases'
import { useGlobalStore } from '@/scripts/admin/stores/global'
import { useNotificationStore } from '@/scripts/stores/notification'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const store = usePurchaseStore()
const globalStore = useGlobalStore()
const notificationStore = useNotificationStore()

const isEdit = computed(() => !!route.params.id)
const saving = ref(false)
const errors = reactive({ name: '' })

const blankAddress = () => ({
  address_street_1: '', address_street_2: '', city: '', state: '', zip: '', country_id: null, phone: '',
})

const form = reactive({
  name: '', contact_name: '', email: '', phone: '', website: '', gstin: '', pan: '',
  payment_terms_days: 30, opening_balance: 0, opening_balance_date: '', is_active: true, notes: '',
  billing: blankAddress(), shipping: blankAddress(),
})

// BaseMoney works in major units; the API wants minor units (paise).
const openingBalance = computed({
  get: () => (Number(form.opening_balance) || 0) / 100,
  set: (v) => (form.opening_balance = Math.round((Number(v) || 0) * 100)),
})

onMounted(async () => {
  if (!globalStore.countries.length) await globalStore.fetchCountries()
  if (isEdit.value) {
    const { data } = await store.show('vendors', route.params.id)
    const v = data.data
    Object.keys(form).forEach((k) => {
      if (k === 'billing' || k === 'shipping') {
        if (v[k]) Object.assign(form[k], v[k])
      } else if (v[k] !== undefined && v[k] !== null) {
        form[k] = v[k]
      }
    })
  }
})

function copyBilling() {
  Object.assign(form.shipping, form.billing)
}

async function submit() {
  errors.name = form.name ? '' : t('validation.required')
  if (errors.name) return

  const payload = { ...form, payment_terms_days: Number(form.payment_terms_days) || 0 }
  if (!payload.opening_balance_date) delete payload.opening_balance_date
  saving.value = true
  try {
    if (isEdit.value) await store.update('vendors', route.params.id, payload)
    else await store.create('vendors', payload)
    notificationStore.showNotification({ type: 'success', message: t('purchases.vendor_saved') })
    router.push('/admin/purchases/vendors')
  } catch (e) {
    /* error toast shown by the store */
  } finally {
    saving.value = false
  }
}
</script>
