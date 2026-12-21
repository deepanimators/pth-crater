<template>
  <BaseModal :show="show" @close="$emit('close')">
    <template #header>
      <div class="flex justify-between w-full">
        {{ isEdit ? $t('accounting.edit_account') : $t('accounting.new_account') }}
        <BaseIcon
          name="XIcon"
          class="w-6 h-6 text-gray-500 cursor-pointer"
          @click="$emit('close')"
        />
      </div>
    </template>

    <form @submit.prevent="submit">
      <div class="p-8 sm:p-6">
        <p v-if="isSystem" class="flex items-center mb-4 text-sm text-gray-500">
          <BaseIcon name="LockClosedIcon" class="w-4 h-4 mr-2" />
          {{ $t('accounting.system_account') }}
        </p>

        <BaseInputGrid>
          <BaseInputGroup :label="$t('accounting.code')" :error="errors.code" required>
            <BaseInput
              v-model="form.code"
              :invalid="!!errors.code"
              :disabled="isSystem"
              type="text"
              maxlength="20"
            />
          </BaseInputGroup>

          <BaseInputGroup :label="$t('accounting.name')" :error="errors.name" required>
            <BaseInput v-model="form.name" :invalid="!!errors.name" type="text" />
          </BaseInputGroup>

          <BaseInputGroup :label="$t('accounting.type')" :error="errors.type" required>
            <BaseMultiselect
              v-model="form.type"
              :options="typeOptions"
              value-prop="value"
              label="label"
              track-by="label"
              :can-deselect="false"
              :disabled="isSystem || typeLocked"
              @update:modelValue="onTypeChange"
            />
          </BaseInputGroup>

          <BaseInputGroup :label="$t('accounting.parent_account')" :error="errors.parent_id">
            <AccountSelect
              v-model="form.parent_id"
              :types="form.type ? [form.type] : []"
              include-groups
              :exclude-id="account && account.id"
              :disabled="isSystem"
              :placeholder="$t('accounting.no_parent')"
              can-deselect
            />
          </BaseInputGroup>
        </BaseInputGrid>

        <BaseInputGroup :label="$t('accounting.description')" class="mt-4">
          <BaseTextarea v-model="form.description" rows="3" />
        </BaseInputGroup>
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
import { useAccountingStore } from '@/scripts/admin/stores/accounting/accounting'
import { ACCOUNT_TYPES, notifyError, notifySuccess } from '@/scripts/helpers/accounting'
import AccountSelect from './AccountSelect.vue'

const props = defineProps({
  show: { type: Boolean, default: false },
  /** account being edited (null = create) */
  account: { type: Object, default: null },
  /** preset for "add sub-account": the parent */
  parent: { type: Object, default: null },
})

const emit = defineEmits(['close', 'saved'])
const { t } = useI18n()
const store = useAccountingStore()

const saving = ref(false)
const errors = reactive({})
const form = reactive({ code: '', name: '', type: 'expense', parent_id: null, description: '' })

const isEdit = computed(() => !!props.account)
const isSystem = computed(() => !!(props.account && props.account.is_system))
const typeLocked = computed(() => !!props.parent && !isEdit.value)

const typeOptions = computed(() =>
  ACCOUNT_TYPES.map((value) => ({ value, label: t(`accounting.types.${value}`) }))
)

watch(
  () => props.show,
  (open) => {
    if (!open) return

    Object.keys(errors).forEach((k) => delete errors[k])

    if (props.account) {
      form.code = props.account.code
      form.name = props.account.name
      form.type = props.account.type
      form.parent_id = props.account.parent_id || null
      form.description = props.account.description || ''
    } else {
      form.code = ''
      form.name = ''
      form.type = props.parent ? props.parent.type : 'expense'
      form.parent_id = props.parent ? props.parent.id : null
      form.description = ''
    }
  },
  { immediate: true }
)

function onTypeChange() {
  // a parent must have the same type as the account
  form.parent_id = null
}

function validate() {
  Object.keys(errors).forEach((k) => delete errors[k])
  const required = t('validation.required')

  if (!String(form.code).trim()) errors.code = required
  else if (!/^[A-Za-z0-9._-]+$/.test(form.code)) errors.code = t('accounting.code_format')
  if (!String(form.name).trim()) errors.name = required
  if (!form.type) errors.type = required

  return Object.keys(errors).length === 0
}

async function submit() {
  if (!validate()) return

  saving.value = true

  try {
    const payload = {
      code: String(form.code).trim(),
      name: String(form.name).trim(),
      type: form.type,
      parent_id: form.parent_id || null,
      description: form.description || null,
    }

    if (isEdit.value) {
      await store.updateAccount(props.account.id, payload)
    } else {
      await store.createAccount(payload)
    }

    notifySuccess(t('accounting.account_saved'))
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
</script>
