<template>
  <div class="max-w-sm mx-auto mt-16 space-y-4">
    <h2 class="text-lg font-semibold text-gray-900">
      {{ required === 'enrol' ? $t('mfa.enrolment_required_title') : $t('mfa.challenge_title') }}
    </h2>
    <p class="text-sm text-gray-600">
      {{ required === 'enrol' ? $t('mfa.enrolment_required_hint') : $t('mfa.challenge_hint') }}
    </p>
    <template v-if="required !== 'enrol'">
      <BaseInputGroup :label="$t('mfa.code_label')" :error="error">
        <BaseInput v-model="code" autocomplete="one-time-code" @keyup.enter="verify" />
      </BaseInputGroup>
      <BaseButton :loading="busy" @click="verify">{{ $t('mfa.verify') }}</BaseButton>
    </template>
  </div>
</template>

<script setup>
import { ref } from 'vue'
import { mfaService } from '@/scripts/services/mfa'

// `required` is 'challenge' (403 mfa_required) or 'enrol' (403 mfa_enrolment_required).
defineProps({ required: { type: String, default: 'challenge' } })
const emit = defineEmits(['verified'])

const code = ref('')
const error = ref('')
const busy = ref(false)

async function verify() {
  busy.value = true
  error.value = ''
  try {
    await mfaService.challenge(code.value)
    emit('verified')
  } catch (e) {
    error.value = e?.response?.data?.errors?.code?.[0] || ''
  } finally {
    busy.value = false
  }
}
</script>
