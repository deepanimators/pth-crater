<template>
  <form @submit.prevent="submitData">
    <div class="px-8 py-6">
      <BaseInputGrid>
        <BaseInputGroup
          :label="$t('settings.disk.name')"
          :error="v$.r2DiskConfig.name.$error && v$.r2DiskConfig.name.$errors[0].$message"
          required
        >
          <BaseInput
            v-model="diskStore.r2DiskConfig.name"
            type="text"
            name="name"
            :invalid="v$.r2DiskConfig.name.$error"
            @input="v$.r2DiskConfig.name.$touch()"
          />
        </BaseInputGroup>

        <BaseInputGroup
          :label="$tc('settings.disk.driver')"
          :error="
            v$.r2DiskConfig.selected_driver.$error &&
            v$.r2DiskConfig.selected_driver.$errors[0].$message
          "
          required
        >
          <BaseMultiselect
            v-model="selected_driver"
            :invalid="v$.r2DiskConfig.selected_driver.$error"
            value-prop="value"
            :options="disks"
            searchable
            label="name"
            :can-deselect="false"
            track-by="name"
            @update:modelValue="onChangeDriver"
          />
        </BaseInputGroup>

        <BaseInputGroup
          :label="$t('settings.disk.r2_account_id')"
          :help-text="$t('settings.disk.r2_account_id_hint')"
          :error="
            v$.r2DiskConfig.account_id.$error &&
            v$.r2DiskConfig.account_id.$errors[0].$message
          "
        >
          <BaseInput
            v-model.trim="diskStore.r2DiskConfig.account_id"
            type="text"
            name="account_id"
            autocomplete="off"
            placeholder="Ex. 0123456789abcdef0123456789abcdef"
            :invalid="v$.r2DiskConfig.account_id.$error"
            @input="v$.r2DiskConfig.account_id.$touch()"
          />
        </BaseInputGroup>

        <BaseInputGroup
          :label="$t('settings.disk.r2_endpoint')"
          :help-text="$t('settings.disk.r2_endpoint_hint')"
          :error="
            v$.r2DiskConfig.endpoint.$error &&
            v$.r2DiskConfig.endpoint.$errors[0].$message
          "
          required
        >
          <BaseInput
            v-model.trim="diskStore.r2DiskConfig.endpoint"
            type="text"
            name="endpoint"
            autocomplete="off"
            placeholder="Ex. https://<account-id>.r2.cloudflarestorage.com"
            :invalid="v$.r2DiskConfig.endpoint.$error"
            @input="onEndpointInput"
          />
        </BaseInputGroup>

        <BaseInputGroup
          :label="$t('settings.disk.r2_access_key_id')"
          :error="v$.r2DiskConfig.key.$error && v$.r2DiskConfig.key.$errors[0].$message"
          required
        >
          <BaseInput
            v-model.trim="diskStore.r2DiskConfig.key"
            type="text"
            name="key"
            autocomplete="off"
            placeholder="Ex. 9f1c2a7d..."
            :invalid="v$.r2DiskConfig.key.$error"
            @input="v$.r2DiskConfig.key.$touch()"
          />
        </BaseInputGroup>

        <BaseInputGroup
          :label="$t('settings.disk.r2_secret_access_key')"
          :help-text="$t('settings.disk.r2_secret_hint')"
          :error="
            v$.r2DiskConfig.secret.$error &&
            v$.r2DiskConfig.secret.$errors[0].$message
          "
          required
        >
          <BaseInput
            v-model.trim="diskStore.r2DiskConfig.secret"
            type="password"
            name="secret"
            autocomplete="new-password"
            placeholder="Ex. ********"
            :invalid="v$.r2DiskConfig.secret.$error"
            @input="v$.r2DiskConfig.secret.$touch()"
          />
        </BaseInputGroup>

        <BaseInputGroup
          :label="$t('settings.disk.r2_bucket')"
          :error="
            v$.r2DiskConfig.bucket.$error &&
            v$.r2DiskConfig.bucket.$errors[0].$message
          "
          required
        >
          <BaseInput
            v-model.trim="diskStore.r2DiskConfig.bucket"
            type="text"
            name="bucket"
            autocomplete="off"
            placeholder="Ex. tucbook-files"
            :invalid="v$.r2DiskConfig.bucket.$error"
            @input="v$.r2DiskConfig.bucket.$touch()"
          />
        </BaseInputGroup>

        <BaseInputGroup :label="$t('settings.disk.r2_region')">
          <BaseInput
            v-model.trim="diskStore.r2DiskConfig.region"
            type="text"
            name="region"
            autocomplete="off"
            placeholder="auto"
          />
        </BaseInputGroup>

        <BaseInputGroup :label="$t('settings.disk.r2_root')">
          <BaseInput
            v-model.trim="diskStore.r2DiskConfig.root"
            type="text"
            name="root"
            autocomplete="off"
            placeholder="Ex. files/"
          />
        </BaseInputGroup>

        <BaseInputGroup
          :label="$t('settings.disk.r2_public_url')"
          :help-text="$t('settings.disk.r2_public_url_hint')"
          :error="v$.r2DiskConfig.url.$error && v$.r2DiskConfig.url.$errors[0].$message"
        >
          <BaseInput
            v-model.trim="diskStore.r2DiskConfig.url"
            type="text"
            name="url"
            autocomplete="off"
            placeholder="Ex. https://files.example.com"
            :invalid="v$.r2DiskConfig.url.$error"
            @input="v$.r2DiskConfig.url.$touch()"
          />
        </BaseInputGroup>
      </BaseInputGrid>

      <div class="flex items-center mt-6">
        <div class="relative flex items-center w-12">
          <BaseSwitch v-model="diskStore.r2DiskConfig.use_path_style_endpoint" class="flex" />
        </div>
        <div class="ml-4 right">
          <p class="p-0 mb-1 text-base leading-snug text-black box-title">
            {{ $t('settings.disk.r2_path_style') }}
          </p>
        </div>
      </div>

      <div v-if="!isDisabled" class="flex items-center mt-6">
        <div class="relative flex items-center w-12">
          <BaseSwitch v-model="set_as_default" class="flex" />
        </div>
        <div class="ml-4 right">
          <p class="p-0 mb-1 text-base leading-snug text-black box-title">
            {{ $t('settings.disk.is_default') }}
          </p>
        </div>
      </div>

      <div class="p-4 mt-6 text-sm text-gray-600 bg-gray-50 rounded-md">
        <p class="mb-1 font-medium text-gray-800">
          {{ $t('settings.disk.r2_help_title') }}
        </p>
        <p>{{ $t('settings.disk.r2_help_steps') }}</p>
      </div>
    </div>
    <slot :disk-data="{ isLoading, submitData }" />
  </form>
</template>

<script>
import { useDiskStore } from '@/scripts/admin/stores/disk'
import { useModalStore } from '@/scripts/stores/modal'
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import useVuelidate from '@vuelidate/core'
import { required, helpers } from '@vuelidate/validators'

const ACCOUNT_ID = /^[a-fA-F0-9]{32}$/
const HTTPS_URL = /^https:\/\/[^\s/?#]+(\/[^\s]*)?$/i
const BUCKET = /^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/

export default {
  props: {
    isEdit: {
      type: Boolean,
      require: true,
      default: false,
    },
    loading: {
      type: Boolean,
      require: true,
      default: false,
    },
    disks: {
      type: Array,
      require: true,
      default: Array,
    },
  },

  emits: ['submit', 'onChangeDisk'],

  setup(props, { emit }) {
    const diskStore = useDiskStore()
    const modalStore = useModalStore()
    const { t } = useI18n()

    let isLoading = ref(false)
    let set_as_default = ref(false)
    let selected_disk = ref('')
    let is_current_disk = ref(null)
    let endpointFromAccount = ref('')

    const selected_driver = computed({
      get: () => diskStore.selected_driver,
      set: (value) => {
        diskStore.selected_driver = value
        diskStore.r2DiskConfig.selected_driver = value
      },
    })

    const optionalHttpsUrl = (value) => !value || HTTPS_URL.test(value)
    const optionalAccountId = (value) => !value || ACCOUNT_ID.test(value)

    const rules = computed(() => {
      return {
        r2DiskConfig: {
          name: {
            required: helpers.withMessage(t('validation.required'), required),
          },
          selected_driver: {
            required: helpers.withMessage(t('validation.required'), required),
          },
          account_id: {
            format: helpers.withMessage(t('settings.disk.r2_account_id_invalid'), optionalAccountId),
          },
          endpoint: {
            required: helpers.withMessage(t('validation.required'), required),
            https: helpers.withMessage(t('settings.disk.r2_endpoint_invalid'), (v) => HTTPS_URL.test(v || '')),
          },
          key: {
            required: helpers.withMessage(t('validation.required'), required),
          },
          secret: {
            required: helpers.withMessage(t('validation.required'), required),
          },
          bucket: {
            required: helpers.withMessage(t('validation.required'), required),
            format: helpers.withMessage(t('settings.disk.r2_bucket_invalid'), (v) => BUCKET.test(v || '')),
          },
          url: {
            https: helpers.withMessage(t('settings.disk.r2_endpoint_invalid'), optionalHttpsUrl),
          },
        },
      }
    })

    const v$ = useVuelidate(
      rules,
      computed(() => diskStore)
    )

    // Typing the Account ID builds the endpoint (unless the user typed their own endpoint)
    watch(
      () => diskStore.r2DiskConfig.account_id,
      (id) => {
        const cfg = diskStore.r2DiskConfig
        if (id && ACCOUNT_ID.test(id)) {
          const built = `https://${id.toLowerCase()}.r2.cloudflarestorage.com`
          if (!cfg.endpoint || cfg.endpoint === endpointFromAccount.value) {
            cfg.endpoint = built
            endpointFromAccount.value = built
          }
        }
      }
    )

    function onEndpointInput() {
      endpointFromAccount.value = ''
      v$.value.r2DiskConfig.endpoint.$touch()
    }

    onBeforeUnmount(() => {
      diskStore.r2DiskConfig = {
        name: '',
        selected_driver: 'r2',
        account_id: '',
        endpoint: '',
        key: '',
        secret: '',
        bucket: '',
        region: 'auto',
        root: '',
        url: '',
        use_path_style_endpoint: true,
      }
    })

    loadData()

    async function loadData() {
      isLoading.value = true
      let data = reactive({
        disk: 'r2',
      })

      if (props.isEdit) {
        Object.assign(
          diskStore.r2DiskConfig,
          JSON.parse(modalStore.data.credentials)
        )
        set_as_default.value = modalStore.data.set_as_default

        if (set_as_default.value) {
          is_current_disk.value = true
        }
      } else {
        let diskData = await diskStore.fetchDiskEnv(data)
        Object.assign(diskStore.r2DiskConfig, diskData.data)
      }
      selected_disk.value = props.disks.find((v) => v.value == 'r2')
      isLoading.value = false
    }

    const isDisabled = computed(() => {
      return props.isEdit && set_as_default.value && is_current_disk.value
        ? true
        : false
    })

    async function submitData() {
      v$.value.r2DiskConfig.$touch()
      if (v$.value.r2DiskConfig.$invalid) {
        return true
      }

      const config = { ...diskStore.r2DiskConfig }
      if (!config.region) config.region = 'auto'

      let data = {
        credentials: config,
        name: config.name,
        driver: selected_disk.value.value,
        set_as_default: set_as_default.value,
      }
      emit('submit', data)
      return false
    }

    function onChangeDriver() {
      emit('onChangeDisk', diskStore.r2DiskConfig.selected_driver)
    }

    return {
      v$,
      diskStore,
      selected_driver,
      isLoading,
      set_as_default,
      selected_disk,
      is_current_disk,
      loadData,
      submitData,
      onChangeDriver,
      onEndpointInput,
      isDisabled,
    }
  },
}
</script>
