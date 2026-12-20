# Bank feeds API (TASK E1)

All endpoints live under `/api/v1/accounting`, behind the normal auth + `company` header, owner-only (`manage accounting`) and
the `accounting_enabled` company flag. Errors: `{success:false, error, message}` with 422 (validation/business rule), 404 (other
company), 501 (Plaid not configured). **Money**: everything stored and returned is **signed minor units** (paise; + deposit, − withdrawal).
**Import rows** are the exception: they carry **major units exactly as the bank prints them** (`"1,234.50"`, `"(500)"`, `"500 Dr"`) unless
`amount_minor` / `balance_minor` is sent.

## Bank accounts
| | |
|---|---|
| `GET /bank-accounts` | list with `balance` (ledger, minor units) and `uncategorized_count` |
| `GET /bank-accounts/summary` | `{total_balance, active_accounts, recent_transactions_count (30 days), plaid_configured, accounts:[{id,name,institution,mask:'**** 4321',balance,currency,provider,last_synced_at,ledger_account,recent_transactions:[last 3 {id,txn_date,description,amount,status}]}]}` in ~9 queries |
| `POST /bank-accounts` | `{name, kind:'bank'|'cash', institution?, last4?, currency_id?, account_id?}`; without `account_id` a leaf ledger account is created under **1000 Assets** (codes 1130–1199 bank, 1101–1109 cash). It is deliberately *not* a child of 1110 Bank / 1100 Cash: those are the posting targets of payments and expenses and an account with sub-accounts becomes a non-postable group. Pass `account_id` of 1110 to use the default bank account. A ledger account can back only one bank account. |
| `PUT /bank-accounts/{id}` | name, institution, last4, currency, is_active, relink `account_id`, `statement_closing_balance` (major units) + `statement_closing_date` |
| `DELETE /bank-accounts/{id}` | 422 when it has transactions; removes an unused ledger account that was created for it |
| `GET /bank-accounts/{id}/reconciliation?as_of=` | `{ledger_balance, statement_balance, statement_balance_source: entered|last_transaction|none, difference, transactions:{uncategorized,categorized,matched,ignored,total}, unreconciled_amount, is_reconciled}` |

## Importing statements
* `POST /bank-accounts/{id}/import/preview` `{text, format?: csv|ofx, mapping?}` → detected `mapping`, `headers`, `delimiter`, `header_line`, `sample`, all normalised `rows`, `closing_balance`, `errors`. Saves nothing. `text` ≤ 45,000 chars.
* `POST /bank-accounts/{id}/import` either `{rows:[{date, description, amount | debit/credit, balance?, external_id?, occurrence?}], source?, closing_balance?, closing_date?}` (≤ 500 rows and ≤ 40 KB per request — the Vercel edge returns 403 for bodies > ~64 KB) or `{text}` (a small pasted statement parsed on the server). Response: `{inserted, duplicates, errors:[{row,message}], categorized, suggested, matched}`.
  * Parsers: CSV (preamble lines skipped, `,` `;` tab `|`, SBI/HDFC/ICICI/Axis/Kotak/IOB headers such as *Withdrawal Amt.*/*Deposit Amt.*/*Narration*/*Chq./Ref.No.*, one signed column or Dr/Cr marker or suffix, `dd/mm/yyyy`, `dd-MMM-yy`, ISO, Indian digit grouping) and OFX/QFX (FITID → `external_id`).
  * De-duplication: `fingerprint = sha1(date|amount|normalised description|bank account)` + unique `external_id`; inserts use `ON CONFLICT DO NOTHING`. Genuinely identical lines in one statement stay distinct through the `occurrence` index (computed by the server, or by the browser for the whole file when it batches).
  * New lines run through the rules (journal posted) and get a suggestion otherwise.

## Transactions
* `GET /bank-transactions?bank_account_id&status&direction=in|out&from_date&to_date&search&limit` (newest first, case-insensitive search).
* `GET /bank-transactions/{id}` → line + `match_candidates` (payments for deposits, expenses for withdrawals: same amount, ±10 days, scored: same day +20, invoice number in description +40, name tokens +15; ≥ 90 with a 15-point lead is "high confidence").
* `POST …/{id}/categorize` `{account_id, memo?, create_rule?}` → journal: deposit **Dr bank ledger / Cr category**, withdrawal **Dr category / Cr bank ledger**, `source_type=bank_transaction`.
* `POST …/{id}/match` `{type: payment|expense, id, force?}` → status `matched`, **no second journal** when the document already moved the same ledger account; if the document's journal used another asset account (clearing 1120, another bank) a transfer entry brings the ledger in line with the statement.
* `POST …/{id}/ignore`, `POST …/{id}/undo` (voids the journal, keeps it for audit).
* `POST /bank-transactions/auto-categorize` `{bank_account_id?, limit?, apply_matches?}` → rules (journals), suggestions, high-confidence matches; never touches decided lines.

## Rules and categories
* `GET/POST/PUT/DELETE /rules` `{name?, match_type: contains|starts_with|regex, pattern, direction: any|in|out, account_id, priority, is_active}`; first match by priority wins; invalid regex → 422.
* `GET/POST/PUT/DELETE /transaction-categories`: leaf chart accounts of type income/expense/liability/equity (`include_assets=1` adds other assets; bank/cash/AR/AP accounts are excluded) with `usage_count`; `POST {name, type, parent_id?, code?}` creates an account (default parents 5200/4000/2000/3000, free code from 5330 / 4200 / 2310 / 3300 in steps of 10). Not deletable while used.

## Plaid (optional)
`POST /plaid/link-token`, `/plaid/exchange {public_token, bank_account_id?, plaid_account_id?, name?}`, `/plaid/sync {bank_account_id}`
answer `501 {message:'Plaid not configured'}` until `PLAID_CLIENT_ID` and `PLAID_SECRET` are set. Env: `PLAID_CLIENT_ID`, `PLAID_SECRET`,
`PLAID_ENV` (sandbox|development|production), `PLAID_COUNTRY_CODES` (default `US,GB,CA`; Plaid does not cover India), `PLAID_WEBHOOK_URL`.
The access token is stored encrypted (`Crypt`) in `bank_accounts.access_token_encrypted`; sync uses `/transactions/sync` with the saved cursor
(amount sign flipped: Plaid positive = money out). `POST /api/v1/accounting/plaid/webhook` is public and only acknowledges (**TODO**: verify the
`Plaid-Verification` JWT before acting on it).

## Database
Migration `2026_12_21_100000_add_bank_feed_columns`: `bank_transactions.balance, suggested_account_id, suggestion_reason, confidence, rule_id`
(+ index on `company_id, matched_type, matched_id`), `bank_accounts.statement_closing_balance, statement_closing_date`.
