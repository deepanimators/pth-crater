import { onMounted, ref } from 'vue'
import { useAccountingStore } from '@/scripts/admin/stores/accounting/accounting'
import { API, downloadFile, useGate } from '@/scripts/helpers/accounting'

/**
 * Shared loading / export logic of the ledger reports.
 * `getParams()` returns the query parameters (as_of | from_date + to_date | extras) for the current filters.
 */
export function useReport(name, getParams) {
  const store = useAccountingStore()
  const { gate, run } = useGate()
  const data = ref(null)
  const loading = ref(false)

  async function load() {
    loading.value = true

    const result = await run(() => store.fetchReport(name, getParams()))

    if (result) data.value = result

    loading.value = false
  }

  function download(format) {
    const stamp = new Date().toISOString().slice(0, 10)

    return downloadFile(
      `${API}/reports/${name}`,
      { ...getParams(), format, download: 1 },
      `${name}-${stamp}.${format}`
    )
  }

  onMounted(load)

  return { data, loading, gate, load, download }
}
