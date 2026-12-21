import axios from 'axios'
import moment from 'moment'
import { ref } from 'vue'
import utils from '@/scripts/helpers/utilities'
import { useNotificationStore } from '@/scripts/stores/notification'
import { useCompanyStore } from '@/scripts/admin/stores/company'

export const API = '/api/v1/accounting'

/** Message of a failed API call ({success:false,error,message} | {message,errors} | plain). */
export function apiMessage(err) {
  const data = err && err.response && err.response.data

  if (!err || !err.response) {
    return 'Please check your internet connection or wait until servers are back online.'
  }

  if (data && typeof data === 'object') {
    if (data.errors) {
      const first = Object.values(data.errors)[0]
      if (first && first[0]) return first[0]
    }
    if (data.message) return data.message
  }

  return err.message || 'Something went wrong.'
}

export function notifyError(err) {
  useNotificationStore().showNotification({
    type: 'error',
    message: apiMessage(err),
  })
}

export function notifySuccess(message) {
  useNotificationStore().showNotification({ type: 'success', message })
}

/**
 * Turns the access errors of the accounting API into a descriptor the pages render with <AccountingGate>.
 *  402 module_not_licensed  -> { kind: 'licence', buyUrl, manageUrl, graceUntil, reason, module }
 *  403 accounting_disabled  -> { kind: 'disabled' }
 *  403 (JSON)               -> { kind: 'forbidden' }
 * Returns null for every other error (the caller shows a normal notification).
 */
export function handleModuleError(error) {
  const res = error && error.response
  if (!res || !res.data || typeof res.data !== 'object') return null

  const d = res.data

  if (res.status === 402 && d.error === 'module_not_licensed') {
    return {
      kind: 'licence',
      module: d.module || 'accounting',
      reason: d.reason || null,
      message: d.message || null,
      buyUrl: d.buy_url || d.purchase_url || null,
      manageUrl: d.manage_url || '/admin/modules',
      graceUntil: d.grace_until || null,
    }
  }

  if (res.status === 403 && d.error === 'accounting_disabled') {
    return { kind: 'disabled', message: d.message || null }
  }

  if (res.status === 403) {
    return { kind: 'forbidden', message: d.message || null }
  }

  return null
}

/**
 * Page helper: `const { gate, run } = useGate()`; `await run(() => store.fetchX())`.
 * Access errors fill `gate` (rendered by <AccountingGate>), other errors are shown as a notification,
 * and `run` resolves to undefined when the call failed.
 */
export function useGate() {
  const gate = ref(null)

  async function run(factory, { silent = false } = {}) {
    try {
      return await factory()
    } catch (err) {
      const g = handleModuleError(err)

      if (g) {
        gate.value = g
      } else if (!silent) {
        notifyError(err)
      }

      return undefined
    }
  }

  return { gate, run }
}

// ----------------------------------------------------------------- formatting

export function companyCurrency() {
  return useCompanyStore().selectedCompanyCurrency
}

/** minor units -> "₹1,234.50" in the company currency (negative values keep their sign). */
export function formatMinor(amount, currency = null) {
  return utils.formatMoney(Number(amount) || 0, currency || companyCurrency())
}

export function dateFormat() {
  const settings = useCompanyStore().selectedCompanySettings || {}

  return settings.moment_date_format || 'DD/MM/YYYY'
}

export function formatDate(value) {
  if (!value) return ''

  return moment(value).format(dateFormat())
}

/** major units typed by the user ("1,234.5") -> integer minor units. */
export function toMinor(value) {
  if (value === null || value === undefined || value === '') return 0

  const n = Number(String(value).replace(/,/g, ''))

  return Number.isFinite(n) ? Math.round(n * 100) : 0
}

export function fromMinor(minor) {
  if (!minor) return ''

  return (Number(minor) / 100).toFixed(2)
}

/** [from, to] (YYYY-MM-DD) of the company's current fiscal year (setting fiscal_year "start-end" months). */
export function fiscalRange(today = moment()) {
  const settings = useCompanyStore().selectedCompanySettings || {}
  const start = parseInt(String(settings.fiscal_year || '1-12').split('-')[0], 10) || 1

  let year = today.year()
  if (today.month() + 1 < start) year -= 1

  const from = moment({ year, month: start - 1, day: 1 })
  const to = from.clone().add(1, 'year').subtract(1, 'day')

  return [from.format('YYYY-MM-DD'), to.format('YYYY-MM-DD')]
}

export const todayISO = () => moment().format('YYYY-MM-DD')

// ----------------------------------------------------------------- downloads

async function blobMessage(err) {
  try {
    const blob = err.response && err.response.data

    if (blob instanceof Blob) {
      const json = JSON.parse(await blob.text())

      return json.message || 'Download failed.'
    }
  } catch (e) {
    // fall through
  }

  return apiMessage(err)
}

/**
 * Authenticated download through axios (same-origin cookies + company header), saved as a file.
 * `open: true` opens the blob in a new tab instead (PDF preview).
 */
export async function downloadFile(url, params, filename, { open = false } = {}) {
  try {
    const res = await axios.get(url, { params, responseType: 'blob' })
    const href = window.URL.createObjectURL(res.data)

    if (open) {
      window.open(href, '_blank', 'noopener')
    } else {
      const a = document.createElement('a')
      a.href = href
      a.download = filename
      document.body.appendChild(a)
      a.click()
      a.remove()
    }

    setTimeout(() => window.URL.revokeObjectURL(href), 60000)

    return true
  } catch (err) {
    const g = handleModuleError(err)

    useNotificationStore().showNotification({
      type: 'error',
      message: g && g.message ? g.message : await blobMessage(err),
    })

    return false
  }
}

export const SOURCE_ROUTES = {
  invoice: (id) => `/admin/invoices/${id}/view`,
  payment: (id) => `/admin/payments/${id}/view`,
  expense: (id) => `/admin/expenses/${id}/edit`,
  sales_note: (id) => `/admin/accounting/sales-notes/${id}/view`,
}

export const ACCOUNT_TYPES = ['asset', 'liability', 'equity', 'income', 'expense']

export const TYPE_STYLES = {
  asset: { bg: '#DBEAFE', color: '#1E40AF' },
  liability: { bg: '#FFEDD5', color: '#9A3412' },
  equity: { bg: '#EDE9FE', color: '#5B21B6' },
  income: { bg: '#D1FAE5', color: '#065F46' },
  expense: { bg: '#FEE2E2', color: '#991B1B' },
}

export const STATUS_STYLES = {
  posted: { bg: '#D1FAE5', color: '#065F46' },
  void: { bg: '#E5E7EB', color: '#374151' },
  uncategorized: { bg: '#FEF3C7', color: '#92400E' },
  categorized: { bg: '#D1FAE5', color: '#065F46' },
  matched: { bg: '#DBEAFE', color: '#1E40AF' },
  ignored: { bg: '#E5E7EB', color: '#374151' },
}
