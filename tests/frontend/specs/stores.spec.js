import { describe, it, expect, vi, beforeEach } from 'vitest'

vi.mock('axios', () => {
  const m = { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn(), defaults: {}, interceptors: { request: { use: vi.fn() } } }
  return { default: m }
})
import axios from 'axios'
import { useNotificationStore } from '@/scripts/stores/notification'
import { useDialogStore } from '@/scripts/stores/dialog'
import { useAuthStore } from '@/scripts/admin/stores/auth'
import { useUserStore } from '@/scripts/admin/stores/user'
import { useCustomerStore } from '@/scripts/admin/stores/customer'
import { usePaymentStore } from '@/scripts/admin/stores/payment'
import { mfaService } from '@/scripts/services/mfa'

const ok = (data) => Promise.resolve({ data })
const fail = (response) => Promise.reject({ response })

beforeEach(() => {
  Object.values(axios).forEach((f) => f && f.mockReset && f.mockReset())
})

describe('notification store', () => {
  it('adds notifications with unique ids and hides by id', () => {
    const s = useNotificationStore()
    s.showNotification({ type: 'success', message: 'a' })
    s.showNotification({ type: 'error', message: 'b' })
    expect(s.notifications).toHaveLength(2)
    const [a, b] = s.notifications
    expect(a.id).not.toBe(b.id)
    s.hideNotification(a)
    expect(s.notifications.map((n) => n.message)).toEqual(['b'])
  })
})

describe('dialog store', () => {
  it('openDialog resolves via stored resolver and closeDialog deactivates', async () => {
    vi.useFakeTimers()
    const s = useDialogStore()
    const p = s.openDialog({ title: 'T', message: 'M', variant: 'danger' })
    expect(s.active).toBe(true)
    expect(s.title).toBe('T')
    s.resolve(true)
    await expect(p).resolves.toBe(true)
    s.closeDialog()
    expect(s.active).toBe(false)
    vi.advanceTimersByTime(400)
    expect(s.title).toBe('')
    vi.useRealTimers()
  })
})

describe('auth store', () => {
  it('login fetches csrf cookie then posts credentials', async () => {
    axios.get.mockReturnValue(ok({}))
    axios.post.mockReturnValue(ok({ ok: 1 }))
    const s = useAuthStore()
    const r = await s.login({ email: 'a@b.co', password: 'x' })
    expect(axios.get).toHaveBeenCalledWith('/sanctum/csrf-cookie')
    expect(axios.post).toHaveBeenCalledWith('/login', { email: 'a@b.co', password: 'x' })
    expect(r.data).toEqual({ ok: 1 })
  })

  it('login failure rejects and shows the translated credentials error', async () => {
    axios.get.mockReturnValue(ok({}))
    axios.post.mockReturnValue(fail({ status: 422, statusText: 'Unprocessable', data: { error: 'These credentials do not match our records.' } }))
    await expect(useAuthStore().login({})).rejects.toBeDefined()
    expect(useNotificationStore().notifications[0].message).toBe(window.i18n.global.t('errors.login_invalid_credentials'))
  })

  it('login clears the password after 1s', async () => {
    vi.useFakeTimers()
    axios.get.mockReturnValue(ok({}))
    axios.post.mockReturnValue(ok({}))
    const s = useAuthStore()
    s.loginData.password = 'secret'
    await s.login({})
    vi.advanceTimersByTime(1100)
    expect(s.loginData.password).toBe('')
    vi.useRealTimers()
  })

  it('logout redirects to /login and notifies; failure redirects to /', async () => {
    axios.post.mockReturnValueOnce(ok({}))
    await useAuthStore().logout()
    expect(window.router.push).toHaveBeenCalledWith('/login')
    axios.post.mockReturnValueOnce(fail({ status: 500, statusText: 'x', data: { message: 'bad' } }))
    await expect(useAuthStore().logout()).rejects.toBeDefined()
    expect(window.router.push).toHaveBeenLastCalledWith('/')
  })

  it('a 401 "Unauthorized" response from any store call triggers logout (POST /auth/logout)', async () => {
    axios.get.mockReturnValue(fail({ status: 401, statusText: 'Unauthorized', data: { message: 'Unauthenticated.' } }))
    axios.post.mockReturnValue(ok({}))
    await expect(useCustomerStore().fetchCustomers({})).rejects.toBeDefined()
    expect(axios.post).toHaveBeenCalledWith('/auth/logout')
  })
})

describe('user store abilities', () => {
  it('hasAbilities: wildcard, string and array forms', () => {
    const s = useUserStore()
    s.currentAbilities = [{ name: 'view-customer' }]
    expect(s.hasAbilities('view-customer')).toBe(true)
    expect(s.hasAbilities('edit-customer')).toBe(false)
    expect(s.hasAbilities(['edit-customer', 'view-customer'])).toBe(true)
    s.currentAbilities = [{ name: '*' }]
    expect(s.hasAbilities('anything')).toBe(true)
    s.currentAbilities = []
    expect(s.hasAbilities('x')).toBe(false)
    expect(s.currentAbilitiesCount).toBe(0)
  })

  it('fetchCurrentUser stores user', async () => {
    axios.get.mockReturnValue(ok({ data: { id: 1, name: 'A' } }))
    const s = useUserStore()
    await s.fetchCurrentUser({})
    expect(s.currentUser).toEqual({ id: 1, name: 'A' })
    expect(axios.get.mock.calls[0][0]).toBe('/api/v1/me')
  })
})

describe('customer store', () => {
  it('defaults to document_type INVOICE and supports BILL_OF_SUPPLY', () => {
    const s = useCustomerStore()
    expect(s.currentCustomer.document_type).toBe('INVOICE')
    expect(s.isEdit).toBe(false)
    s.currentCustomer.document_type = 'BILL_OF_SUPPLY'
    s.resetCurrentCustomer()
    expect(s.currentCustomer.document_type).toBe('INVOICE')
  })

  it('copyAddress copies billing to shipping with type shipping', () => {
    const s = useCustomerStore()
    s.currentCustomer.billing.city = 'Pune'
    s.copyAddress()
    expect(s.currentCustomer.shipping.city).toBe('Pune')
    expect(s.currentCustomer.shipping.type).toBe('shipping')
  })

  it('fetchCustomers fills list + count from meta', async () => {
    axios.get.mockReturnValue(ok({ data: [{ id: 1 }], meta: { customer_total_count: 7 } }))
    const s = useCustomerStore()
    await s.fetchCustomers({ page: 1 })
    expect(s.customers).toEqual([{ id: 1 }])
    expect(s.totalCustomers).toBe(7)
    expect(axios.get).toHaveBeenCalledWith('/api/v1/customers', { params: { page: 1 } })
  })

  it('selectAll toggles selection', () => {
    const s = useCustomerStore()
    s.customers = [{ id: 1 }, { id: 2 }]
    s.selectAllCustomers()
    expect(s.selectedCustomers).toEqual([1, 2])
    expect(s.selectAllField).toBe(true)
    s.selectAllCustomers()
    expect(s.selectedCustomers).toEqual([])
  })
})

describe('payment store', () => {
  it('fetchPayments fills list and total', async () => {
    axios.get.mockReturnValue(ok({ data: [{ id: 3 }], meta: { payment_total_count: 1 } }))
    const s = usePaymentStore()
    await s.fetchPayments({})
    expect(s.payments).toEqual([{ id: 3 }])
    expect(s.paymentTotalCount).toBe(1)
  })

  it('addPayment posts and notifies on success; failure goes through handleError', async () => {
    axios.post.mockReturnValueOnce(ok({ data: { id: 9 } }))
    const s = usePaymentStore()
    await s.addPayment({ amount: 10000 })
    expect(axios.post).toHaveBeenCalledWith('/api/v1/payments', { amount: 10000 })
    axios.post.mockReturnValueOnce(fail({ status: 422, statusText: 'x', data: { errors: { amount: ['Too high'] } } }))
    await expect(s.addPayment({})).rejects.toBeDefined()
    expect(useNotificationStore().notifications.map((n) => n.message)).toContain('Too high')
  })
})

describe('mfaService', () => {
  it('hits the right endpoints with the right bodies', () => {
    axios.get.mockReturnValue(ok({}))
    axios.post.mockReturnValue(ok({}))
    mfaService.status()
    mfaService.enroll()
    mfaService.confirm('123456')
    mfaService.challenge('654321')
    mfaService.regenerateRecoveryCodes('pw', '111111')
    mfaService.disable('pw', '222222')
    expect(axios.get).toHaveBeenCalledWith('/api/v1/mfa/status')
    expect(axios.post.mock.calls).toEqual([
      ['/api/v1/mfa/enroll'],
      ['/api/v1/mfa/confirm', { code: '123456' }],
      ['/api/v1/mfa/challenge', { code: '654321' }],
      ['/api/v1/mfa/recovery-codes', { password: 'pw', code: '111111' }],
      ['/api/v1/mfa/disable', { password: 'pw', code: '222222' }],
    ])
  })
})
