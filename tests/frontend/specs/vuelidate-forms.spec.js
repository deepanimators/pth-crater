// Validation rules mirror the ones used in the app's forms (Login, Customer, Payment, Settings): vuelidate
// validators with translated messages. These tests protect the rule semantics the forms depend on.
import { describe, it, expect } from 'vitest'
import { reactive, computed } from 'vue'
import { useVuelidate } from '@vuelidate/core'
import { required, email, minLength, numeric, url, helpers, requiredIf, minValue, sameAs } from '@vuelidate/validators'

async function run(rules, state) {
  const form = reactive(state)
  let v
  const { mount } = await import('@vue/test-utils')
  mount({ template: '<div/>', setup() { v = useVuelidate(rules, form); return {} } })
  v.value.$touch()
  await v.value.$validate()
  return v.value
}

describe('vuelidate rules used by the forms', () => {
  const msg = (k) => window.i18n.global.t(k)

  it('required + email with custom translated message', async () => {
    const rules = {
      email: {
        required: helpers.withMessage(msg('validation.required'), required),
        email: helpers.withMessage(msg('validation.email_incorrect'), email),
      },
    }
    let v = await run(rules, { email: '' })
    expect(v.email.$errors[0].$message).toBe('Field is required')
    v = await run(rules, { email: 'nope' })
    expect(v.email.$errors[0].$message).toBe(msg('validation.email_incorrect'))
    v = await run(rules, { email: 'a@b.co' })
    expect(v.$invalid).toBe(false)
  })

  it('password min length', async () => {
    const rules = { password: { required, minLength: minLength(8) } }
    expect((await run(rules, { password: 'short' })).$invalid).toBe(true)
    expect((await run(rules, { password: 'longenough' })).$invalid).toBe(false)
  })

  it('conditional required (requiredIf) and sameAs (password confirmation)', async () => {
    const rules = {
      confirm: { sameAs: sameAs(computed(() => 'secret')) },
      portal: { requiredIf: requiredIf(() => true) },
    }
    const v = await run(rules, { confirm: 'other', portal: '' })
    expect(v.confirm.$invalid).toBe(true)
    expect(v.portal.$invalid).toBe(true)
  })

  it('numeric / minValue / url', async () => {
    const rules = { n: { numeric, minValue: minValue(1) }, u: { url } }
    expect((await run(rules, { n: 'x', u: 'http://a.co' })).n.$invalid).toBe(true)
    expect((await run(rules, { n: 0, u: 'http://a.co' })).n.$invalid).toBe(true)
    expect((await run(rules, { n: 5, u: 'nope' })).u.$invalid).toBe(true)
    expect((await run(rules, { n: 5, u: 'https://a.co' })).$invalid).toBe(false)
  })
})
