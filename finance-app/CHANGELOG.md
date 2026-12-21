# Finance changelog

## 1.16.0 (unreleased, branch feature/ecass-gaps)

- **Payroll: percentage split of staff costs (RFQ 5.9.10).** A person's pay can be charged to several cost centre / project / grant lines with shares totalling 100%, from a date. The payroll journal splits gross pay and employer contributions by those shares (to the minor unit); deductions stay untagged. A run is refused when any person's shares do not total 100%. People with no allocation stay untagged, as before. Existing single allocations are carried over as one 100% line.
- **Strict separation of duties (RFQ 5.14.05, 5.14.18).** New setting on the Approval rules page, on for new organizations and off for existing ones. When on, whoever prepared a payment request below the approval limit, or prepared, reviewed or approved a payroll, cannot pay it out. Enforced on the server and audited. The always-on rules are unchanged.
- **Demo dataset for E-CASS (RFQ 5.5.11, 5.9.06, 5.15.08).** `php artisan finance:demo-ecass`, documented in the README. Placeholder rates are labelled "set by E-CASS".
- **Donor report layouts (RFQ 5.3.09).** Per grant, the donor's own categories mapped to accounts with the approved budget; budget, period, cumulative, variance and % spent in the grant's and the books' currency; Excel and PDF; EU-style and USAID-style examples. Spending on unmapped accounts is shown, not dropped.
- **Sign-in security policy (RFQ 6.2.04, 6.2.06-08), in central-app.** Per organization: password length and complexity, expiry, reuse history, lockout, inactivity timeout, second factor on recovery, alerts to the owner; administrators can sign a member out everywhere. Off until an owner sets it.
- **Duplicate payment warning (RFQ 5.14.16).** A supplier payment request with no reference, for the same supplier and amount within 7 days of another payment or open request, is refused until the preparer confirms it is not a duplicate; the confirmation is kept on the request.
