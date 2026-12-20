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
