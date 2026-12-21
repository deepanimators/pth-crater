<template>
  <div class="mt-6 md:mt-8">
    <!-- actions: always available, whatever the browser can render -->
    <div class="flex flex-wrap items-center gap-2 mb-3">
      <a
        :href="openUrl"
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
        v-if="canShare"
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
        @click="sharePdf"
      >
        {{ $t('general.share') }}
      </button>

      <button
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

      <!-- view switch: native PDF viewer / fit-to-screen page view -->
      <div
        v-if="canEmbedPdf"
        class="
          inline-flex
          ml-auto
          overflow-hidden
          text-sm
          bg-white
          border border-gray-300 border-solid
          rounded-md
        "
        role="group"
      >
        <button
          type="button"
          class="px-3 py-2"
          :class="mode === 'pdf' ? activeTab : idleTab"
          @click="setMode('pdf')"
        >
          {{ $t('general.pdf_view') }}
        </button>
        <button
          type="button"
          class="px-3 py-2"
          :class="mode === 'page' ? activeTab : idleTab"
          @click="setMode('page')"
        >
          {{ $t('general.page_view') }}
        </button>
      </div>
    </div>

    <!-- page view: the document HTML scaled to the screen width -->
    <div v-if="mode === 'page' && !previewFailed">
      <div class="flex items-center justify-end gap-1 mb-2">
        <button
          type="button"
          class="w-8 h-8 text-lg leading-none text-gray-600 bg-white border border-gray-300 border-solid rounded-md disabled:opacity-40"
          :disabled="zoom <= 1"
          :aria-label="$t('general.zoom_out')"
          @click="changeZoom(-0.5)"
        >
          −
        </button>
        <span class="w-12 text-sm text-center text-gray-500">
          {{ Math.round(zoom * 100) }}%
        </span>
        <button
          type="button"
          class="w-8 h-8 text-lg leading-none text-gray-600 bg-white border border-gray-300 border-solid rounded-md disabled:opacity-40"
          :disabled="zoom >= 3"
          :aria-label="$t('general.zoom_in')"
          @click="changeZoom(0.5)"
        >
          +
        </button>
      </div>

      <div
        ref="holder"
        class="w-full overflow-x-auto bg-gray-100 border border-gray-200 border-solid rounded-md"
        style="-webkit-overflow-scrolling: touch"
      >
        <p v-if="isLoadingPreview" class="p-6 text-sm text-center text-gray-500">
          {{ $t('general.loading_preview') }}
        </p>

        <div
          v-show="!isLoadingPreview"
          class="relative mx-auto bg-white keep-white shadow"
          :style="{ width: sizerWidth + 'px', height: sizerHeight + 'px' }"
        >
          <iframe
            ref="previewFrame"
            :title="title"
            sandbox="allow-same-origin"
            scrolling="no"
            class="absolute top-0 left-0 block bg-white keep-white border-0"
            :style="{
              width: PAGE_WIDTH + 'px',
              height: contentHeight + 'px',
              transform: 'scale(' + scale + ')',
              transformOrigin: 'top left',
            }"
            @load="onPreviewLoad"
          />
        </div>
      </div>
    </div>

    <!-- preview not available: summary card -->
    <div
      v-else-if="mode === 'page'"
      class="p-4 bg-white border border-gray-200 border-solid rounded-md"
    >
      <slot>
        <p class="text-sm text-gray-600">
          {{ $t('general.preview_failed') }}
        </p>
      </slot>
      <p class="mt-3 text-xs text-gray-500">
        {{ $t('general.pdf_preview_unavailable_mobile') }}
      </p>
    </div>

    <!-- desktop: native viewer fitted to the page width, no dead grey area -->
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
        class="block w-full h-full bg-white keep-white border-0"
      />
    </div>
  </div>
</template>

<script setup>
import {
  computed,
  nextTick,
  onBeforeUnmount,
  onMounted,
  ref,
  watch,
} from 'vue'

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

// A4 at 96 dpi, which is the width the PDF templates are laid out for
const PAGE_WIDTH = 794
const STORAGE_KEY = 'doc-view-mode'

// CSS added to the preview only: makes the print-oriented template read well in a browser
const PREVIEW_CSS = `
  html { margin: 0 !important; padding: 0 !important; background: #fff !important; }
  body { width: ${PAGE_WIDTH}px !important; margin: 0 auto !important; padding: 24px 0 !important;
         background: #fff !important; box-sizing: border-box !important;
         font-family: 'DejaVu Sans', Verdana, 'Segoe UI', Arial, sans-serif; }
  img { max-width: 100%; }
  .header-container, .header-bottom-divider, .header-logo, .payment-details-container {
    position: static !important; top: auto !important; left: auto !important; }
  .header-container { height: auto !important; width: 100% !important; }
  td, th, p, span, div { word-wrap: break-word; }
`

const activeTab = 'bg-primary-500 text-white'
const idleTab = 'bg-white text-gray-600 hover:bg-gray-50'

const frame = ref(null)
const holder = ref(null)
const previewFrame = ref(null)
const isDownloading = ref(false)
const isSmall = ref(false)
const mode = ref('pdf')
const zoom = ref(1)
const containerWidth = ref(0)
const contentHeight = ref(1123)
const isLoadingPreview = ref(false)
const previewFailed = ref(false)
const canShare = ref(false)

let media = null
let resizeObserver = null
let contentObserver = null
let loadToken = 0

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

const canEmbedPdf = computed(() => !isSmall.value && !cannotEmbed())

// PDF open-parameters: no thumbnails panel, page fitted to the width
const pdfParams = 'navpanes=0&view=FitH&zoom=page-width&toolbar=1'

const withHash = (url, params) =>
  `${url}${url.includes('#') ? '&' : '#'}${params}`

const openUrl = computed(() => withHash(props.url, pdfParams))

const viewerSrc = computed(() => withHash(props.url, `${pdfParams}&scrollbar=1`))

const previewUrl = computed(() => {
  const [base, hash] = props.url.split('#')
  const sep = base.includes('?') ? '&' : '?'

  return `${base}${sep}preview=1${hash ? '#' + hash : ''}`
})

const scale = computed(() => {
  const width = containerWidth.value || PAGE_WIDTH

  return Math.min(width / PAGE_WIDTH, 1) * zoom.value
})

const sizerWidth = computed(() => Math.round(PAGE_WIDTH * scale.value))
const sizerHeight = computed(() => Math.round(contentHeight.value * scale.value))

function readStored() {
  try {
    return window.localStorage.getItem(STORAGE_KEY)
  } catch (e) {
    return null
  }
}

function storeMode(value) {
  try {
    window.localStorage.setItem(STORAGE_KEY, value)
  } catch (e) {
    // storage can be unavailable (private mode); the choice just isn't remembered
  }
}

function pickMode() {
  if (!canEmbedPdf.value) {
    return 'page'
  }

  return readStored() === 'page' ? 'page' : 'pdf'
}

function setMode(value) {
  mode.value = value
  storeMode(value)
}

function changeZoom(delta) {
  zoom.value = Math.min(3, Math.max(1, Math.round((zoom.value + delta) * 100) / 100))
}

function onMediaChange(e) {
  isSmall.value = e.matches

  if (!canEmbedPdf.value) {
    mode.value = 'page'
  }
}

function observeHolder() {
  if (resizeObserver) {
    resizeObserver.disconnect()
  }

  if (!holder.value) return

  const measure = () => {
    containerWidth.value = holder.value ? holder.value.clientWidth : 0
  }

  measure()

  if (typeof ResizeObserver !== 'undefined') {
    resizeObserver = new ResizeObserver(measure)
    resizeObserver.observe(holder.value)
  } else {
    window.addEventListener('resize', measure)
  }
}

function measureContent() {
  const frameEl = previewFrame.value

  try {
    const doc = frameEl && frameEl.contentDocument

    if (doc && doc.documentElement) {
      contentHeight.value = Math.max(
        doc.documentElement.scrollHeight,
        doc.body ? doc.body.scrollHeight : 0,
        400
      )
    }
  } catch (e) {
    // cross-origin should never happen (srcdoc), keep the previous height
  }
}

function onPreviewLoad() {
  measureContent()

  const frameEl = previewFrame.value

  try {
    const doc = frameEl.contentDocument

    if (contentObserver) {
      contentObserver.disconnect()
    }

    if (typeof ResizeObserver !== 'undefined' && doc && doc.documentElement) {
      contentObserver = new ResizeObserver(measureContent)
      contentObserver.observe(doc.documentElement)
    }

    // images (logo data URIs) and web fonts can change the height after load
    if (doc && doc.fonts && doc.fonts.ready) {
      doc.fonts.ready.then(measureContent)
    }
  } catch (e) {
    // ignore
  }
}

async function loadPreview() {
  if (mode.value !== 'page') return

  const token = ++loadToken

  isLoadingPreview.value = true
  previewFailed.value = false

  try {
    const response = await fetch(previewUrl.value, {
      credentials: 'same-origin',
      headers: { Accept: 'text/html' },
    })

    const type = response.headers.get('content-type') || ''

    if (!response.ok || !type.includes('html')) {
      throw new Error('preview unavailable')
    }

    let html = await response.text()

    if (token !== loadToken) return

    const style = `<style id="tb-preview">${PREVIEW_CSS}</style>`
    const meta = '<meta name="viewport" content="width=' + PAGE_WIDTH + '">'

    html = /<\/head>/i.test(html)
      ? html.replace(/<\/head>/i, `${meta}${style}</head>`)
      : `${meta}${style}${html}`

    isLoadingPreview.value = false
    await nextTick()
    observeHolder()

    if (previewFrame.value) {
      previewFrame.value.srcdoc = html
    }
  } catch (e) {
    if (token === loadToken) {
      previewFailed.value = true
      isLoadingPreview.value = false
    }
  }
}

watch(
  () => [mode.value, props.url],
  async () => {
    if (mode.value === 'page') {
      await nextTick()
      observeHolder()
      loadPreview()
    }
  }
)

onMounted(async () => {
  media = window.matchMedia('(max-width: 768px)')
  isSmall.value = media.matches
  media.addEventListener
    ? media.addEventListener('change', onMediaChange)
    : media.addListener(onMediaChange)

  canShare.value = typeof navigator.share === 'function'
  mode.value = pickMode()

  if (mode.value === 'page') {
    await nextTick()
    observeHolder()
    loadPreview()
  }
})

onBeforeUnmount(() => {
  loadToken++

  if (resizeObserver) resizeObserver.disconnect()
  if (contentObserver) contentObserver.disconnect()

  if (!media) return
  media.removeEventListener
    ? media.removeEventListener('change', onMediaChange)
    : media.removeListener(onMediaChange)
})

async function fetchPdfBlob() {
  const response = await fetch(props.url, { credentials: 'same-origin' })

  if (!response.ok || !(response.headers.get('content-type') || '').includes('pdf')) {
    throw new Error('not a pdf')
  }

  return response.blob()
}

const safeName = () => props.fileName.replace(/[\\/:*?"<>|]+/g, '-')

function printBlob(blob) {
  const href = URL.createObjectURL(blob)
  const hidden = document.createElement('iframe')

  hidden.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0'
  hidden.src = href
  hidden.onload = () => {
    try {
      hidden.contentWindow.focus()
      hidden.contentWindow.print()
    } catch (e) {
      window.open(href, '_blank', 'noopener')
    }
    setTimeout(() => {
      document.body.removeChild(hidden)
      URL.revokeObjectURL(href)
    }, 60000)
  }
  document.body.appendChild(hidden)
}

// prints the real PDF (not the on-screen preview)
async function printPdf() {
  try {
    if (mode.value === 'pdf' && frame.value) {
      frame.value.contentWindow.focus()
      frame.value.contentWindow.print()
      return
    }

    printBlob(await fetchPdfBlob())
  } catch (e) {
    window.open(openUrl.value, '_blank', 'noopener')
  }
}

// uses the signed-in session cookie, same as the viewer itself
async function downloadPdf() {
  isDownloading.value = true

  try {
    const blob = await fetchPdfBlob()
    const link = document.createElement('a')
    const href = URL.createObjectURL(blob)

    link.href = href
    link.download = `${safeName()}.pdf`
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)
    setTimeout(() => URL.revokeObjectURL(href), 10000)
  } catch (e) {
    window.open(openUrl.value, '_blank', 'noopener')
  } finally {
    isDownloading.value = false
  }
}

async function sharePdf() {
  try {
    const blob = await fetchPdfBlob()
    const file = new File([blob], `${safeName()}.pdf`, { type: 'application/pdf' })

    if (navigator.canShare && navigator.canShare({ files: [file] })) {
      await navigator.share({ files: [file], title: props.title })
    } else {
      await downloadPdf()
    }
  } catch (e) {
    // the user closed the share sheet, or sharing isn't possible: nothing to do
  }
}
</script>
