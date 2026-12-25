import { describe, it, expect, vi, beforeEach } from 'vitest'
import { useNotificationStore } from '@/scripts/stores/notification'

const logout = vi.fn()
vi.mock('@/scripts/admin/stores/auth', () => ({
  useAuthStore: () => ({ logout }),
}))

import { handleError, showError, showToaster } from '@/scripts/helpers/error-handling'
import utils from '@/scripts/helpers/utilities'
import { getModuleLock } from '@/scripts/helpers/module-locked'
import Ls from '@/scripts/services/ls'

const msgs = () => useNotificationStore().notifications.map((n) => n.message)

describe('error-handling.handleError', () => {
  beforeEach(() => logout.mockClear())

  it('shows a connectivity message when there is no response', () => {
    handleError(new Error('Network Error'))
    expect(msgs()[0]).toMatch(/internet connection/)
  })

  it('logs out when statusText === "Unauthorized"', () => {
    handleError({ response: { status: 401, statusText: 'Unauthorized', data: { message: 'Nope' } } })
    expect(logout).toHaveBeenCalledTimes(1)
    expect(msgs()).toContain('Nope')
  })

  it('falls back to "Unauthorized" message when body has none', () => {
    handleError({ response: { status: 401, statusText: 'Unauthorized', data: { x: 1 } } })
    expect(msgs()).toContain('Unauthorized')
    expect(logout).toHaveBeenCalled()
  })

  it('logs out on legacy " Unauthorized." string body', () => {
    handleError({ response: { status: 401, statusText: '', data: ' Unauthorized.' } })
    expect(logout).toHaveBeenCalled()
  })

  it('logs out on 401 even when statusText is empty (HTTP/2 has no reason phrase)', () => {
    handleError({ response: { status: 401, statusText: '', data: { message: 'Unauthenticated.' } } })
    expect(logout).toHaveBeenCalledTimes(1)
    expect(msgs()).toContain('Unauthenticated.')
  })

  it('logs out on 401 with an empty body and falls back to "Unauthorized"', () => {
    handleError({ response: { status: 401, statusText: '', data: '' } })
    expect(logout).toHaveBeenCalledTimes(1)
    expect(msgs()).toContain('Unauthorized')
  })

  it('a 401 on the logout request itself does not trigger another logout (no loop)', () => {
    handleError({ config: { url: '/auth/logout' }, response: { status: 401, statusText: '', data: {} } })
    expect(logout).not.toHaveBeenCalled()
  })

  it('does not log out for a 403', () => {
    handleError({ response: { status: 403, statusText: '', data: { message: 'Forbidden' } } })
    expect(logout).not.toHaveBeenCalled()
  })

  it('shows first message of each validation error', () => {
    handleError({ response: { status: 422, statusText: 'Unprocessable', data: { errors: { a: ['A1', 'A2'], b: ['B1'] } } } })
    expect(msgs()).toEqual(['A1', 'B1'])
  })

  it('translates known error codes', () => {
    handleError({ response: { status: 422, statusText: 'x', data: { error: 'invoice_number' } } })
    handleError({ response: { status: 422, statusText: 'x', data: { error: 'The invoice number has already been taken.' } } })
    expect(msgs()[1]).toBe(window.i18n.global.t('errors.invoice_number_used'))
  })

  it('boolean error uses message', () => {
    handleError({ response: { status: 500, statusText: 'x', data: { error: true, message: 'Boom' } } })
    expect(msgs()).toEqual(['Boom'])
  })

  it('module 402 shows the server message and does not log out', () => {
    handleError({ response: { status: 402, statusText: 'Payment Required', data: { error: 'module_not_licensed', message: 'Buy it' } } })
    expect(msgs()).toEqual(['Buy it'])
    expect(logout).not.toHaveBeenCalled()
  })

  it('plain message fallback', () => {
    handleError({ response: { status: 500, statusText: 'x', data: { message: 'Server error' } } })
    expect(msgs()).toEqual(['Server error'])
  })

  it('showError passes through unknown text untranslated; showToaster(t=false) too', () => {
    showError('something odd')
    showToaster('raw', false)
    expect(msgs()).toEqual(['something odd', 'raw'])
  })

  it('showError maps disk_* codes to errors.<code>', () => {
    showError('disk_write_failed')
    expect(msgs()[0]).toBe(window.i18n.global.t('errors.disk_write_failed'))
  })
})

describe('module-locked.getModuleLock', () => {
  it('returns null unless 402 module_*', () => {
    expect(getModuleLock(null)).toBeNull()
    expect(getModuleLock({ response: { status: 500, data: {} } })).toBeNull()
    expect(getModuleLock({ response: { status: 402, data: { error: 'other' } } })).toBeNull()
  })
  it('maps fields and read_only', () => {
    const l = getModuleLock({ response: { status: 402, data: { error: 'module_read_only', module: 'crm' } } })
    expect(l).toMatchObject({ module: 'crm', read_only: true, manage_url: '/admin/modules' })
    expect(getModuleLock({ response: { status: 402, data: { error: 'module_not_licensed' } } }).read_only).toBe(false)
  })
})

describe('utilities.formatMoney (minor units)', () => {
  const inr = { precision: 2, thousand_separator: ',', decimal_separator: '.', symbol: '₹' }
  it('divides minor units by 100', () => {
    expect(utils.formatMoney(12345, inr)).toBe('₹ 123.45')
    expect(utils.formatMoney(100, inr)).toBe('₹ 1.00')
    expect(utils.formatMoney(0, inr)).toBe('₹ 0.00')
  })
  it('thousand separators and negatives', () => {
    expect(utils.formatMoney(123456789, inr)).toBe('₹ 1,234,567.89')
    expect(utils.formatMoney(-250000, inr)).toBe('₹ -2,500.00')
  })
  it('defaults to $ and supports swapped symbol / custom separators / precision 0', () => {
    expect(utils.formatMoney(500)).toBe('$ 5.00')
    expect(utils.formatMoney(123456, { ...inr, swap_currency_symbol: true, thousand_separator: '.', decimal_separator: ',' })).toBe('1.234,56 ₹')
    expect(utils.formatMoney(12300, { ...inr, precision: 0 })).toBe('₹ 123')
  })
  it('big values stay exact for bigint-range minor units that fit in double', () => {
    expect(utils.formatMoney(99999999999, inr)).toBe('₹ 999,999,999.99')
  })
})

describe('utilities misc', () => {
  it('isImageFile', () => {
    expect(utils.isImageFile('image/png')).toBe(true)
    expect(utils.isImageFile('application/pdf')).toBe(false)
  })
  it('checkValidUrl', () => {
    expect(utils.checkValidUrl('http://localhost:8000')).toBe(true)
    expect(utils.checkValidUrl('https://tucbook.example.com/a?b=1')).toBe(true)
    expect(utils.checkValidUrl('not a url')).toBe(false)
  })
  it('mergeSettings only copies existing keys', () => {
    const t = { a: 1 }
    utils.mergeSettings(t, { a: 2, b: 3 })
    expect(t).toEqual({ a: 2 })
  })
  it('arrayDifference', () => {
    expect(utils.arrayDifference([1, 2, 3], [2])).toEqual([1, 3])
  })
  it('getBadgeStatusColor / getStatusTranslation', () => {
    expect(utils.getBadgeStatusColor('PAID').color).toBe('#276749')
    expect(utils.getBadgeStatusColor('???')).toBeUndefined()
    expect(utils.getStatusTranslation('NOPE')).toBe('NOPE')
  })
  it('toFormData stringifies arrays and nulls to empty string', () => {
    const fd = utils.toFormData({ a: [1, 2], b: null, c: 'x' })
    expect(fd.get('a')).toBe('[1,2]')
    expect(fd.get('b')).toBe('')
    expect(fd.get('c')).toBe('x')
  })
})

describe('services/ls', () => {
  it('get/set/remove', () => {
    expect(Ls.get('k')).toBeNull()
    Ls.set('k', 'v')
    expect(Ls.get('k')).toBe('v')
    Ls.remove('k')
    expect(Ls.get('k')).toBeNull()
  })
})
