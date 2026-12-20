# Handoff: shared helpers from M3 (for M2 / M1)

## Upload compression (needed for any file upload — 64 KB request limit)
The FilePicker component already compresses/validates every file, so screens that use
`<Field component={FilePicker} …/>` (expense receipt) need **no change**. If you upload a file any other way:

```js
import {compressImage, checkFileBudget, UPLOAD_LIMITS, isImageFile} from 'utils/image-compress';

const res = await compressImage(pickerResult, {maxDimension: 600, maxBase64Bytes: UPLOAD_LIMITS.FILE_BASE64_BYTES});
if (!res.ok) { /* res.reason: 'image_too_large' | 'failed' → tell the user */ }
const file = res.file; // {uri (jpg), base64, width, height, mimeType: 'image/jpeg', name}
Request.post(path, body, {image: file, imageName: 'attachment_receipt'});
```
`Request` (utils/request.js, M1) builds the body as JSON `{name, data: base64}` inside multipart, so the
**base64 length** is what counts: ≤ 36 KB (logo/avatar), ≤ 48 KB (receipts/other).

## Company preferences now applied immediately (stores/common)
`common/SET_COMPANY_PREFERENCES` (payload `{dateFormat, fiscalYear}`) is dispatched by `updatePreferences`.
Screens must read `state.common.dateFormat` (not a copy).

## For M2 (documents)
* New invoice/estimate defaults still hard-code `moment().add(7, 'days')`
  (`stores/invoice/helpers.js`, `stores/estimate/helpers.js`). Use company settings
  `invoice_set_due_date_automatically` + `invoice_due_date_days`, and `estimate_set_expiry_date_automatically`
  + `estimate_expiry_date_days` (both are in `COMPANY_SETTING_KEYS`).
* Bill-of-Supply / GST: the server decides the prefix from the customer's `document_type`; nothing to compute client-side.
* Company logo/PDFs are server generated; the mobile app only displays `company.logo`.

## From M2 (documents) — done
* Locale keys for M2 live under the single top-level `"tucbook"` object in `mobile/src/locales/en.json` (product name is **TUC Book**).
* Company default due/expiry days are now read from `selectedCompanySettings` (`invoice_due_date_days`, `estimate_expiry_date_days`).
* New shared pieces: `components/customer-address-block`, `components/send-mail` (multi-recipient + cc), `screens/customers/create-customer/customer-contacts.js`,
  helpers in `stores/customer/helpers.js` (email list, contacts, document type) and `stores/item/helper.js` (`reconcileTaxes`, `toNumber`).
* Details per file: `docs/mobile/03-features-parity.md`.

## From M1 (audit of the API layer) — open items for M2 / M3

Found during the M1 audit in files owned by M2/M3 (file:line + recommended fix). Items that M2/M3 have already done above are marked 'verify'. Full audit: `docs/mobile/01-audit.md`.

## For M2 (customers / invoices / estimates / payments / items / expenses screens)

1. **Download/Open PDF is broken on mobile** — `screens/invoices/create-invoice/create-invoice.js:221-225` (`downloadInvoice`) and
   `screens/estimates/create-estimate/create-estimate.js:239-242` do `Linking.openURL(values.invoice_pdf_url)`. The URL is
   `/invoices/pdf/{hash}` behind the `pdf-auth` middleware (web session or Sanctum Bearer). A system browser has neither, so the user
   lands on the web login. Fix: open it the same way reports do — `navigation.navigate(routes.WEBVIEW, {uri, headerTitle})`
   (the WebView screen already sends `Authorization: Bearer <token>`), and on Android append `?preview=1` (the route returns HTML
   when `preview` is present, Android WebView cannot render PDFs). Same for payments (`payment_pdf_url`).
2. **Customer forms**: send `document_type` ('INVOICE'|'BILL_OF_SUPPLY') and `contacts[]` (`{name,email,phone,position,is_primary,receive_emails}`,
   email unique per customer, validated server-side -> 422 with `errors['contacts.0.email']`). Show them in the customer view. Customer list `due_amount` is a numeric **string**.
3. **Invoice/estimate/payment forms**: `GET /next-number?key=...&userId=<customerId>` already works per customer (BOS vs INV) — keep calling it on
   customer change for NEW documents only (an existing document must keep its number).
4. **Send mail** (`components/send-mail`): API accepts `to` as comma-separated/array (EmailList rule), `cc` optional; pre-fill with customer email + contacts where `receive_emails`.
5. **Item taxes**: items list returns `tax_per_item` as a real boolean while invoices return `'YES'/'NO'`; use `isBooleanTrue` everywhere (no `=== 1`).
6. **GST No** is now a Dropdown custom field fed by company setting `gst_numbers` (one per line); `custom_fields` type `Dropdown` options come from the field (see `utils/custom-field.js`).
7. **Bill of Supply**: documents whose number starts with `BOS-` have no tax lines on the PDF; consider hiding tax pickers for `document_type === 'BILL_OF_SUPPLY'` customers.
8. Expense receipts use `/expenses/{id}/upload/receipts` multipart with base64 (see M3 #3 for the size budget). PDF receipts cannot be uploaded (>48 KB blocked by hosting).

## For M3 (branding, assets, locales, app.json, settings screens, image helpers)

1. **Settings -> Endpoint screen** (`stores/setting/helpers.js:95`, `routes.ENDPOINTS_SETTINGS`): hide the menu entry when `LOCK_API_BASE_URL`
   (exported from `config/index.js`) is true. The saga already ignores user input when locked, so this is cosmetic.
2. **Branding**: `components/asset-image/asset-image.js:3-4` (`crater-logo*.png` -> TNS/TUC Book logos), `screens/update-app-version/update-app-version.js:39` (Play Store `com.craterapp.app`),
   `components/file-picker/file-picker.js` (`com.craterapp.app` fallback), `locales/*.json` (`endpoint.url_placeholder` "https://craterapp.com", `endpoint.endpoint_desc` "self-hosted installation of crater",
   validation message examples), `app.json` name/slug/bundle ids (I only added `expo.extra`). Use `APP_NAME` from `config/index.js` for code strings.
3. **Image upload budgets**: `utils/request.js` now refuses `image.base64.length > 60 KB` (`MAX_REQUEST_BODY_BYTES`) with a friendly error; the hosting edge returns 403 above ~64 KB total body.
   Target <= 36 KB of base64 for company logo / avatar / expense receipt images (resize + compress with ImagePicker `quality`/manipulate).
   **Company logo must be a JPEG on a white background**: the PDF engine on Vercel has no GD, so `Company::getPdfLogo()` returns null for non-JPEG logos (web uploader already converts).
4. Company/user settings screens: add `payment_details` (multi-line) and `gst_numbers` (one per line) fields to the company info/preferences screens (keys are already in `COMPANY_SETTING_KEYS`);
   `POST /company/settings` accepts `{settings:{key:value}}`.
5. Date formats: company settings carry `moment_date_format` (e.g. `DD/MM/YYYY`) and `carbon_date_format`; API request dates must stay `YYYY-MM-DD` (`DATE_FORMAT` constant) — that is already the case.

## Mobile-side contracts now guaranteed by M1 (do not break)
* `config/index.js` exports: `APP_NAME`, `APP_VERSION`, `API_BASE_URL`, `LOCK_API_BASE_URL`, `ENFORCE_APP_VERSION`, `MAX_REQUEST_BODY_BYTES`, `normalizeBaseUrl`.
* `utils/request.js` throws `{status, data:{message}}` for network/size/firewall errors (use `handleError(e)`).
* `stores/auth/actions.logout()` = user logout (revokes token); `logoutSuccess()` = local-only logout.
