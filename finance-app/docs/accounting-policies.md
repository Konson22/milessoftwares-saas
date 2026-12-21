# Accounting treatment in Miles Finance

**Not a statement of compliance.** This describes what the software does so that an organization's accountant can judge it against IFRS, IAS or the standards the organization applies (RFQ 5.15.02, 5.15.03). It does not replace a professional review (5.15.09). No independent review of Miles Finance has been carried out, and none is recorded in this repository. Each point below names the code that does it.

| Area | What the software does | Where |
|---|---|---|
| Basis | Double-entry books on the accrual basis; a cash-basis profit and loss is also available. Every journal balances; the database refuses an unbalanced one. | `Finance/Ledger.php`, `Finance/CashBasis.php` |
| Records | Posted journals are append-only. A correction is a reversing journal; the original stays. Every action is written to an audit trail. | `Ledger.php`, `Finance/Audit.php` |
| Periods | Months are locked; closing a year moves each revenue and expense account to retained earnings in one journal, reversible. | `Finance/Periods.php`, `Finance/YearEnd.php` |
| Statements | Trial balance, income statement, balance sheet, statement of changes in equity, cash flow statement (indirect method), supporting schedules. Comparatives and dimension splits. | `Finance/Statements.php`, `Finance/Reports.php` |
| Foreign currency | Transactions are recorded at the rate of the day. Monetary balances and open documents in another currency are revalued at a chosen date (unrealised difference, reversed next day); the realised difference is posted on settlement. | `Finance/Currencies.php`, `Finance/Revaluations.php` |
| Fixed assets | Straight-line or declining-balance depreciation by category, monthly runs that can be undone. Impairment, revaluation (surplus held in equity, loss to expense), transfer and disposal with gain or loss. | `Finance/FixedAssets.php` |
| Grants | Grant money received is held as deferred grant income (a liability) and recognised as income as eligible spending occurs; spending ahead of receipts is recognised as grant income receivable. | `Finance/Grants.php` |
| Provisions, leases, financial instruments, inventory, deferred tax | **Not built as such.** They can be recorded by manual journal; the software does no measurement for them. | n/a |
| Tax | Tax codes with recoverable and non-recoverable input tax; withholding tax from supplier payments with set rates. | `Finance/Tax.php`, `Finance/Withholding.php` |
| Payroll | Statutory tax and contribution rules are set by the organization. The starter South Sudan set is marked "confirm against the current Financial Act" and has not been confirmed. | `Finance/Payroll/Presets.php` |

What an accountant must still decide: the chart of accounts and policies the organization adopts, whether the categories and presentation match its reporting framework (for example IFRS for SMEs or IPSAS), the treatment of items marked "not built", and whether the statutory rates entered are current.
