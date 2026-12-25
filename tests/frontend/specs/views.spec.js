import { describe, it, expect, vi, beforeEach } from 'vitest'
import { flushPromises } from '@vue/test-utils'

vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), defaults: {}, interceptors: { request: { use: vi.fn() } } } }))
import axios from 'axios'
import { mountApp, makeRouter } from '../support/mount'
import Login from '@/scripts/admin/views/auth/Login.vue'
import MfaChallenge from '@/scripts/admin/views/settings/security/MfaChallenge.vue'
import ModuleLockedState from '@/scripts/components/ModuleLockedState.vue'
import { useAuthStore } from '@/scripts/admin/stores/auth'
import { useNotificationStore } from '@/scripts/stores/notification'

const ok = (data = {}) => Promise.resolve({ data })
beforeEach(() => Object.values(axios).forEach((f) => f.mockReset && f.mockReset()))

describe('Login view', () => {
  const mountLogin = () => {
    const router = makeRouter([{ path: '/admin/dashboard', component: { template: '<div/>' } }, { path: '/forgot-password', component: { template: '<div/>' } }])
    return { router, w: mountApp(Login, { router, attachTo: document.body }) }
  }

  it('shows required errors and does not call the API when submitted empty', async () => {
    const { w } = mountLogin()
    await w.find('form').trigger('submit')
    await flushPromises()
    expect(axios.post).not.toHaveBeenCalled()
    expect(w.text()).toContain(window.i18n.global.t('validation.required'))
  })

  it('rejects an invalid email format', async () => {
    const { w } = mountLogin()
    await w.find('input[name=email]').setValue('not-an-email')
    await w.find('input[name=password]').setValue('x')
    await w.find('form').trigger('submit')
    await flushPromises()
    expect(axios.post).not.toHaveBeenCalled()
    expect(w.text()).toContain(window.i18n.global.t('validation.email_incorrect'))
  })

  it('valid submit: csrf cookie -> POST /login -> redirect to dashboard + success toast', async () => {
    axios.get.mockReturnValue(ok())
    axios.post.mockReturnValue(ok())
    const { w, router } = mountLogin()
    await w.find('input[name=email]').setValue('user@example.com')
    await w.find('input[name=password]').setValue('secret123')
    await w.find('form').trigger('submit')
    await flushPromises()
    expect(axios.get).toHaveBeenCalledWith('/sanctum/csrf-cookie')
    expect(axios.post).toHaveBeenCalledWith('/login', expect.objectContaining({ email: 'user@example.com', password: 'secret123' }))
    expect(router.currentRoute.value.path).toBe('/admin/dashboard')
    expect(useNotificationStore().notifications.some((n) => n.type === 'success')).toBe(true)
  })

  it('failed login stays on the page, re-enables the button and surfaces the error', async () => {
    axios.get.mockReturnValue(ok())
    axios.post.mockReturnValue(Promise.reject({ response: { status: 422, statusText: 'x', data: { error: 'These credentials do not match our records.' } } }))
    const { w, router } = mountLogin()
    await w.find('input[name=email]').setValue('user@example.com')
    await w.find('input[name=password]').setValue('bad')
    await w.find('form').trigger('submit')
    await flushPromises()
    expect(router.currentRoute.value.path).not.toBe('/admin/dashboard')
    expect(useNotificationStore().notifications[0].message).toBe(window.i18n.global.t('errors.login_invalid_credentials'))
    expect(w.find('button[type=submit]').attributes('disabled')).toBeUndefined()
  })

  it('password visibility toggle flips input type', async () => {
    const { w } = mountLogin()
    await flushPromises() // BaseIcon renders after mount
    expect(w.find('input[name=password]').attributes('type')).toBe('password')
    await w.find('svg.cursor-pointer, .cursor-pointer').trigger('click')
    expect(w.find('input[name=password]').attributes('type')).toBe('text')
  })
})

describe('MFA challenge view (web)', () => {
  it('verifies the code via /api/v1/mfa/challenge and emits verified', async () => {
    axios.post.mockReturnValue(ok({ ok: true }))
    const w = mountApp(MfaChallenge)
    await w.find('input').setValue('123456')
    await w.find('button').trigger('click')
    await flushPromises()
    expect(axios.post).toHaveBeenCalledWith('/api/v1/mfa/challenge', { code: '123456' })
    expect(w.emitted('verified')).toHaveLength(1)
  })

  it('shows the server validation error for a wrong code and does not emit', async () => {
    axios.post.mockReturnValue(Promise.reject({ response: { data: { errors: { code: ['Invalid code'] } } } }))
    const w = mountApp(MfaChallenge)
    await w.find('input').setValue('000000')
    await w.find('button').trigger('click')
    await flushPromises()
    expect(w.text()).toContain('Invalid code')
    expect(w.emitted('verified')).toBeUndefined()
  })

  it('enrolment-required mode hides the code field', () => {
    const w = mountApp(MfaChallenge, { props: { required: 'enrol' } })
    expect(w.find('input').exists()).toBe(false)
    expect(w.text()).toContain(window.i18n.global.t('mfa.enrolment_required_title'))
  })
})

describe('ModuleLockedState', () => {
  it('uses server message and builds buy link with return_url + checkout=success', () => {
    const w = mountApp(ModuleLockedState, {
      props: { lock: { module: 'crm', message: 'CRM is locked', buy_url: 'https://market.example/buy/crm' } },
      global: { stubs: { 'router-link': { template: '<a class="rl"><slot/></a>', props: ['to'] } } },
    })
    expect(w.text()).toContain('CRM is locked')
    const href = w.find('a[href]').attributes('href')
    const u = new URL(href)
    expect(u.origin).toBe('https://market.example')
    expect(new URL(u.searchParams.get('return_url')).searchParams.get('checkout')).toBe('success')
  })

  it('no buy_url -> no buy link; falls back to default description', () => {
    const w = mountApp(ModuleLockedState, { props: { lock: null }, global: { stubs: { 'router-link': { template: '<a><slot/></a>' } } } })
    expect(w.find('a[href]').exists()).toBe(false)
    expect(w.text()).toContain(window.i18n.global.t('modules.locked_description'))
  })

  it('manage link deep-links the locked module', () => {
    const w = mountApp(ModuleLockedState, {
      props: { lock: { module: 'crm', manage_url: '/admin/modules' } },
      global: { stubs: { 'router-link': { props: ['to'], template: '<a class="manage" :data-to="to"><slot/></a>' } } },
    })
    expect(w.find('.manage').attributes('data-to')).toBe('/admin/modules?module=crm')
  })
})
