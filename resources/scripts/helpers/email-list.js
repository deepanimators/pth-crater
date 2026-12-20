const EMAIL = /^[^\s@,;]+@[^\s@,;]+\.[^\s@,;]+$/

export function parseEmails(value) {
  return String(value || '')
    .split(/[\s,;]+/)
    .map((e) => e.trim())
    .filter(Boolean)
}

export function isValidEmailList(value) {
  const list = parseEmails(value)
  return list.length > 0 && list.every((e) => EMAIL.test(e))
}

export function isValidOptionalEmailList(value) {
  return parseEmails(value).every((e) => EMAIL.test(e))
}

// Customer's own address plus every contact flagged to receive emails.
export function defaultRecipients(customer) {
  if (!customer) return ''
  const list = [customer.email]
  ;(customer.contacts || []).forEach((c) => {
    if (c.receive_emails) list.push(c.email)
  })
  const seen = new Set()
  return list
    .filter((e) => e && !seen.has(e.toLowerCase()) && seen.add(e.toLowerCase()))
    .join(', ')
}

// Everyone that could be picked as a recipient for this customer.
export function recipientChoices(customer) {
  if (!customer) return []
  const choices = []
  if (customer.email) {
    choices.push({ name: customer.contact_name || customer.name, email: customer.email })
  }
  ;(customer.contacts || []).forEach((c) => {
    if (c.email && !choices.some((x) => x.email.toLowerCase() === c.email.toLowerCase())) {
      choices.push({ name: c.name, email: c.email })
    }
  })
  return choices
}

// Returns { [rowIndex]: { name?, email? } } — empty object when everything is valid.
export function validateContacts(contacts, messages) {
  const errors = {}
  const seen = new Set()
  ;(contacts || []).forEach((c, i) => {
    const row = {}
    if (!String(c.name || '').trim()) row.name = messages.name
    const email = String(c.email || '').trim()
    if (!EMAIL.test(email)) row.email = messages.email
    else if (seen.has(email.toLowerCase())) row.email = messages.duplicate
    else seen.add(email.toLowerCase())
    if (Object.keys(row).length) errors[i] = row
  })
  return errors
}
