import { describe, it, expect, vi, beforeAll } from 'vitest'
import { readFileSync } from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

vi.mock('axios', () => ({
  default: { defaults: { headers: {} }, interceptors: { request: { use: vi.fn() } } },
}))

let axios, interceptor
beforeAll(async () => {
  axios = (await import('axios')).default
  await import('@/scripts/plugins/axios.js')
  interceptor = axios.interceptors.request.use.mock.calls[0][0]
})

describe('axios plugin interceptor', () => {
  it('sets withCredentials and the XHR header', () => {
    expect(axios.defaults.withCredentials).toBe(true)
    expect(axios.defaults.headers.common['X-Requested-With']).toBe('XMLHttpRequest')
  })

  it('adds company + Authorization headers from localStorage', () => {
    localStorage.setItem('selectedCompany', '7')
    localStorage.setItem('auth.token', 'Bearer abc')
    const cfg = interceptor({ headers: { common: {} } })
    expect(cfg.headers.common.company).toBe('7')
    expect(cfg.headers.common.Authorization).toBe('Bearer abc')
  })

  it('omits headers when nothing stored', () => {
    localStorage.clear()
    expect(interceptor({ headers: { common: {} } }).headers.common).toEqual({})
  })

  it('never hard-codes an absolute production domain (CLAUDE.md: use relative URLs / env)', () => {
    const here = path.dirname(fileURLToPath(import.meta.url))
    const src = readFileSync(path.join(here, '../../../resources/scripts/plugins/axios.js'), 'utf8')
    expect(src).not.toMatch(/https?:\/\/[a-z0-9.-]+\.[a-z]{2,}/i)
  })
})
