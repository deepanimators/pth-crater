import { describe, it, expect, vi, beforeEach } from 'vitest'
import { useUserStore } from '@/scripts/admin/stores/user'
import { useGlobalStore } from '@/scripts/admin/stores/global'

vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn(), defaults: {}, interceptors: { request: { use: vi.fn() } } } }))

let router
beforeEach(async () => {
  // real route table; lazy view imports are never resolved because we only inspect resolution/guards
  vi.resetModules()
  router = (await import('@/scripts/router/index.js')).default
})

async function go(path) {
  await router.push(path)
  return router.currentRoute.value
}

describe('router guard (ability + owner checks)', () => {
  it('route table contains login and admin routes with requiresAuth meta', () => {
    const names = router.getRoutes().map((r) => r.name)
    expect(names).toContain('login')
    expect(names).toContain('dashboard')
    const dash = router.getRoutes().find((r) => r.name === 'dashboard')
    expect(dash.meta.ability).toBeTruthy()
  })

  it('before the app has loaded the guard lets navigation through', async () => {
    const r = await go('/admin/customers')
    expect(r.fullPath).toBe('/admin/customers')
  })

  it('app loaded + missing ability -> redirected to account.settings', async () => {
    const { useUserStore: U } = await import('@/scripts/admin/stores/user')
    const { useGlobalStore: G } = await import('@/scripts/admin/stores/global')
    const { createPinia, setActivePinia } = await import('pinia')
    setActivePinia(createPinia())
    G().isAppLoaded = true
    U().currentAbilities = []
    const r = await go('/admin/customers')
    expect(r.name).toBe('account.settings')
  })

  it('app loaded + ability present -> allowed', async () => {
    const { useUserStore: U } = await import('@/scripts/admin/stores/user')
    const { useGlobalStore: G } = await import('@/scripts/admin/stores/global')
    const { default: abilities } = await import('@/scripts/admin/stub/abilities')
    const { createPinia, setActivePinia } = await import('pinia')
    setActivePinia(createPinia())
    G().isAppLoaded = true
    U().currentAbilities = [{ name: abilities.VIEW_CUSTOMER }]
    const r = await go('/admin/customers')
    expect(r.fullPath).toBe('/admin/customers')
  })

  it('wildcard ability (*) passes every ability gate', async () => {
    const { useUserStore: U } = await import('@/scripts/admin/stores/user')
    const { useGlobalStore: G } = await import('@/scripts/admin/stores/global')
    const { createPinia, setActivePinia } = await import('pinia')
    setActivePinia(createPinia())
    G().isAppLoaded = true
    U().currentAbilities = [{ name: '*' }]
    const r = await go('/admin/customers')
    expect(r.fullPath).toBe('/admin/customers')
  })
})
