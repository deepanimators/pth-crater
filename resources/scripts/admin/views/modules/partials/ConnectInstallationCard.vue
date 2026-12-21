<template>
  <BaseCard class="mt-6">
    <button
      type="button"
      class="flex items-center justify-between w-full text-left"
      :aria-expanded="open"
      @click="open = !open"
    >
      <span>
        <span class="block text-lg font-medium text-gray-900">
          {{ $t('modules.connect_installation') }}
        </span>
        <span v-if="!open" class="block mt-1 text-sm text-gray-500">
          {{ connected ? $t('modules.update_token') : $t('modules.not_connected') }}
        </span>
      </span>
      <BaseIcon
        name="ChevronDownIcon"
        class="w-5 h-5 text-gray-400 transition-transform"
        :class="open ? 'rotate-180' : ''"
      />
    </button>

    <div v-if="open">
      <p class="mt-3 text-sm text-gray-500">
        {{ $t('modules.api_token_description', { url: displayUrl }) }}
      </p>

      <form class="max-w-xl mt-4" @submit.prevent="submit">
        <BaseInputGroup
          :label="$t('modules.api_token')"
          required
          :error="v$.token.$error && v$.token.$errors[0].$message"
        >
          <BaseInput
            v-model="form.token"
            type="password"
            autocomplete="off"
            :invalid="v$.token.$error"
            @input="v$.token.$touch()"
          />
        </BaseInputGroup>

        <div class="flex flex-wrap items-center gap-3 mt-6">
          <BaseButton :loading="saving" type="submit">
            <template #left="slotProps">
              <BaseIcon name="SaveIcon" :class="slotProps.class" />
            </template>
            {{ $t('general.save') }}
          </BaseButton>

          <a :href="signupUrl" target="_blank" rel="noopener">
            <BaseButton variant="primary-outline" type="button">
              {{ $t('modules.sign_up_get_token') }}
            </BaseButton>
          </a>
        </div>
      </form>
    </div>
  </BaseCard>
</template>

<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { useVuelidate } from '@vuelidate/core'
import { required, minLength, helpers } from '@vuelidate/validators'
import { useI18n } from 'vue-i18n'

const props = defineProps({
  connected: { type: Boolean, default: false },
  baseUrl: { type: String, default: '' },
  saving: { type: Boolean, default: false },
  // parent opens the card when a purchase needs a connection
  forceOpen: { type: Number, default: 0 },
})

const emit = defineEmits(['connect'])

const { t } = useI18n()

// open while not connected, collapsed once connected
const open = ref(!props.connected)
watch(
  () => props.connected,
  (isConnected) => {
    open.value = !isConnected
  }
)
watch(
  () => props.forceOpen,
  () => {
    open.value = true
  }
)

const form = reactive({ token: '' })

const rules = computed(() => ({
  token: {
    required: helpers.withMessage(t('validation.required'), required),
    minLength: helpers.withMessage(
      t('validation.name_min_length', { count: 16 }),
      minLength(16)
    ),
  },
}))

const v$ = useVuelidate(rules, form)

const displayUrl = computed(() =>
  (props.baseUrl || 'https://tucnow.in').replace(/^https?:\/\//, '').replace(/\/$/, '')
)

const signupUrl = computed(
  () => `${(props.baseUrl || 'https://tucnow.in').replace(/\/$/, '')}/signup`
)

function submit() {
  v$.value.$touch()
  if (v$.value.$invalid) return

  emit('connect', form.token.trim())
}

// the parent clears the field after a successful connect
defineExpose({
  reset() {
    form.token = ''
    v$.value.$reset()
  },
})
</script>
