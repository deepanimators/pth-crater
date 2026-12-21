<template>
  <BaseSettingCard
    :title="$t('settings.update_app.title')"
    :description="$t('settings.update_app.description')"
  >
    <div class="pb-8 ml-0 w-full max-w-3xl">
      <!-- where updates come from -->
      <div class="flex p-4 mb-6 rounded-md bg-primary-50">
        <BaseIcon
          name="InformationCircleIcon"
          class="w-5 h-5 shrink-0 text-primary-400"
          aria-hidden="true"
        />
        <p class="ml-3 text-sm leading-5 text-primary-700">
          {{ $t('settings.update_app.marketplace_notice') }}
          <a
            :href="marketplaceUrl"
            target="_blank"
            rel="noopener noreferrer"
            class="font-medium underline text-primary-800"
          >
            {{ marketplaceHost }}
          </a>
        </p>
      </div>

      <!-- current version + check -->
      <div class="flex flex-wrap items-end gap-4">
        <div>
          <label class="block text-sm not-italic font-medium input-label">
            {{ $t('settings.update_app.current_version') }}
          </label>
          <span
            class="inline-flex items-center px-3 py-2 mt-2 text-sm font-medium text-gray-700 bg-gray-100 border border-gray-200 rounded-md version"
          >
            {{ currentVersion || '—' }}
          </span>
        </div>

        <BaseButton
          :loading="isCheckingforUpdate"
          :disabled="isCheckingforUpdate || isUpdating"
          variant="primary-outline"
          @click="checkUpdate"
        >
          {{ $t('settings.update_app.check_update') }}
        </BaseButton>
      </div>

      <!-- status messages -->
      <div
        v-if="statusMessage"
        class="p-4 mt-6 text-sm rounded-md"
        :class="
          statusType === 'error'
            ? 'bg-red-50 text-red-700'
            : 'bg-gray-50 text-gray-600'
        "
      >
        <p>{{ statusMessage }}</p>
        <router-link
          v-if="needsConnection"
          to="/admin/modules"
          class="inline-block mt-2 font-medium underline text-primary-500"
        >
          {{ $t('settings.update_app.connect_marketplace') }}
        </router-link>
      </div>

      <BaseDivider v-if="isUpdateAvailable" class="mt-6 mb-4" />

      <!-- update available -->
      <div v-show="!isUpdating" v-if="isUpdateAvailable" class="mt-4 content">
        <BaseHeading type="heading-title" class="mb-3">
          {{ $t('settings.update_app.avail_update') }}
        </BaseHeading>

        <dl class="grid grid-cols-2 gap-4 sm:grid-cols-4">
          <div>
            <dt class="text-xs font-medium text-gray-500 uppercase">
              {{ $t('settings.update_app.latest_version') }}
            </dt>
            <dd class="mt-1">
              <span
                class="inline-flex px-3 py-1 text-sm font-semibold rounded-md bg-primary-100 text-primary-800"
              >
                {{ updateData.version }}
              </span>
            </dd>
          </div>
          <div>
            <dt class="text-xs font-medium text-gray-500 uppercase">
              {{ $t('settings.update_app.released_on') }}
            </dt>
            <dd class="mt-1 text-sm text-gray-700">{{ releasedOn }}</dd>
          </div>
          <div>
            <dt class="text-xs font-medium text-gray-500 uppercase">
              {{ $t('settings.update_app.channel') }}
            </dt>
            <dd class="mt-1">
              <span
                class="inline-flex px-2 py-1 text-xs font-medium text-gray-700 uppercase bg-gray-100 rounded-md"
              >
                {{ updateData.channel }}
              </span>
            </dd>
          </div>
          <div v-if="updateData.mandatory">
            <dt class="text-xs font-medium text-gray-500 uppercase">&nbsp;</dt>
            <dd class="mt-1">
              <span
                class="inline-flex px-2 py-1 text-xs font-semibold text-red-700 bg-red-100 rounded-md"
              >
                {{ $t('settings.update_app.mandatory') }}
              </span>
            </dd>
          </div>
        </dl>

        <div v-if="changelogHtml" class="mt-6">
          <label class="block text-sm not-italic font-medium input-label">
            {{ $t('settings.update_app.release_notes') }}
          </label>
          <div
            class="mt-2 text-sm leading-6 text-gray-600 break-words update-description"
            v-html="changelogHtml"
          ></div>
        </div>

        <div v-if="requirementRows.length" class="mt-6">
          <label class="block text-sm not-italic font-medium input-label">
            {{ $t('settings.update_app.requirements') }}
          </label>
          <table class="w-full mt-2 border border-gray-200 sm:w-2/3">
            <tr
              v-for="row in requirementRows"
              :key="row.label"
              class="border-b border-gray-200 last:border-b-0"
            >
              <td class="p-2 text-sm truncate">{{ row.label }}</td>
              <td class="p-2 text-right">
                <span
                  :class="row.ok ? 'bg-green-500' : 'bg-red-500'"
                  class="inline-block w-3 h-3 rounded-full"
                />
              </td>
            </tr>
          </table>
        </div>

        <!-- marketplace-rolled-out updates (Git / Vercel deployments) -->
        <div v-if="!inPlaceEnabled" class="p-4 mt-6 rounded-md bg-gray-50">
          <p class="text-sm leading-5 text-gray-600">
            {{ $t('settings.update_app.rollout_notice') }}
          </p>
          <p v-if="deployNotes" class="mt-2 text-sm text-gray-500">
            {{ deployNotes }}
          </p>
        </div>

        <div class="flex flex-wrap gap-3 mt-6">
          <a
            v-if="releaseNotesUrl"
            :href="releaseNotesUrl"
            target="_blank"
            rel="noopener noreferrer"
          >
            <BaseButton type="button" variant="primary-outline">
              {{ $t('settings.update_app.view_release_notes') }}
            </BaseButton>
          </a>

          <a
            v-if="!inPlaceEnabled && updateData.download && updateData.download.url"
            :href="updateData.download.url"
            target="_blank"
            rel="noopener noreferrer"
          >
            <BaseButton type="button" variant="primary-outline">
              {{ $t('settings.update_app.download_signed') }}
            </BaseButton>
          </a>

          <BaseButton
            v-if="inPlaceEnabled"
            variant="primary"
            :disabled="!allowToUpdate"
            @click="onUpdateApp"
          >
            {{ $t('settings.update_app.update') }}
          </BaseButton>
        </div>

        <p
          v-if="!inPlaceEnabled && updateData.download && updateData.download.sha256"
          class="mt-3 text-xs text-gray-500 break-all"
        >
          {{ $t('settings.update_app.sha256') }}:
          <code>{{ updateData.download.sha256 }}</code>
        </p>
      </div>

      <!-- in-place progress (local development only) -->
      <div v-if="isUpdating" class="relative flex justify-between mt-4 content">
        <div>
          <h6 class="m-0 mb-3 font-medium sw-section-title">
            {{ $t('settings.update_app.update_progress') }}
          </h6>
          <p
            class="mb-8 text-sm leading-snug text-gray-500"
            style="max-width: 480px"
          >
            {{ $t('settings.update_app.progress_text') }}
          </p>
        </div>
        <LoadingIcon
          class="absolute right-0 h-6 m-1 animate-spin text-primary-400"
        />
      </div>
      <ul v-if="isUpdating" class="w-full p-0 list-none">
        <li
          v-for="step in updateSteps"
          :key="step.stepUrl"
          class="flex justify-between w-full py-3 border-b border-gray-200 border-solid last:border-b-0"
        >
          <p class="m-0 text-sm leading-8">{{ $t(step.translationKey) }}</p>
          <div class="flex flex-row items-center">
            <span v-if="step.time" class="mr-3 text-xs text-gray-500">
              {{ step.time }}
            </span>
            <span
              :class="statusClass(step)"
              class="block py-1 text-sm text-center uppercase rounded-full"
              style="width: 88px"
            >
              {{ getStatus(step) }}
            </span>
          </div>
        </li>
      </ul>
    </div>
  </BaseSettingCard>
</template>

<script setup>
import { useNotificationStore } from '@/scripts/stores/notification'
import axios from 'axios'
import LoadingIcon from '@/scripts/components/icons/LoadingIcon.vue'
import { reactive, ref, onMounted, computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { handleError } from '@/scripts/helpers/error-handling'
import { useCompanyStore } from '@/scripts/admin/stores/company'
import { useExchangeRateStore } from '@/scripts/admin/stores/exchange-rate'
import { useDialogStore } from '@/scripts/stores/dialog'
import { sanitizeHtml } from '@/scripts/helpers/sanitize-html'

const notificationStore = useNotificationStore()
const dialogStore = useDialogStore()
const { t, tm } = useI18n()
const comapnyStore = useCompanyStore()
const exchangeRateStore = useExchangeRateStore()

let isUpdateAvailable = ref(false)
let isCheckingforUpdate = ref(false)
let changelogHtml = ref('')
let inPlaceEnabled = ref(false)
let marketplaceUrl = ref('https://tucnow.in')
let releaseNotesUrl = ref('')
let deployNotes = ref('')
let statusMessage = ref('')
let statusType = ref('info')
let needsConnection = ref(false)
let currentVersion = ref('')
let requiredExtentions = ref(null)
let deletedFiles = ref(null)
let isUpdating = ref(false)

const updateSteps = reactive([
  {
    translationKey: 'settings.update_app.download_zip_file',
    stepUrl: '/api/v1/update/download',
    time: null,
    started: false,
    completed: false,
  },
  {
    translationKey: 'settings.update_app.unzipping_package',
    stepUrl: '/api/v1/update/unzip',
    time: null,
    started: false,
    completed: false,
  },
  {
    translationKey: 'settings.update_app.copying_files',
    stepUrl: '/api/v1/update/copy',
    time: null,
    started: false,
    completed: false,
  },
  {
    translationKey: 'settings.update_app.deleting_files',
    stepUrl: '/api/v1/update/delete',
    time: null,
    started: false,
    completed: false,
  },
  {
    translationKey: 'settings.update_app.running_migrations',
    stepUrl: '/api/v1/update/migrate',
    time: null,
    started: false,
    completed: false,
  },
  {
    translationKey: 'settings.update_app.finishing_update',
    stepUrl: '/api/v1/update/finish',
    time: null,
    started: false,
    completed: false,
  },
])

const updateData = reactive({
  installed: '',
  version: '',
  channel: 'stable',
  released_at: null,
  mandatory: false,
  download: null,
})

let minPhpVesrion = ref(null)

window.addEventListener('beforeunload', (event) => {
  if (isUpdating.value) {
    event.returnValue = 'Update is in progress!'
  }
})

// Created

axios.get('/api/v1/app/version').then((res) => {
  currentVersion.value = res.data.version
  inPlaceEnabled.value = !!res.data.in_place_updates
  if (res.data.marketplace_url) marketplaceUrl.value = res.data.marketplace_url
})

const marketplaceHost = computed(() =>
  marketplaceUrl.value.replace(/^https?:\/\//, '')
)

const releasedOn = computed(() => {
  if (!updateData.released_at) return '—'
  const d = new Date(updateData.released_at)
  return isNaN(d.getTime()) ? updateData.released_at : d.toLocaleDateString()
})

const requirementRows = computed(() => {
  const rows = []
  if (requiredExtentions.value) {
    Object.keys(requiredExtentions.value).forEach((k) =>
      rows.push({ label: k, ok: !!requiredExtentions.value[k] })
    )
  }
  return rows
})

// comapnyStore
//   .fetchCompanySettings(['bulk_exchange_rate_configured'])
//   .then((res) => {
//     isExchangeRateUpdated.value =
//       res.data.bulk_exchange_rate_configured === 'YES'
//   })

// Comuted props

const allowToUpdate = computed(() => {
  if (requiredExtentions.value !== null) {
    return Object.keys(requiredExtentions.value).every((k) => {
      return requiredExtentions.value[k]
    })
  }
  return true
})

function statusClass(step) {
  const status = getStatus(step)

  switch (status) {
    case 'pending':
      return 'text-primary-800 bg-gray-200'
    case 'finished':
      return 'text-teal-500 bg-teal-100'
    case 'running':
      return 'text-blue-400 bg-blue-100'
    case 'error':
      return 'text-danger bg-red-200'
    default:
      return ''
  }
}

async function checkUpdate() {
  statusMessage.value = ''
  needsConnection.value = false
  isUpdateAvailable.value = false

  try {
    isCheckingforUpdate.value = true
    const { data } = await axios.get('/api/v1/check/update')
    isCheckingforUpdate.value = false

    if (data.marketplace_url) marketplaceUrl.value = data.marketplace_url
    releaseNotesUrl.value = data.release_notes_url || ''
    inPlaceEnabled.value = !!data.in_place_enabled
    if (data.current) currentVersion.value = data.current

    if (!data.is_available || !data.version) {
      statusType.value = data.error ? 'error' : 'info'
      needsConnection.value = data.message === 'connect_marketplace'
      statusMessage.value =
        data.message === 'connect_marketplace'
          ? t('settings.update_app.not_connected')
          : data.message === 'marketplace_unreachable'
          ? t('settings.update_app.unreachable')
          : t('settings.update_app.latest_message')
      return
    }

    const v = data.version
    updateData.version = v.version
    updateData.channel = v.channel || 'stable'
    updateData.released_at = v.released_at
    updateData.mandatory = !!v.mandatory
    updateData.download = v.download || null
    changelogHtml.value = sanitizeHtml(v.changelog_html || '')
    deployNotes.value = v.deploy_notes || ''

    const req = {}
    if (v.requires && v.requires.php) {
      req['php (' + v.requires.php + ')'] = v.requires.php_ok !== false
    }
    requiredExtentions.value = Object.keys(req).length ? req : null
    isUpdateAvailable.value = true
  } catch (e) {
    isUpdateAvailable.value = false
    isCheckingforUpdate.value = false
    statusType.value = 'error'
    statusMessage.value = t('settings.update_app.unreachable')
    handleError(e)
  }
}

function onUpdateApp() {
  dialogStore
    .openDialog({
      title: t('general.are_you_sure'),
      message: t('settings.update_app.update_warning'),
      yesLabel: t('general.ok'),
      noLabel: t('general.cancel'),
      variant: 'danger',
      hideNoButton: false,
      size: 'lg',
    })
    .then(async (res) => {
      if (res) {
        let path = null
        if (!allowToUpdate.value) {
          notificationStore.showNotification({
            type: 'error',
            message:
              'Your current configuration does not match the update requirements. Please try again after all the requirements are fulfilled.',
          })
          return true
        }
        for (let index = 0; index < updateSteps.length; index++) {
          let currentStep = updateSteps[index]
          try {
            isUpdating.value = true
            currentStep.started = true
            let updateParams = {
              version: updateData.version,
              installed: currentVersion.value,
              deleted_files: deletedFiles.value,
              path: path || null,
            }

            let requestResponse = await axios.post(
              currentStep.stepUrl,
              updateParams
            )
            currentStep.completed = true
            if (requestResponse.data && requestResponse.data.path) {
              path = requestResponse.data.path
            }
            // on finish

            if (
              currentStep.translationKey ==
              'settings.update_app.finishing_update'
            ) {
              isUpdating.value = false
              notificationStore.showNotification({
                type: 'success',
                message: t('settings.update_app.update_success'),
              })

              setTimeout(() => {
                location.reload()
              }, 3000)
            }
          } catch (error) {
            currentStep.started = false
            currentStep.completed = true
            handleError(error)
            onUpdateFailed(currentStep.translationKey)
            return false
          }
        }
      }
    })
}

function onUpdateFailed(translationKey) {
  let stepName = t(translationKey)
  if (stepName.value) {
    onUpdateApp()
    return
  }
  isUpdating.value = false
}

function getStatus(step) {
  if (step.started && step.completed) {
    return 'finished'
  } else if (step.started && !step.completed) {
    return 'running'
  } else if (!step.started && !step.completed) {
    return 'pending'
  } else {
    return 'error'
  }
}
</script>

<style>
.update-description ul {
  list-style: disc !important;
}

.update-description li {
  margin-bottom: 4px;
}
</style>
