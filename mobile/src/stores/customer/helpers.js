export const addressParams = address => {
  return {
    address_street_1: address?.address_street_1,
    address_street_2: address?.address_street_2,
    city: address?.city,
    country_id: address?.country_id,
    name: address?.name,
    phone: address?.phone,
    state: address?.state,
    zip: address?.zip,
    type: null
  };
};

export const isAddress = object => {
  return object?.address_street_1 ||
    object?.address_street_2 ||
    object?.city ||
    object?.country_id ||
    object?.name ||
    object?.phone ||
    object?.state ||
    object?.zip
    ? true
    : false;
};

/**
 * Document types a customer can have (web: customers.document_type).
 * INVOICE numbers start with INV-, BILL_OF_SUPPLY numbers with BOS- (no tax).
 */
export const DOCUMENT_TYPES = {
  INVOICE: 'INVOICE',
  BILL_OF_SUPPLY: 'BILL_OF_SUPPLY'
};

export const isBillOfSupply = (customer, number) =>
  customer?.document_type === DOCUMENT_TYPES.BILL_OF_SUPPLY ||
  `${number ?? ''}`.startsWith('BOS-');

/* ---------------------------------------------------------------------------
 * Email list helpers (mirror resources/scripts/helpers/email-list.js and
 * app/Support/Recipients.php so mobile and web accept the same input).
 * ------------------------------------------------------------------------- */
const EMAIL = /^[^\s@,;]+@[^\s@,;]+\.[^\s@,;]+$/;

export const parseEmails = value =>
  `${value ?? ''}`
    .split(/[\s,;]+/)
    .map(e => e.trim())
    .filter(Boolean);

export const isValidEmailList = value => {
  const list = parseEmails(value);
  return list.length > 0 && list.every(e => EMAIL.test(e));
};

export const isValidOptionalEmailList = value =>
  parseEmails(value).every(e => EMAIL.test(e));

const uniqueEmails = list => {
  const seen = {};
  return list.filter(email => {
    const key = `${email ?? ''}`.toLowerCase();
    if (!key || seen[key]) return false;
    seen[key] = true;
    return true;
  });
};

// Customer's own address plus every contact flagged to receive emails.
export const defaultRecipients = customer => {
  if (!customer) return '';
  const list = [customer.email];
  (customer.contacts ?? []).forEach(c => {
    if (isTrue(c?.receive_emails)) list.push(c.email);
  });
  return uniqueEmails(list).join(', ');
};

// Everyone who could be picked as a recipient for this customer.
export const recipientChoices = customer => {
  if (!customer) return [];
  const choices = [];
  if (customer.email) {
    choices.push({
      name: customer.contact_name || customer.name,
      email: customer.email
    });
  }
  (customer.contacts ?? []).forEach(c => {
    if (
      c?.email &&
      !choices.some(x => x.email.toLowerCase() === c.email.toLowerCase())
    ) {
      choices.push({name: c.name, email: c.email});
    }
  });
  return choices;
};

// Postgres/Laravel may send booleans as true/false, 1/0 or "1"/"0".
export const isTrue = value =>
  value === true || value === 1 || value === '1' || value === 'true';

/* ---------------------------------------------------------------------------
 * Customer contacts (web: CustomerContactsEditor.vue + CustomerRequest.php)
 * ------------------------------------------------------------------------- */
export const emptyContact = (isPrimary = false) => ({
  name: '',
  email: '',
  phone: '',
  position: '',
  is_primary: isPrimary,
  receive_emails: true
});

// API contacts -> form values (booleans normalised, nulls to '').
export const contactsToForm = contacts =>
  (contacts ?? []).map(c => ({
    id: c?.id,
    name: c?.name ?? '',
    email: c?.email ?? '',
    phone: c?.phone ?? '',
    position: c?.position ?? '',
    is_primary: isTrue(c?.is_primary),
    receive_emails: c?.receive_emails === undefined ? true : isTrue(c.receive_emails)
  }));

// Form values -> API payload (only the fields CustomerRequest accepts).
export const contactsToParams = contacts =>
  (contacts ?? []).map(c => ({
    name: `${c?.name ?? ''}`.trim(),
    email: `${c?.email ?? ''}`.trim(),
    phone: `${c?.phone ?? ''}`.trim() || null,
    position: `${c?.position ?? ''}`.trim() || null,
    is_primary: isTrue(c?.is_primary),
    receive_emails: isTrue(c?.receive_emails)
  }));

// Returns {[rowIndex]: {name?, email?}} — empty when valid (max 25 rows).
export const validateContacts = contacts => {
  const errors = {};
  const seen = {};
  (contacts ?? []).forEach((c, i) => {
    const row: any = {};
    if (!`${c?.name ?? ''}`.trim()) row.name = 'validation.required';
    const email = `${c?.email ?? ''}`.trim();
    if (!EMAIL.test(email)) row.email = 'validation.email';
    else if (seen[email.toLowerCase()]) row.email = 'tucbook.duplicate_email';
    else seen[email.toLowerCase()] = true;
    if (Object.keys(row).length) errors[i] = row;
  });
  if ((contacts ?? []).length > 25) errors._max = 'tucbook.max_contacts';
  return errors;
};
