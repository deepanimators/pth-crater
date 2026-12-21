import { ref, computed } from 'vue'

// Light / dark / system theme. The class `dark` on <html> switches the CSS tokens in
// resources/sass/theme.scss. A tiny inline script in resources/views/app.blade.php applies the
// stored choice before first paint (no flash); this module keeps it in sync at runtime.

export const THEME_MODES = ['light', 'dark', 'system']
const STORAGE_KEY = 'theme'

const mode = ref(readStored())
const systemDark = ref(false)
let mediaQuery = null
let started = false

function readStored() {
  try {
    const value = window.localStorage.getItem(STORAGE_KEY)
    return THEME_MODES.includes(value) ? value : 'light'
  } catch (e) {
    return 'light'
  }
}

function persist(value) {
  try {
    window.localStorage.setItem(STORAGE_KEY, value)
  } catch (e) {
    // storage blocked (private window): the choice still applies for this session
  }
}

const isDark = computed(
  () => mode.value === 'dark' || (mode.value === 'system' && systemDark.value)
)

function apply(animate = false) {
  const root = document.documentElement

  if (animate) {
    root.classList.add('theme-transition')
    window.setTimeout(() => root.classList.remove('theme-transition'), 250)
  }

  root.classList.toggle('dark', isDark.value)
  root.style.colorScheme = isDark.value ? 'dark' : 'light'

  const meta = document.querySelector('meta[name="theme-color"]')
  if (meta) {
    meta.setAttribute('content', isDark.value ? '#0b1120' : '#ffffff')
  }

  window.dispatchEvent(
    new CustomEvent('theme-changed', { detail: { mode: mode.value, dark: isDark.value } })
  )
}

/** Call once before the app mounts. */
export function initTheme() {
  if (started) return
  started = true

  mediaQuery =
    window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)')

  systemDark.value = !!(mediaQuery && mediaQuery.matches)

  if (mediaQuery) {
    const onChange = (e) => {
      systemDark.value = e.matches
      if (mode.value === 'system') apply(true)
    }
    mediaQuery.addEventListener
      ? mediaQuery.addEventListener('change', onChange)
      : mediaQuery.addListener(onChange)
  }

  apply()
}

/** Change the mode locally (instant, stored in localStorage). */
export function setThemeMode(value) {
  if (!THEME_MODES.includes(value)) return

  mode.value = value
  persist(value)
  apply(true)
}

/** Adopt the mode saved on the user's profile (user_settings.theme) after login/bootstrap. */
export function adoptUserTheme(value) {
  if (THEME_MODES.includes(value) && value !== mode.value) {
    mode.value = value
    persist(value)
    apply()
  }
}

export function useTheme() {
  return { mode, isDark, setThemeMode, modes: THEME_MODES }
}
