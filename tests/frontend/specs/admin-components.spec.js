import { describe, it, expect, vi } from 'vitest'
import { flushPromises } from '@vue/test-utils'
vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn(), defaults: {}, interceptors: { request: { use: vi.fn() } } } }))
import { mountApp } from '../support/mount'
import CustomerContactsEditor from '@/scripts/admin/components/CustomerContactsEditor.vue'
import RecipientsInput from '@/scripts/admin/components/RecipientsInput.vue'
import PurchaseStatusBadge from '@/scripts/admin/components/PurchaseStatusBadge.vue'
import BaseInputGrid from '@/scripts/components/base/BaseInputGrid.vue'

const opts = (extra = {}) => ({ components: { BaseInputGrid }, ...extra })

describe('CustomerContactsEditor', () => {
  it('add emits a new primary contact when list is empty; second one is not primary', async () => {
    const w = mountApp(CustomerContactsEditor, opts({ props: { modelValue: [] } }))
    await w.find('button.border-primary-500, button[type=button]:last-of-type').trigger('click')
    const first = w.emitted('update:modelValue')[0][0]
    expect(first).toHaveLength(1)
    expect(first[0]).toMatchObject({ is_primary: true, receive_emails: true })

    const w2 = mountApp(CustomerContactsEditor, opts({ props: { modelValue: first } }))
    const addBtn = w2.findAll('button').filter((b) => b.text().includes(window.i18n.global.t('customers.add_contact')))[0]
    await addBtn.trigger('click')
    expect(w2.emitted('update:modelValue')[0][0][1].is_primary).toBe(false)
  })

  it('removing the primary contact promotes the first remaining one', async () => {
    const list = [
      { name: 'A', email: 'a@x.co', is_primary: true },
      { name: 'B', email: 'b@x.co', is_primary: false },
    ]
    const w = mountApp(CustomerContactsEditor, opts({ props: { modelValue: list } }))
    const removeBtn = w.findAll('button').filter((b) => b.text() === window.i18n.global.t('general.remove'))[0]
    await removeBtn.trigger('click')
    const next = w.emitted('update:modelValue')[0][0]
    expect(next).toHaveLength(1)
    expect(next[0]).toMatchObject({ name: 'B', is_primary: true })
  })

  it('renders per-row validation errors', () => {
    const w = mountApp(CustomerContactsEditor, opts({
      props: { modelValue: [{ name: '', email: 'bad' }], errors: { 0: { name: 'Name required', email: 'Bad email' } } },
    }))
    expect(w.text()).toContain('Name required')
    expect(w.text()).toContain('Bad email')
  })
})

describe('RecipientsInput', () => {
  const choices = [{ name: 'Ann', email: 'ann@x.co' }, { name: 'Bob', email: 'bob@x.co' }]

  it('toggles a recipient on and off, case-insensitively, emitting touch', async () => {
    const w = mountApp(RecipientsInput, { props: { modelValue: 'ANN@x.co', choices } })
    const [ann, bob] = w.findAll('button')
    expect(ann.classes()).toContain('bg-primary-500')
    await bob.trigger('click')
    expect(w.emitted('update:modelValue')[0]).toEqual(['ANN@x.co, bob@x.co'])
    await ann.trigger('click')
    expect(w.emitted('update:modelValue')[1]).toEqual([''])
    expect(w.emitted('touch')).toHaveLength(2)
  })

  it('no chips without choices; typing forwards the value', async () => {
    const w = mountApp(RecipientsInput, { props: { modelValue: '' } })
    expect(w.findAll('button')).toHaveLength(0)
    await w.find('input').setValue('a@b.co')
    expect(w.emitted('update:modelValue')[0]).toEqual(['a@b.co'])
  })
})

describe('PurchaseStatusBadge', () => {
  it('mounts for any status without throwing', async () => {
    const w = mountApp(PurchaseStatusBadge, { props: { status: 'PAID' } })
    await flushPromises()
    expect(w.exists()).toBe(true)
  })
})
