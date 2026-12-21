<template>
  <BaseModal :show="show" @close="$emit('close')">
    <template #header>
      <div class="flex justify-between w-full">
        {{ isEdit ? $t('banking.edit_category') : $t('banking.new_category') }}
        <BaseIcon name="XIcon" class="w-6 h-6 text-gray-500 cursor-pointer" @click="$emit('close')" />
      </div>
    </template>

    <form @submit.prevent="submit">
      <div class="p-8 sm:p-6">
        <BaseInputGrid>
          <BaseInputGroup :label="$t('accounting.name')" :error="errors.name" required>
            <BaseInput v-model="form.name" :invalid="!!errors.name" type="text" />
          </BaseInputGroup>

          <BaseInputGroup v-if="!isEdit" :label="$t('accounting.type')" :error="errors.type" required>
            <BaseMultiselect
              v-model="form.type"
              :options="typeOptions"
              value-prop="value"
              label="label"
              track-by="label"
              :can-deselect="false"
            />
          </BaseInputGroup>
        </BaseInputGrid>

        <BaseInputGroup :label="$t('accounting.description')" class="mt-4">
          <BaseTextarea v-model="form.description" rows="3" />
        </BaseInputGroup>

        <div v-if="isEdit" class="mt-4">
          <BaseSwitch v-model="form.is_active" :label-right="$t('banking.account_active')" />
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

const props = defineProps({
  show: { type: Boolean, default: false },
  category: { type: Object, default: null },
})

const emit = defineEmits(['close', 'saved'])
const { t } = useI18n()
const store = useBankingStore()

const saving = ref(false)
const errors = reactive({})
const form = reactive({ name: '', type: 'expense', description: '', is_active: true })
const isEdit = computed(() => !!props.category)

const typeOptions = computed(() =>
  ['expense', 'income', 'liability', 'equity'].map((value) => ({ value, label: t(`accounting.types.${value}`) }))
)

watch(
  () => props.show,
  (open) => {
    if (!open) return

    Object.keys(errors).forEach((k) => delete errors[k])
    form.name = props.category ? props.category.name : ''
    form.type = props.category ? props.category.type : 'expense'
    form.description = ''
    form.is_active = props.category ? !!props.category.is_active : true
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
    if (isEdit.value) {
      await store.updateCategory(props.category.id, {
        name: String(form.name).trim(),
        is_active: form.is_active,
      })
    } else {
      await store.createCategory({
        name: String(form.name).trim(),
        type: form.type,
        description: form.description || null,
      })
    }

    notifySuccess(t('banking.category_saved'))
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
