<template>
  <BaseModal :show="show" @close="$emit('close')">
    <template #header>
      <div class="flex justify-between w-full">
        {{ isEdit ? $t('banking.edit_rule') : $t('banking.new_rule') }}
        <BaseIcon name="XIcon" class="w-6 h-6 text-gray-500 cursor-pointer" @click="$emit('close')" />
      </div>
    </template>

    <form @submit.prevent="submit">
      <div class="p-8 sm:p-6">
        <BaseInputGrid>
          <BaseInputGroup :label="$t('banking.rule_name')" :error="errors.name">
            <BaseInput v-model="form.name" type="text" :placeholder="$t('banking.rule_name_placeholder')" />
          </BaseInputGroup>

          <BaseInputGroup :label="$t('banking.match_type')" :error="errors.match_type" required>
            <BaseMultiselect
              v-model="form.match_type"
              :options="matchOptions"
              value-prop="value"
              label="label"
              track-by="label"
              :can-deselect="false"
            />
          </BaseInputGroup>

          <BaseInputGroup :label="$t('banking.pattern')" :error="errors.pattern" required>
            <BaseInput v-model="form.pattern" :invalid="!!errors.pattern" type="text" maxlength="255" />
          </BaseInputGroup>

          <BaseInputGroup :label="$t('banking.direction')" :error="errors.direction">
            <BaseMultiselect
              v-model="form.direction"
              :options="directionOptions"
              value-prop="value"
              label="label"
              track-by="label"
              :can-deselect="false"
            />
          </BaseInputGroup>

          <BaseInputGroup :label="$t('banking.category')" :error="errors.account_id" required>
            <AccountSelect v-model="form.account_id" :invalid="!!errors.account_id" />
          </BaseInputGroup>

          <BaseInputGroup :label="$t('banking.priority')" :error="errors.priority" :help-text="$t('banking.priority_help')">
            <BaseInput v-model="form.priority" type="number" min="1" max="100000" />
          </BaseInputGroup>
        </BaseInputGrid>

        <div class="mt-4">
          <BaseSwitch v-model="form.is_active" :label-right="$t('banking.rule_active')" />
        </div>
      </div>

      <div class="z-0 flex justify-end p-4 border-t border-gray-200 border-solid">
        <BaseButton type="button" variant="primary-outline" class="mr-3" @click="$emit('close')">
          {{ $t('general.cancel') }}
        </BaseButton>
        <BaseButton :loading="saving" :disabled="saving" variant="primary" type="submit">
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
import AccountSelect from './AccountSelect.vue'

const props = defineProps({
  show: { type: Boolean, default: false },
  rule: { type: Object, default: null },
})

const emit = defineEmits(['close', 'saved'])
const { t } = useI18n()
const store = useBankingStore()

const saving = ref(false)
const errors = reactive({})
const form = reactive({ name: '', match_type: 'contains', pattern: '', direction: 'any', account_id: null, priority: 100, is_active: true })
const isEdit = computed(() => !!props.rule)

const matchOptions = computed(() =>
  ['contains', 'starts_with', 'regex'].map((value) => ({ value, label: t(`banking.match_types.${value}`) }))
)
const directionOptions = computed(() =>
  ['any', 'in', 'out'].map((value) => ({ value, label: t(`banking.directions.${value}`) }))
)

watch(
  () => props.show,
  (open) => {
    if (!open) return

    Object.keys(errors).forEach((k) => delete errors[k])
    const r = props.rule

    form.name = r ? r.name || '' : ''
    form.match_type = r ? r.match_type : 'contains'
    form.pattern = r ? r.pattern : ''
    form.direction = r ? r.direction : 'any'
    form.account_id = r ? r.account_id : null
    form.priority = r ? r.priority : 100
    form.is_active = r ? !!r.is_active : true
  },
  { immediate: true }
)

async function submit() {
  Object.keys(errors).forEach((k) => delete errors[k])

  if (!String(form.pattern).trim()) errors.pattern = t('validation.required')
  if (!form.account_id) errors.account_id = t('validation.required')
  if (Object.keys(errors).length) return

  saving.value = true

  try {
    const payload = {
      name: form.name || null,
      match_type: form.match_type,
      pattern: String(form.pattern).trim(),
      direction: form.direction,
      account_id: form.account_id,
      priority: Number(form.priority) || 100,
      is_active: form.is_active,
    }

    if (isEdit.value) {
      await store.updateRule(props.rule.id, payload)
    } else {
      await store.createRule(payload)
    }

    notifySuccess(t('banking.rule_saved'))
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
