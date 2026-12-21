<template>
  <BasePage>
    <BasePageHeader :title="$t('modules.title')">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem :title="$t('general.home')" to="dashboard" />
        <BaseBreadcrumbItem :title="$tc('modules.module', 2)" to="#" active />
      </BaseBreadcrumb>
    </BasePageHeader>

    <!-- Marketplace connection -->
    <BaseCard class="mt-6">
      <div
        class="flex flex-col gap-4 md:flex-row md:items-center md:justify-between"
      >
        <div class="min-w-0">
          <div class="flex items-center">
            <span
              class="inline-block w-2.5 h-2.5 mr-2 rounded-full shrink-0"
              :class="moduleStore.isConnected ? 'bg-green-500' : 'bg-yellow-500'"
              aria-hidden="true"
            />
            <h2 class="text-base font-semibold text-gray-900 break-words">
              <template v-if="moduleStore.isConnected">
                {{ $t('modules.connected_to', { url: marketplaceHost }) }}
              </template>
              <template v-else>
                {{ $t('modules.not_connected') }}
              </template>
            </h2>
          </div>
          <dl
            v-if="licence"
            class="flex flex-wrap mt-2 text-sm text-gray-500 gap-x-6 gap-y-1"
          >
            <div v-if="licence.installation_id">
              <dt class="inline">{{ $t('modules.installation_id') }}:</dt>
              <dd class="inline ml-1 font-mono text-xs">
                {{ licence.installation_id }}
              </dd>
            </div>
            <div>
              <dt class="inline">{{ $t('modules.last_checked') }}:</dt>
              <dd class="inline ml-1">{{ lastChecked }}</dd>
            </div>
          </dl>
        </div>

        <div v-if="moduleStore.isConnected" class="flex flex-wrap gap-2">
          <BaseButton
            variant="primary-outline"
            :loading="isRefreshing"
            @click="refreshLicences"
          >
            <template #left="slotProps">
              <BaseIcon name="RefreshIcon" :class="slotProps.class" />
            </template>
            {{ $t('modules.refresh_licences') }}
          </BaseButton>
          <BaseButton
            variant="danger"
            :loading="isDisconnecting"
            @click="disconnect"
          >
            {{ $t('modules.disconnect') }}
          </BaseButton>
        </div>
      </div>

      <p
        v-if="moduleStore.isConnected && moduleStore.meta.error"
        class="px-4 py-3 mt-4 text-sm text-yellow-800 bg-yellow-50 rounded-md"
        role="status"
      >
        {{ $t('modules.marketplace_offline') }}
      </p>
      <p
        v-else-if="!moduleStore.isConnected"
        class="mt-3 text-sm text-gray-500"
      >
        {{ $t('modules.bundled_note') }}
      </p>
    </BaseCard>

    <!-- Connect your installation (open until connected) -->
    <ConnectInstallationCard
      ref="connectCard"
      :connected="moduleStore.isConnected"
      :base-url="baseUrl"
      :saving="isSaving"
      :force-open="forceOpenCounter"
      @connect="submitToken"
    />

    <!-- Filters -->
    <div
      class="flex flex-col gap-3 mt-8 md:flex-row md:items-center md:justify-between"
    >
      <div class="flex flex-wrap gap-2" role="tablist">
        <button
          v-for="tab in tabs"
          :key="tab.key"
          type="button"
          role="tab"
          :aria-selected="activeTab === tab.key"
          class="px-4 py-2 text-sm font-medium rounded-md"
          :class="
            activeTab === tab.key
              ? 'bg-primary-500 text-white'
              : 'bg-white text-gray-600 border border-gray-200 hover:bg-gray-50'
          "
          @click="activeTab = tab.key"
        >
          {{ tab.label }}
        </button>
      </div>
      <BaseInput
        v-model="search"
        class="md:w-72"
        :placeholder="$t('modules.search_modules')"
        :aria-label="$t('modules.search_modules')"
      >
        <template #left="slotProps">
          <BaseIcon name="SearchIcon" :class="slotProps.class" />
        </template>
      </BaseInput>
    </div>

    <!-- Loading skeleton -->
    <div
      v-if="!moduleStore.loaded"
      class="grid grid-cols-1 gap-6 mt-6 md:grid-cols-2 xl:grid-cols-3"
    >
      <BaseContentPlaceholders v-for="n in 3" :key="n">
        <BaseContentPlaceholdersBox class="w-full h-56" rounded />
      </BaseContentPlaceholders>
    </div>

    <!-- Load error -->
    <div
      v-else-if="moduleStore.loadFailed && !moduleStore.modules.length"
      class="flex flex-col items-center px-6 py-16 mt-6 text-center bg-white rounded-lg shadow"
    >
      <p class="text-gray-600">{{ $t('modules.load_failed') }}</p>
      <BaseButton class="mt-4" variant="primary-outline" @click="load">
        {{ $t('modules.retry') }}
      </BaseButton>
    </div>

    <!-- Module grid -->
    <div
      v-else-if="visibleModules.length"
      class="grid grid-cols-1 gap-6 mt-6 md:grid-cols-2 xl:grid-cols-3"
    >
      <ModuleCatalogueCard
        v-for="moduleData in visibleModules"
        :key="moduleData.slug"
        :module="moduleData"
        :busy="busySlug === moduleData.slug"
        :highlighted="highlight === moduleData.slug"
        @toggle="toggleModule"
        @buy="buyModule"
      />
    </div>

    <div
      v-else
      class="px-6 py-16 mt-6 text-center text-gray-500 bg-white rounded-lg shadow"
    >
      {{ $t('modules.no_modules_found') }}
    </div>
  </BasePage>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useModuleStore } from '@/scripts/admin/stores/module'
import { useGlobalStore } from '@/scripts/admin/stores/global'
import { useDialogStore } from '@/scripts/stores/dialog'
import { useNotificationStore } from '@/scripts/stores/notification'
import ConnectInstallationCard from './partials/ConnectInstallationCard.vue'
import ModuleCatalogueCard from './partials/ModuleCatalogueCard.vue'

const moduleStore = useModuleStore()
const globalStore = useGlobalStore()
const dialogStore = useDialogStore()
const notificationStore = useNotificationStore()
const route = useRoute()
const { t } = useI18n()

const connectCard = ref(null)
const activeTab = ref('all')
const search = ref('')
const isSaving = ref(false)
const isRefreshing = ref(false)
const isDisconnecting = ref(false)
const busySlug = ref('')
const forceOpenCounter = ref(0)
const highlight = ref('')

const baseUrl = computed(() => {
  const fromConfig = globalStore.config && globalStore.config.base_url
  return fromConfig || moduleStore.meta.marketplace_url || 'https://tucnow.in'
})

const marketplaceHost = computed(() =>
  baseUrl.value.replace(/^https?:\/\//, '').replace(/\/$/, '')
)

const licence = computed(() => moduleStore.meta.licence)

const lastChecked = computed(() => {
  const at = licence.value && (licence.value.last_ok_at || licence.value.last_checked_at)
  return at ? new Date(at).toLocaleString() : t('modules.never')
})

const tabs = computed(() => [
  { key: 'all', label: t('general.all') },
  { key: 'active', label: t('modules.tab_active') },
  { key: 'available', label: t('modules.tab_available') },
])

const visibleModules = computed(() => {
  const term = search.value.trim().toLowerCase()

  return moduleStore.modules.filter((m) => {
    if (activeTab.value === 'active' && !(m.entitled && m.enabled)) return false
    if (activeTab.value === 'available' && m.entitled) return false
    if (!term) return true

    return (
      (m.name || '').toLowerCase().includes(term) ||
      (m.short_description || '').toLowerCase().includes(term)
    )
  })
})

async function load() {
  await moduleStore.fetchModules()

  if (route.query.module) {
    highlight.value = String(route.query.module)
  }
}

onMounted(load)

// Replace one module's state in the grid from the enable/disable response.
function applyState(slug, state) {
  const idx = moduleStore.modules.findIndex((m) => m.slug === slug)
  if (idx === -1 || !state) return
  moduleStore.modules[idx] = { ...moduleStore.modules[idx], ...state }
}

async function toggleModule(m) {
  busySlug.value = m.slug
  const response = await moduleStore.toggleModule(m.slug, !m.enabled)
  busySlug.value = ''

  if (response && response.data.success) {
    applyState(m.slug, response.data.state)
    // dependants / menus change: reload the authoritative list
    await moduleStore.fetchModules()
  }
}

async function buyModule(m) {
  if (!moduleStore.isConnected) {
    forceOpenCounter.value += 1
    window.scrollTo({ top: 0, behavior: 'smooth' })
    notify(t('modules.connect_first'))
    return
  }

  busySlug.value = m.slug
  const response = await moduleStore.checkout(m.slug)
  busySlug.value = ''

  const url = response && response.data && response.data.url
  if (url) {
    window.open(url, '_blank', 'noopener')
    notify(t('modules.checkout_opened'), 'success')
  }
}

function notify(message, type = 'error') {
  notificationStore.showNotification({ type, message })
}

async function submitToken(token) {
  isSaving.value = true
  const response = await moduleStore.connect(token)
  isSaving.value = false

  if (response && response.data.success) {
    connectCard.value && connectCard.value.reset()
    await load()
  }
}

async function refreshLicences() {
  isRefreshing.value = true
  await moduleStore.refresh()
  await moduleStore.fetchModules()
  isRefreshing.value = false
}

function disconnect() {
  dialogStore
    .openDialog({
      title: t('general.are_you_sure'),
      message: t('modules.disconnect_confirm'),
      yesLabel: t('modules.disconnect'),
      noLabel: t('general.cancel'),
      variant: 'danger',
      size: 'lg',
      hideNoButton: false,
    })
    .then(async (confirmed) => {
      if (!confirmed) return

      isDisconnecting.value = true
      await moduleStore.disconnect()
      await moduleStore.fetchModules()
      isDisconnecting.value = false
    })
}
</script>
