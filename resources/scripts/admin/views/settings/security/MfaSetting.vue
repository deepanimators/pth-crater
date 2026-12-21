<template>
  <BaseSettingCard :title="$t('mfa.title')" :description="$t('mfa.description')">
    <div class="pb-8 ml-0 w-full max-w-3xl">
      <p class="mb-4 text-sm font-medium text-gray-700">
        {{ status.enrolled ? $t('mfa.status_on') : $t('mfa.status_off') }}
      </p>

      <!-- enrol -->
      <div v-if="!status.enrolled && !enrolment">
        <BaseButton :loading="busy" @click="startEnrolment">
          {{ $t('mfa.enable') }}
        </BaseButton>
      </div>

      <div v-if="enrolment" class="space-y-4">
        <p class="text-sm text-gray-600">{{ $t('mfa.scan_hint') }}</p>
        <BaseInputGroup :label="$t('mfa.secret_label')">
          <BaseInput :model-value="enrolment.secret" readonly />
        </BaseInputGroup>
        <a :href="enrolment.otpauth_uri" class="text-sm underline text-primary-600">
          {{ $t('mfa.open_app_link') }}
        </a>
        <BaseInputGroup :label="$t('mfa.code_label')" :error="error">
          <BaseInput v-model="code" inputmode="numeric" autocomplete="one-time-code" maxlength="8" />
        </BaseInputGroup>
        <BaseButton :loading="busy" @click="confirm">{{ $t('mfa.confirm') }}</BaseButton>
      </div>

      <!-- recovery codes (shown once) -->
      <div v-if="recoveryCodes.length" class="mt-6">
        <h4 class="text-sm font-semibold text-gray-900">{{ $t('mfa.recovery_title') }}</h4>
        <p class="mb-2 text-sm text-gray-600">{{ $t('mfa.recovery_hint') }}</p>
        <ul class="grid grid-cols-2 gap-2 font-mono text-sm">
          <li v-for="c in recoveryCodes" :key="c" class="px-2 py-1 bg-gray-100 rounded">{{ c }}</li>
        </ul>
      </div>

      <!-- manage -->
      <div v-if="status.enrolled" class="mt-6 space-y-4">
        <p class="text-sm text-gray-600">
          {{ $t('mfa.recovery_left', { count: status.recovery_codes_left }) }}
        </p>
        <BaseInputGroup :label="$t('mfa.password_label')">
          <BaseInput v-model="password" type="password" autocomplete="current-password" />
        </BaseInputGroup>
        <BaseInputGroup :label="$t('mfa.code_label')" :error="error">
          <BaseInput v-model="code" inputmode="numeric" autocomplete="one-time-code" />
        </BaseInputGroup>
        <div class="flex gap-3">
          <BaseButton variant="primary-outline" :loading="busy" @click="regenerate">
            {{ $t('mfa.regenerate') }}
          </BaseButton>
          <BaseButton variant="danger" :loading="busy" @click="disable">
            {{ $t('mfa.disable') }}
          </BaseButton>
        </div>
      </div>
    </div>
  </BaseSettingCard>
</template>

<script setup>
import { onMounted, reactive, ref } from 'vue'
import { mfaService } from '@/scripts/services/mfa'

const status = reactive({ enrolled: false, recovery_codes_left: 0 })
const enrolment = ref(null)
const recoveryCodes = ref([])
const code = ref('')
const password = ref('')
const error = ref('')
const busy = ref(false)

async function run(fn) {
  busy.value = true
  error.value = ''
  try {
    return await fn()
  } catch (e) {
    error.value = e?.response?.data?.errors?.code?.[0] || e?.response?.data?.message || ''
    return null
  } finally {
    busy.value = false
  }
}

async function refresh() {
  Object.assign(status, (await mfaService.status()).data)
}

async function startEnrolment() {
  const res = await run(() => mfaService.enroll())
  if (res) enrolment.value = res.data
}

async function confirm() {
  const res = await run(() => mfaService.confirm(code.value))
  if (res) {
    recoveryCodes.value = res.data.recovery_codes
    enrolment.value = null
    code.value = ''
    await refresh()
  }
}

async function regenerate() {
  const res = await run(() => mfaService.regenerateRecoveryCodes(password.value, code.value))
  if (res) {
    recoveryCodes.value = res.data.recovery_codes
    code.value = ''
    await refresh()
  }
}

async function disable() {
  const res = await run(() => mfaService.disable(password.value, code.value))
  if (res) {
    recoveryCodes.value = []
    password.value = code.value = ''
    await refresh()
  }
}

onMounted(refresh)
</script>
