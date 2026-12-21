<template>
  <BasePage>
    <BasePageHeader :title="moduleData.name || $t('modules.title')">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem :title="$t('general.home')" to="dashboard" />
        <BaseBreadcrumbItem :title="$t('modules.title')" to="/admin/modules" />
        <BaseBreadcrumbItem :title="moduleData.name || '...'" to="#" active />
      </BaseBreadcrumb>
    </BasePageHeader>

    <!-- Loading -->
    <div v-if="isFetching" class="mt-6">
      <BaseContentPlaceholders>
        <BaseContentPlaceholdersBox class="w-full h-64" rounded />
      </BaseContentPlaceholders>
    </div>

    <!-- Not found -->
    <div
      v-else-if="!moduleData.slug"
      class="px-6 py-16 mt-6 text-center bg-white rounded-lg shadow"
    >
      <p class="text-gray-600">{{ $t('modules.module_not_found') }}</p>
      <router-link to="/admin/modules">
        <BaseButton class="mt-4" variant="primary-outline">
          {{ $t('modules.back_to_modules') }}
        </BaseButton>
      </router-link>
    </div>

    <div v-else class="grid gap-6 mt-6 lg:grid-cols-3">
      <!-- Main column -->
      <div class="space-y-6 lg:col-span-2">
        <BaseCard>
          <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="flex items-center min-w-0">
              <span
                class="flex items-center justify-center w-12 h-12 mr-4 rounded-lg shrink-0 bg-primary-50 text-primary-500"
              >
                <BaseIcon :name="iconName" class="w-7 h-7" />
              </span>
              <div class="min-w-0">
                <h2 class="text-xl font-semibold text-gray-900 truncate">
                  {{ moduleData.name }}
                </h2>
                <p class="text-sm text-gray-500">
                  {{ $t('modules.version') }}
                  {{ moduleData.installed_module_version || moduleData.latest_module_version || '-' }}
                  · {{ moduleData.author_name }}
                </p>
              </div>
            </div>
            <ModuleStatusBadge :module="moduleData" />
          </div>

          <p class="mt-4 text-sm leading-6 text-gray-700 whitespace-pre-line">
            {{ moduleData.long_description || moduleData.short_description }}
          </p>

          <div v-if="moduleData.highlights && moduleData.highlights.length" class="mt-5">
            <h3 class="text-sm font-semibold text-gray-900">
              {{ $t('modules.highlights') }}
            </h3>
            <ul class="mt-2 space-y-1 text-sm text-gray-700">
              <li
                v-for="(item, idx) in moduleData.highlights"
                :key="idx"
                class="flex items-start"
              >
                <BaseIcon
                  name="CheckCircleIcon"
                  class="w-5 h-5 mr-2 text-green-500 shrink-0"
                />
                <span>{{ item }}</span>
              </li>
            </ul>
          </div>
        </BaseCard>

        <!-- Screenshots -->
        <BaseCard v-if="screenshots.length">
          <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <img
              v-for="(shot, idx) in screenshots"
              :key="idx"
              :src="shot"
              alt=""
              loading="lazy"
              class="object-cover w-full border border-gray-200 rounded-md"
            />
          </div>
        </BaseCard>

        <!-- What it adds -->
        <BaseCard v-if="menuItems.length || abilities.length">
          <div class="grid gap-6 sm:grid-cols-2">
            <div v-if="menuItems.length">
              <h3 class="text-sm font-semibold text-gray-900">
                {{ $t('modules.adds_menu') }}
              </h3>
              <ul class="mt-2 space-y-1 text-sm text-gray-700">
                <li v-for="item in menuItems" :key="item.name">
                  {{ menuLabel(item) }}
                </li>
              </ul>
            </div>
            <div v-if="abilities.length">
              <h3 class="text-sm font-semibold text-gray-900">
                {{ $t('modules.permissions') }}
              </h3>
              <ul class="mt-2 space-y-1 text-sm text-gray-700">
                <li v-for="ability in abilities" :key="ability.name">
                  {{ ability.title || ability.name }}
                </li>
              </ul>
            </div>
          </div>
        </BaseCard>

        <!-- FAQ -->
        <BaseCard v-if="moduleData.faq && moduleData.faq.length">
          <h3 class="text-sm font-semibold text-gray-900">{{ $t('modules.faq') }}</h3>
          <dl class="mt-3 space-y-4">
            <div v-for="(item, idx) in moduleData.faq" :key="idx">
              <dt class="text-sm font-medium text-gray-900">
                {{ item.question }}
              </dt>
              <dd class="mt-1 text-sm text-gray-600">{{ item.answer }}</dd>
            </div>
          </dl>
        </BaseCard>
      </div>

      <!-- Side column -->
      <div class="space-y-6">
        <BaseCard>
          <div v-if="canToggle" class="flex items-center justify-between">
            <span class="text-sm font-medium text-gray-900">
              {{ moduleData.enabled ? $t('modules.module_enabled') : $t('modules.module_disabled') }}
            </span>
            <BaseSwitch
              :model-value="moduleData.enabled"
              :disabled="isBusy"
              @update:model-value="toggle"
            />
          </div>

          <BaseButton
            v-if="!moduleData.entitled || needsRenewal"
            class="w-full mt-4 first:mt-0"
            :variant="moduleData.entitled ? 'primary-outline' : 'primary'"
            :loading="isBusy"
            @click="buy"
          >
            <template #left="slotProps">
              <BaseIcon name="ShoppingCartIcon" :class="slotProps.class" />
            </template>
            {{ $t('modules.buy_upgrade') }}
          </BaseButton>

          <p v-if="priceText" class="mt-3 text-sm text-center text-gray-600">
            {{ priceText }}
          </p>

          <a
            :href="`${baseUrl}/catalog/${moduleData.slug}`"
            target="_blank"
            rel="noopener"
            class="block mt-4 text-sm text-center text-primary-500 hover:underline"
          >
            {{ $t('modules.view_marketplace') }}
          </a>
        </BaseCard>

        <BaseCard>
          <dl class="space-y-3 text-sm">
            <div v-if="moduleData.plan" class="flex justify-between">
              <dt class="text-gray-500">{{ $t('modules.plan') }}</dt>
              <dd class="font-medium text-gray-900">{{ moduleData.plan }}</dd>
            </div>
            <div v-if="moduleData.expires_at && moduleData.entitled" class="flex justify-between">
              <dt class="text-gray-500">{{ $t('modules.expires') }}</dt>
              <dd class="font-medium text-gray-900">
                {{ new Date(moduleData.expires_at).toLocaleDateString() }}
              </dd>
            </div>
            <div v-if="moduleData.depends_on && moduleData.depends_on.length">
              <dt class="text-gray-500">{{ $t('modules.depends_on') }}</dt>
              <dd class="mt-1 font-medium text-gray-900">
                {{ moduleData.depends_on.join(', ') }}
              </dd>
            </div>
            <div v-if="moduleData.latest_module_version" class="flex justify-between">
              <dt class="text-gray-500">{{ $t('modules.last_updated') }}</dt>
              <dd class="font-medium text-gray-900">
                v{{ moduleData.latest_module_version }}
              </dd>
            </div>
          </dl>
        </BaseCard>

        <BaseCard v-if="moduleData.plans && moduleData.plans.length">
          <h3 class="text-sm font-semibold text-gray-900">{{ $t('modules.plans') }}</h3>
          <ul class="mt-3 space-y-2 text-sm">
            <li
              v-for="(plan, idx) in moduleData.plans"
              :key="idx"
              class="flex justify-between text-gray-700"
            >
              <span>{{ plan.name || plan.code }}</span>
              <span class="font-medium">{{ planPrice(plan) }}</span>
            </li>
          </ul>
        </BaseCard>
      </div>
    </div>
  </BasePage>
</template>

<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useModuleStore } from '@/scripts/admin/stores/module'
import { useGlobalStore } from '@/scripts/admin/stores/global'
import { useNotificationStore } from '@/scripts/stores/notification'
import ModuleStatusBadge from './partials/ModuleStatusBadge.vue'

const route = useRoute()
const { t, te } = useI18n()
const moduleStore = useModuleStore()
const globalStore = useGlobalStore()
const notificationStore = useNotificationStore()

const isFetching = ref(true)
const isBusy = ref(false)

const moduleData = computed(() => moduleStore.currentModule || {})

const baseUrl = computed(
  () =>
    ((globalStore.config && globalStore.config.base_url) || 'https://tucnow.in').replace(/\/$/, '')
)

const ICONS = {
  accounting: 'BookOpenIcon',
  banking: 'LibraryIcon',
  purchases: 'ShoppingCartIcon',
  'audit-log': 'ShieldCheckIcon',
  'ai-assistant': 'SparklesIcon',
}
const iconName = computed(() => ICONS[moduleData.value.slug] || 'PuzzleIcon')

const screenshots = computed(() =>
  (moduleData.value.screenshots || []).map((s) => (typeof s === 'string' ? s : s.url)).filter(Boolean)
)
const manifest = computed(() => moduleData.value.manifest || {})
const menuItems = computed(() => manifest.value.menu || [])
const abilities = computed(() => manifest.value.abilities || [])

const canToggle = computed(
  () =>
    moduleData.value.bundled &&
    moduleData.value.entitled &&
    !['suspended', 'not_installed'].includes(moduleData.value.status)
)
const needsRenewal = computed(() =>
  ['expired', 'grace', 'trial'].includes(moduleData.value.status)
)

const fmt = (n) =>
  new Intl.NumberFormat('en-IN', {
    style: 'currency',
    currency: 'INR',
    maximumFractionDigits: 0,
  }).format(n)

const priceText = computed(() => {
  const m = moduleData.value
  if (m.source === 'grandfathered') return ''
  if (m.monthly_price) return `${fmt(m.monthly_price)} ${t('modules.per_month')}`
  if (m.yearly_price) return `${fmt(m.yearly_price)} ${t('modules.per_year')}`
  return m.entitled ? '' : t('modules.price_on_marketplace')
})

// Manifest menu titles are translation keys; fall back to a readable label if a locale lacks one.
function menuLabel(item) {
  if (te(item.title)) return t(item.title)

  const last = String(item.title).split('.').pop().replace(/_/g, ' ')
  return last.charAt(0).toUpperCase() + last.slice(1)
}

function planPrice(plan) {
  const inr = plan.price && plan.price.INR
  if (inr == null) return ''
  const per = plan.interval === 'year' ? t('modules.per_year') : plan.interval === 'month' ? t('modules.per_month') : ''
  return `${fmt(inr / 100)} ${per}`.trim()
}

async function load() {
  isFetching.value = true
  try {
    await moduleStore.fetchModule(route.params.slug)
  } catch (e) {
    moduleStore.currentModule = {}
  }
  isFetching.value = false
}

async function toggle() {
  isBusy.value = true
  const response = await moduleStore.toggleModule(
    moduleData.value.slug,
    !moduleData.value.enabled
  )
  isBusy.value = false

  if (response && response.data.success) {
    await load()
  }
}

async function buy() {
  if (!moduleStore.isConnected) {
    notificationStore.showNotification({
      type: 'error',
      message: t('modules.connect_first'),
    })
    return
  }

  isBusy.value = true
  const response = await moduleStore.checkout(moduleData.value.slug)
  isBusy.value = false

  const url = response && response.data && response.data.url
  if (url) {
    window.open(url, '_blank', 'noopener')
    notificationStore.showNotification({
      type: 'success',
      message: t('modules.checkout_opened'),
    })
  }
}

onMounted(async () => {
  // the connection flag lives on the list endpoint
  if (!moduleStore.loaded) {
    await moduleStore.fetchModules()
  }

  // Back from the marketplace checkout: pull the new licence before showing the module.
  if (route.query.checkout === 'success') {
    await moduleStore.refresh()
  }

  load()
})

watch(() => route.params.slug, load)
</script>
