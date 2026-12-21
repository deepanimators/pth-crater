<template>
  <BaseModal :show="show" @close="$emit('close')">
    <template #header>
      <div class="flex justify-between w-full">
        {{ isEdit ? $t('banking.edit_bank_account') : $t('banking.new_bank_account') }}
        <BaseIcon name="XIcon" class="w-6 h-6 text-gray-500 cursor-pointer" @click="$emit('close')" />
      </div>
    </template>

    <form @submit.prevent="submit">
      <div class="p-8 sm:p-6">
        <BaseInputGrid>
          <BaseInputGroup :label="$t('banking.account_name')" :error="errors.name" required>
            <BaseInput v-model="form.name" :invalid="!!errors.name" type="text" />
          </BaseInputGroup>

          <BaseInputGroup v-if="!isEdit" :label="$t('banking.account_kind')">
            <BaseMultiselect
              v-model="form.kind"
              :options="kindOptions"
              value-prop="value"
              label="label"
              track-by="label"
              :can-deselect="false"
            />
          </BaseInputGroup>

          <BaseInputGroup :label="$t('banking.institution')" :error="errors.institution">
            <BaseInput v-model="form.institution" type="text" :placeholder="$t('banking.institution_placeholder')" />
          </BaseInputGroup>

          <BaseInputGroup :label="$t('banking.last4')" :error="errors.last4" :help-text="$t('banking.last4_help')">
            <BaseInput v-model="form.last4" type="text" maxlength="10" />
          </BaseInputGroup>
        </BaseInputGrid>

        <div v-if="isEdit" class="mt-4">
          <BaseSwitch v-model="form.is_active" :label-right="$t('banking.account_active')" />
        </div>

        <div v-if="canPlaid && !isEdit" class="pt-4 mt-6 border-t border-gray-200">
          <p class="mb-2 text-sm text-gray-500">{{ $t('banking.plaid_hint') }}</p>
          <BaseButton type="button" variant="primary-outline" :loading="plaidLoading" @click="connectPlaid">
            {{ $t('banking.connect_plaid') }}
          </BaseButton>
        </div>
      </div>

      <div class="z-0 flex justify-end p-4 border-t border-gray-200 border-solid">
        <BaseButton type="button" variant="primary-outline" class="mr-3" @click="$emit('close')">
          {{ $t('general.cancel') }}
        </BaseButton>
        <BaseButton :loading="saving" :disabled="saving" variant="primary" type="submit">
          <template #left="slotProps">
            <BaseIcon v-if="!saving" name="SaveIcon" :class="slotProps.class" />
          </template>
          {{ isEdit ? $t('general.update') : $t('general.save') }}
        </BaseButton>
      </div>
    </form>
  </BaseModal>
</template>

<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useBankingStore } from '@/scripts/admin/stores/accounting/banking'
import { notifyError, notifySuccess } from '@/scripts/helpers/accounting'

const props = defineProps({
  show: { type: Boolean, default: false },
  account: { type: Object, default: null },
  plaidConfigured: { type: Boolean, default: false },
})

const emit = defineEmits(['close', 'saved'])
const { t } = useI18n()
const store = useBankingStore()

const saving = ref(false)
const plaidLoading = ref(false)
const errors = reactive({})
const form = reactive({ name: '', kind: 'bank', institution: '', last4: '', is_active: true })

const isEdit = computed(() => !!props.account)
const canPlaid = computed(() => props.plaidConfigured)
const kindOptions = computed(() => [
  { value: 'bank', label: t('banking.kind_bank') },
  { value: 'cash', label: t('banking.kind_cash') },
])

watch(
  () => props.show,
  (open) => {
    if (!open) return

    Object.keys(errors).forEach((k) => delete errors[k])
    form.name = props.account ? props.account.name : ''
    form.kind = 'bank'
    form.institution = props.account ? props.account.institution || '' : ''
    form.last4 = props.account ? props.account.last4 || '' : ''
    form.is_active = props.account ? !!props.account.is_active : true
  },
  { immediate: true }
)

async function submit() {
  Object.keys(errors).forEach((k) => delete errors[k])

  if (!String(form.name).trim()) {
    errors.name = t('validation.required')

    return
  }

  saving.value = true

  try {
    const payload = {
      name: String(form.name).trim(),
      institution: form.institution || null,
      last4: form.last4 || null,
    }

    if (isEdit.value) {
      await store.updateBankAccount(props.account.id, { ...payload, is_active: form.is_active })
    } else {
      await store.createBankAccount({ ...payload, kind: form.kind })
    }

    notifySuccess(t('banking.account_saved'))
    emit('saved')
    emit('close')
  } catch (err) {
    const data = err.response && err.response.data

    if (data && data.errors) {
      Object.keys(data.errors).forEach((k) => (errors[k] = data.errors[k][0]))
    } else {
      notifyError(err)
    }
  } finally {
    saving.value = false
  }
}

// ------------------------------------------------------------- Plaid (only offered when the server is configured)

function loadPlaid() {
  return new Promise((resolve, reject) => {
    if (window.Plaid) return resolve(window.Plaid)

    const s = document.createElement('script')
    s.src = 'https://cdn.plaid.com/link/v2/stable/link-initialize.js'
    s.onload = () => resolve(window.Plaid)
    s.onerror = () => reject(new Error('Plaid could not be loaded'))
    document.head.appendChild(s)
  })
}

async function connectPlaid() {
  plaidLoading.value = true

  try {
    const { data } = await store.plaidLinkToken()
    const Plaid = await loadPlaid()

    Plaid.create({
      token: data.link_token,
      onSuccess: async (publicToken, metadata) => {
        try {
          const account = metadata.accounts && metadata.accounts[0]

          await store.plaidExchange({
            public_token: publicToken,
            plaid_account_id: account ? account.id : undefined,
            name: (account && account.name) || form.name || undefined,
          })

          notifySuccess(t('banking.account_saved'))
          emit('saved')
          emit('close')
        } catch (err) {
          notifyError(err)
        }
      },
    }).open()
  } catch (err) {
    notifyError(err)
  } finally {
    plaidLoading.value = false
  }
}
</script>
