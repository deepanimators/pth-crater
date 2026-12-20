<template>
  <div class="mt-6 md:mt-8">
    <!-- actions: always available, whatever the browser can render -->
    <div class="flex flex-wrap items-center gap-2 mb-3">
      <a
        :href="url"
        target="_blank"
        rel="noopener"
        class="
          inline-flex
          items-center
          px-3
          py-2
          text-sm
          font-medium
          text-white
          rounded-md
          bg-primary-500
          hover:bg-primary-600
        "
      >
        {{ $t('general.open_pdf') }}
      </a>

      <button
        type="button"
        class="
          inline-flex
          items-center
          px-3
          py-2
          text-sm
          font-medium
          border border-solid
          rounded-md
          text-primary-500
          border-primary-500
          bg-white
          hover:bg-primary-50
          disabled:opacity-60
        "
        :disabled="isDownloading"
        @click="downloadPdf"
      >
        {{ $t('general.download_pdf') }}
      </button>

      <button
        v-if="!useCard"
        type="button"
        class="
          inline-flex
          items-center
          px-3
          py-2
          text-sm
          font-medium
          text-gray-600
          bg-white
          border border-gray-300 border-solid
          rounded-md
          hover:bg-gray-50
        "
        @click="printPdf"
      >
        {{ $t('general.print') }}
      </button>
    </div>

    <!-- small screens / browsers without an inline PDF viewer: summary card -->
    <div
      v-if="useCard"
      class="p-4 bg-white border border-gray-200 border-solid rounded-md"
    >
      <slot>
        <p class="text-sm text-gray-600">
          {{ $t('general.pdf_not_supported_in_browser') }}
        </p>
      </slot>
      <p class="mt-3 text-xs text-gray-500">
        {{ $t('general.pdf_preview_unavailable_mobile') }}
      </p>
    </div>

    <!-- desktop: viewer fitted to the page width, no dead grey area -->
    <div
      v-else
      class="w-full overflow-hidden bg-white border border-gray-300 border-solid rounded-md"
      style="height: calc(100vh - 14rem); min-height: 480px"
    >
      <iframe
        ref="frame"
        :key="url"
        :src="viewerSrc"
        :title="title"
        class="block w-full h-full bg-white border-0"
      />
    </div>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'

const props = defineProps({
  url: {
    type: String,
    required: true,
  },
  title: {
    type: String,
    default: 'PDF',
  },
  fileName: {
    type: String,
    default: 'document',
  },
})

const frame = ref(null)
const isDownloading = ref(false)
const isSmall = ref(false)
let media = null

// iOS Safari and many phone browsers cannot render a PDF inside an iframe
const cannotEmbed = () => {
  const ua = navigator.userAgent || ''
  const isIos =
    /iPad|iPhone|iPod/.test(ua) ||
    (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1)
  const noViewer =
    typeof navigator.pdfViewerEnabled === 'boolean' &&
    navigator.pdfViewerEnabled === false

  return isIos || noViewer
}

const useCard = computed(() => isSmall.value || cannotEmbed())

const viewerSrc = computed(() => {
  const sep = props.url.includes('#') ? '&' : '#'

  return `${props.url}${sep}toolbar=1&navpanes=0&scrollbar=1&view=FitH&zoom=page-width`
})

function onMediaChange(e) {
  isSmall.value = e.matches
}

onMounted(() => {
  media = window.matchMedia('(max-width: 768px)')
  isSmall.value = media.matches
  media.addEventListener
    ? media.addEventListener('change', onMediaChange)
    : media.addListener(onMediaChange)
})

onBeforeUnmount(() => {
  if (!media) return
  media.removeEventListener
    ? media.removeEventListener('change', onMediaChange)
    : media.removeListener(onMediaChange)
})

function printPdf() {
  try {
    frame.value.contentWindow.focus()
    frame.value.contentWindow.print()
  } catch (e) {
    window.open(props.url, '_blank', 'noopener')
  }
}

// uses the signed-in session cookie, same as the viewer itself
async function downloadPdf() {
  isDownloading.value = true

  try {
    const response = await fetch(props.url, { credentials: 'same-origin' })

    if (!response.ok || !(response.headers.get('content-type') || '').includes('pdf')) {
      throw new Error('not a pdf')
    }

    const blob = await response.blob()
    const link = document.createElement('a')
    const href = URL.createObjectURL(blob)

    link.href = href
    link.download = `${props.fileName.replace(/[\\/:*?"<>|]+/g, '-')}.pdf`
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)
    setTimeout(() => URL.revokeObjectURL(href), 10000)
  } catch (e) {
    window.open(props.url, '_blank', 'noopener')
  } finally {
    isDownloading.value = false
  }
}
</script>
