# 05 – TUC Book Accounting: user guide

This guide is for the business owner or bookkeeper. You do not need to be an accountant, but a few ideas help.

## The ideas in one minute

- **Account**: a labelled bucket for money, such as "Bank", "Sales" or "CGST Payable". Accounts are grouped under five headings: Assets (what you own), Liabilities (what you owe), Equity (the owner's share), Income and Expenses.
- **Journal entry**: a record that moves money between accounts. Every entry has at least two lines and the **debits always equal the credits**. TUC Book will not save an entry that does not balance.
- **You rarely write journal entries by hand.** When you send an invoice, record a payment or add an expense, TUC Book posts the entry for you. You only enter journals by hand for things like opening balances, depreciation or corrections.
- Only the **owner** can see the Accounting menu.

Everything below is under **Accounting** in the left menu.

## 1. Chart of accounts

1. Open **Accounting → Chart of Accounts**. A ready-made chart for Indian small businesses is already there: Cash, Bank, Accounts Receivable, Input GST, CGST/SGST/IGST Payable, TDS, Owner's Equity, Sales, Other Income and one expense account per expense category.
2. To add an account choose **New Account**, give it a code (for example `5210`), a name, a type and, if it belongs under another account, a **parent**. Sub-accounts roll up into their parent in every report.
3. Accounts marked **System** (Accounts Receivable, GST payable accounts, Opening Balance Equity…) can be renamed but not deleted, because invoices and payments post to them.
4. To stop using an account, switch it **Inactive**. History stays.

## 2. Opening balances

Do this once, when you start using accounting.

1. Decide the date you are starting from (for example 1 April).
2. Open **Accounting → Journal Entries → New → Opening balance**.
3. Enter what the business had that day: money in each bank account and in cash, equipment, loans, the owner's capital. You do **not** enter customer balances: they come from your invoices automatically.
4. The difference lands in **Opening Balance Equity**. Your accountant can move it to Owner's Equity or Retained Earnings later.

## 3. Bank accounts and importing statements

1. **Accounting → Bank Accounts → New**. Give the account a name (for example "SBI Current ••4321"), pick the ledger account it posts to (Bank) and save.
2. Download a statement from your bank's website as **CSV** (or OFX if your bank offers it) for the period you want.
3. Open the bank account and choose **Import statement**, pick the file, and check the column mapping: date, description, and either one amount column (negative = money out) or separate debit/credit columns. Check the preview and confirm.
4. TUC Book reads the file in your browser and sends it in small batches. Lines already imported are skipped, so importing an overlapping statement is safe. You see how many were added and how many were duplicates.

*Live bank connection (Plaid):* available only if your administrator has configured Plaid keys, and Plaid does not cover Indian banks. For India, importing statement files is the supported route today.

## 4. Categorising transactions

Open **Accounting → Bank Transactions** and filter by status **Uncategorised**.

- Click a line, choose the **account** it belongs to (for example "Bank Charges"), add a memo if you like, and save. TUC Book posts the entry: for a withdrawal, Dr that account / Cr the bank; for a deposit, Dr the bank / Cr that account.
- Tick **Create a rule** to remember it: next time a description containing the same words is categorised automatically.
- **Rules** (**Accounting → Bank Transactions → Rules**): a rule says "if the description contains/starts with/matches *text*, and it is money in/out, use *account*". Rules run top to bottom by priority; the first match wins. Press **Auto-categorise** to apply them to everything uncategorised. Anything not clearly matched stays for you to decide.
- **Ignore** a line that should not be in the books (for example a transfer you already recorded some other way).

## 5. Reconciling with your invoices and expenses

For a **deposit**, TUC Book suggests an existing **payment** you recorded with the same amount near the same date, and ranks it higher when the customer name or invoice number appears in the bank description. For a **withdrawal**, it suggests an existing **expense**.

- Click **Match** to link the bank line to the payment/expense. No second entry is created: the payment already put the money in the bank account.
- If there is no payment yet, categorise the line as income or record the payment first, then match.
- When every line in the statement period is categorised, matched or ignored, and the bank account balance in TUC Book equals the closing balance on your statement, the account is reconciled.

## 6. Manual journal entries

**Accounting → Journal Entries → New**. Choose a date, add lines (account + debit or credit), and save when the totals equal. Use this for depreciation, accruals and corrections. To correct a wrong entry use **Void** (it disappears from reports but stays on record) or **Reverse** (adds an opposite entry on a date you choose). Entries made by invoices, payments, expenses and bank lines are corrected by editing the source document, not the journal.

## 7. Reading the reports

Open **Accounting → Reports**. Pick the dates (This month, This quarter, This financial year, or custom). Download as PDF or CSV. Reports carry your company logo.

| Report | What it answers |
|---|---|
| **Trial Balance** | A list of every account's balance on a date. Total debits must equal total credits. If they do not, tell support. |
| **Income Statement** | Income minus expenses for a period = profit. Accrual basis: counts invoices when sent, not when paid. |
| **Balance Sheet** | What you own, what you owe, and the owner's share on a date. Assets = Liabilities + Equity. The profit of the current year is shown inside Equity. |
| **Cash Flow** | Where cash came from and went: operating (profit adjusted for receivables and payables), investing, financing. The last line equals your cash + bank balance. |
| **General Ledger** | Every line in an account with a running balance. Use it to answer "why is this number what it is". |
| **Accounts Receivable Aging** | Unpaid invoices by how overdue they are: 0-30, 31-60, 61-90, 90+ days. The total equals the Accounts Receivable balance. |

The older **Reports** page (Sales by customer, Sales by item, Profit & Loss, Expenses, Tax summary) still works; its Profit & Loss counts cash received, while the Income Statement counts invoices sent.

## 8. GST accounts

Invoices post tax to **CGST Payable**, **SGST Payable** or **IGST Payable** according to the tax name on the invoice. Bill of Supply invoices have no tax. After you pay GST to the government, record the payment as a bank transaction categorised to the relevant payable account, or as a manual journal. Input tax credit on purchase bills and on expenses with a GST split is posted automatically (see 8b and 8c); TDS is not automatic yet (see roadmap).

## 8a. Credit notes, debit notes, advances and refunds

Open **Accounting → Credit Notes** (or **Debit Notes**).

- **Credit note**: use it when you give a customer money or goods value back (sales return, post-sale discount, a mistake in the invoice). It posts the exact reverse of the invoice: Dr Sales, Dr CGST/SGST/IGST Payable, Cr Accounts Receivable. Pick the customer and, if there is one, the **original invoice**; the credit cannot exceed what the invoice was for. Tick *Apply to the invoice straight away* to reduce the invoice's amount due at once.
- **Debit note**: use it when you need to charge more (extra charge, price correction). It posts Dr Accounts Receivable, Cr Sales, Cr tax payable. Record the money with **Receive payment** on the note.
- Numbers look like `CN-000001/12/2026` and `DN-000002/12/2026` and never change when you edit. A customer set to **Bill of Supply** (or an invoice numbered `BOS-`) gets notes **without any tax**.
- **GST return fields**: each note stores the reason, place of supply, your GSTIN, the customer's GSTIN, the original invoice number and date, and the CGST/SGST/IGST/Cess split. Ask your administrator for the export (there is no screen button yet; API: `GET /api/v1/accounting/sales-notes/cdnr?from_date&to_date&format=csv`) to get the rows for GSTR-1 CDNR (registered customers) and CDNUR (unregistered).
- **PDF**: the note opens as a PDF with your own company logo (Settings → Company Information; only JPEG logos can be embedded).
- **Using a credit**: on the note choose **Apply to invoice** (no journal: the customer simply owes less) or **Refund** (Dr Accounts Receivable, Cr Bank/Cash, record how you paid). **Undo** reverses an application, refund or receipt. A note that has been used cannot be edited or deleted until the use is undone.

**Advance payments and overpayment.** If you record a payment without an invoice, or for more than the invoice still owes, the invoice is paid only up to its due amount and the rest is kept as an **advance** for that customer. Open **Accounting → Customer Credits** to see unapplied credit notes and advances, **Apply** them to an open invoice later, or **Refund** them. The page also shows Accounts Receivable in the ledger against *open invoices minus unapplied credits*; the difference should always be 0.00. A payment whose advance has been applied or refunded cannot be deleted until that is undone.

## 8b. GST on expenses (Input GST)

Open **Accounting → Expense GST**, press **GST** next to an expense, pick the GST tax types and say whether the input tax credit (ITC) is eligible. The expense amount is treated as **tax-inclusive**: TUC Book splits it into the net cost and the GST and posts Dr Expense (net), Dr Input GST (eligible part), Cr Bank/Cash. A non-eligible GST stays in the expense. Remove all taxes to go back to a plain expense.

## 8c. Vendors, bills and payables

See [Purchases & Payables](../purchases/README.md). Bills post Dr Expense, Dr Input GST, Cr Accounts Payable; bill payments post Dr Accounts Payable, Cr Bank. **Accounting → Reports → Accounts Payable Aging** shows what you owe by age and ties to the ledger.

## 9. Closing a period

1. Make sure all bank lines for the period are categorised, matched or ignored.
2. Run the Trial Balance and Balance Sheet and check them with your accountant.
3. In **Accounting → Settings**, set **Lock date** to the last day of the period (for example 31 March). No invoice, payment, expense or journal dated on or before that day can then be added, changed or voided. The owner can move the date back if a correction is truly needed.
4. You do not need a separate "closing" step: profits roll into Retained Earnings automatically in the reports.

## 10. Backups

**Settings → Backup** exports the whole database (including the ledger) as an encrypted file in your private storage. Take one before you lock a period or import a large statement.

## Troubleshooting

| Symptom | What to do |
|---|---|
| "Entry does not balance" | The debit and credit totals differ. Fix the amounts. |
| "Period is locked" | The date is on or before the lock date. Change the lock date or use a later date. |
| Statement import says many duplicates | The lines were already imported. Normal. |
| Upload fails with 403 | The file batch was too big. Reload the page and try again; very large statements are split automatically. |
| Invoice not in the ledger | Drafts do not post. Send the invoice (or mark it as sent). |
| "Credit notes would exceed the invoice total" | The credit notes on that invoice already add up to its total. Pick another invoice or reduce the amount. |
| Cannot edit/delete a note or payment | It was applied, refunded or settled. Open it and press Undo on each line first. |
