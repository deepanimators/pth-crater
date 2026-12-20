# TUC Book mobile

TUC Book by TUC Now Solutions — the iOS & Android client for the TUC Book invoicing platform
(estimates, invoices, payments, expenses, customers and items). It talks to your TUC Book server
through its REST API (`/api/v1`).

> Based on the open-source Crater mobile app (AGPL-3.0, see `LICENSE`).

## Requirements

- A running TUC Book server. On first launch enter its endpoint URL
  (for example `https://crmapp.pthapp.co.in`) and sign in with your normal login.
- Node 14/16, Yarn and [Expo CLI](https://docs.expo.dev/) (Expo SDK 42).

## Run locally

```bash
cd mobile
yarn install
yarn start        # then press i (iOS) or a (Android)
```

## App identity

- Name: **TUC Book** (slug `tucbook`)
- iOS bundle identifier / Android package: `com.tucbook.app`

This is a new store identity. Existing installs of the previous `com.craterapp.app` app do not
update to it; it is published as a new listing.

## Hosting note (uploads)

The production host rejects any request body above ~64 KB (HTTP 403). The app therefore shrinks
every picked image on the device (max 600 px, 400 px for avatars; company logo is saved as a JPEG
on a white background, ~35 KB) before uploading. Files that cannot be made small enough
(for example large PDFs) are refused with a message. Details: `docs/mobile/04-branding-settings.md`.

## Docs

See `docs/mobile/` in the repository root.

© TUC Now Solutions. Released under the GNU Affero General Public License v3.
