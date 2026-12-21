// Detects the platform's "module not licensed" response (HTTP 402, see docs/modules/03-marketplace-api-spec.md)
// so a page can render <ModuleLockedState/> instead of an empty/broken screen.
export function getModuleLock(err) {
  const res = err && err.response
  if (!res || res.status !== 402 || !res.data) return null
  if (!/^module_/.test(res.data.error || '')) return null

  return {
    module: res.data.module || '',
    reason: res.data.reason || '',
    message: res.data.message || '',
    buy_url: res.data.buy_url || '',
    manage_url: res.data.manage_url || '/admin/modules',
    read_only: res.data.error === 'module_read_only',
  }
}
