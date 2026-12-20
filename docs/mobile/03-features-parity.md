# Mobile ↔ web feature parity (TASK M2)

Scope: the document features of the Expo/React-Native app in `mobile/` (customers, invoices, estimates,
payments, expenses, items, recurring invoices). The repo has no `src/features/`; the real layout is
`src/screens/*` + `src/stores/*` + shared `src/components/*`. Backend contract = repo root `app/`, `routes/api.php`;
web behaviour = `resources/scripts/admin/**`. Product name in user-visible strings: **TUC Book** (locale block is `tucbook`).

Legend: ✅ fixed in M2 · ✔ already correct (verified) · ➜ handled by another task / note.

| # | File(s) | Web behaviour | Mobile gap | Fix |
|---|---------|---------------|-----------|-----|
| 1 | `stores/customer/helpers.js` | `document_type`, contacts, email-list helpers (`resources/scripts/helpers/email-list.js`, `app/Support/Recipients.php`) | none existed | ✅ added `DOCUMENT_TYPES`, `isBillOfSupply`, `parseEmails`, `isValidEmailList`, `defaultRecipients`, `recipientChoices`, `contactsToForm/Params`, `validateContacts` (≤25 rows, name+email required, no duplicate emails) |
| 2 | `stores/customer/validator.js` | `CustomerRequest`: contacts.*.name/email required, distinct | no contacts validation | ✅ `errors.contacts[]` rows |
| 3 | `screens/customers/create-customer/*` | Document type select; multiple contacts editor (name, email, phone, position, primary radio, receives-emails) | fields missing; payload lacked `document_type`/`contacts` | ✅ radio group, `customer-contacts.js` FieldArray (add/remove, one primary kept), payload `document_type` + `contacts`; `contacts` loaded from API on edit |
| 4 | `stores/customer/selectors.js` | – | `customer.name.toUpperCase()` crashes on null name | ✅ null-safe |
| 5 | customers list / filters | `display_name`, `contact_name`, `phone`, `search` params | – | ✔ already sends `display_name`/`search`; list subtitle = contact name (display name is now the company name after the data alignment) |
| 6 | `screens/invoices/create-invoice`, `estimates/create-estimate`, `payments/create-payment` | next-number: `userId=<customerId>` for NEW docs only, never renumber on edit (server reuses sequence but would restamp month/year) | `onCustomerSelect` re-fetched the number on EDIT too | ✅ re-fetch gated by `isCreateScreen` (invoice, estimate, payment); `userId` was already passed → BOS-/INV- chosen server-side |
| 7 | invoice/estimate screens | Bill-to / Ship-to block with street lines; Bill-of-Supply notice | no address display at all, no BOS hint | ✅ new `components/customer-address-block` (name, street 1/2, city/state, zip; BOS banner when `customer.document_type=BILL_OF_SUPPLY` or number starts `BOS-`); form now keeps the selected `customer` object |
| 8 | `components/send-mail/*` (+ 3 callers) | `to` multi (comma/;/space), optional `cc`, prefilled with customer email + contacts that receive emails, contact chips (`RecipientsInput.vue`); backend `EmailList` rule | single email field, `emailFormat` on whole string | ✅ multi-recipient `to`, `cc`, chips, validation (`isValidEmailList`), invoice/estimate/payment pass `customer` |
| 9 | `components/custom-field/Types/DropdownType.js` | GST No custom field is now a Dropdown (options from company setting `gst_numbers`); old free-text values still displayed | legacy value outside `options` vanished from the picker | ✅ current value injected as an extra option |
| 10 | `screens/items/create-item` | taxes visible on edit; taxes resolved against the CURRENT company's tax types (id → name+percent); numbers from strings | saved taxes referencing another company's tax type were not selectable; `JSON.parse` on NaN/strings | ✅ `reconcileTaxes` (stores/item/helper.js) after `fetchTaxes({limit:'all'})`; `toNumber` everywhere; compound flag via `isBooleanTrue` |
| 11 | `components/final-amount/final-amount-calculation.js` | total = subtotal − discount + displayed taxes, numbers not strings | `JSON.parse(...)` (throws on NaN), string `percent`/`amount` concatenated | ✅ `toNumber` coercion, tax merge by `String(tax_type_id)`, `compound_tax` truthiness helper |
| 12 | item `tax_per_item` flag | web bug `tax_per_item === 1` vs Postgres `true` | mobile uses company setting `YES/NO` through `isBooleanTrue` (accepts true/1/'YES') | ✔ no gap (documented) |
| 13 | invoice/estimate defaults | due date = invoice date + `invoice_due_date_days`; expiry + `estimate_expiry_date_days` | hard-coded 7 days | ✅ `defaultDays(settings, key)`; containers pass `selectedCompanySettings` |
| 14 | payments `create-payment.js` | amount vs due check | compared possibly-string numbers | ✅ `Number()` coercion; payment methods are listed from the API (no client mapping needed — "Bank Transfer" etc. come from the server) |
| 15 | expenses | attachment ≤ 48 KB (64 KB edge limit) | – | ➜ `FilePicker` (M3) already compresses/validates; expense screen needs no change; list selector made null-safe, uses per-expense `currency` when present |
| 16 | list selectors (invoice, estimate, recurring, payment, expense) | nested `customer`/`expense_category` may be absent; nested company is a summary (no roles) | destructuring `customer: {…} = {}` throws on `null`; `expense_category.name` on null | ✅ null-safe; currency per customer/expense |
| 17 | recurring invoices | server sends to all contacts that receive emails | nothing to change client-side | ✔ |
| 18 | locales | – | no keys | ✅ `en.json` → single `"tucbook"` block (other locales fall back to English) |

## Known gaps / notes
* Other locale files (`ar`, `de`, …) do not have the `tucbook.*` keys yet → English fallback (`use-translation`).
* The invoice payload now also contains the selected `customer` object (a few KB) – far below the 64 KB hosting edge limit; large attachments are the only risk and are handled by `FilePicker`.
* Bill-of-Supply tax rule is server-side (PDF hides tax rows); the app does not block taxes on BOS customers (same as web).
* Not testable here: no device/emulator; every touched file parses with `@babel/parser` (jsx, flow, classProperties, dynamicImport).
