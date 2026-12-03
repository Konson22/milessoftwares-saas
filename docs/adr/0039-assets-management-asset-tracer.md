# ADR-0039 — Miles Assets Management (Asset Tracer, WHO South Sudan RFP)

- **Status:** Accepted 2026-12-02 (decisions taken by Claude on the owner's behalf while they were
  away; marked **[owner to confirm]** where they should be revisited).
- **Context:** brief `docs/briefs/asset-tracer-who-rfp.md` — "Asset Tracer — Enterprise ICT Asset
  Management and Accountability System" answering RFP WCO/SSD/SERVICES/SOFTWARE/010/BOC/2026.
  The owner asked to incorporate it into `logbook-app` and rename the app to Assets Management.
- **Builds on:** ADR-0025 (app), 0031/0034 (asset register, lifecycle, custody, transfers, QR,
  verification, disposal), 0035 (rentals), 0036 (requests, reservations, check-out/in), 0037.

## 1. Decisions taken

| # | Decision | Why |
| --- | --- | --- |
| D1 | **Rename = display name only.** The product is "Miles Assets Management" (APP_NAME, catalog `application.name`, in-app fallbacks). Code ids stay: directory `logbook-app`, permission keys `logbook.*`, DB `logbook`, URL path `/logbook`, phone package `com.tatook.logbook`. | Renaming ids breaks SSO clients, Central grants, prod deploy scripts, Apache, the phone app and stored audit keys, for no user-visible gain. "Logbook" stays as the name of the *feature* (a book of log sheets) inside the app. |
| D2 | **Extend, don't rebuild.** The RFP is answered inside the existing register (`log_resources`), custody (`log_resource_assignments`), transfers, verifications, disposals, requests and check-outs. | Brief §2 "do not duplicate existing functionality". Most of §7–§22 already exists (see §3). |
| D3 | **Organization = workspace; branches = Central's branch → department layout** (already used by branch-scoped roles in `Member.php`). Field offices / stores / rooms = `log_locations` hierarchy. | Branch scoping already exists for logbooks; it is extended to assets (phase B). |
| D4 | **Employees = `log_people`** (ADR-0033): profile with or without an account, employee id, department, supervisor, employment status. Custody to a member also resolves to their profile for policy counting. | Brief §5 "separate user accounts from employee records" is already the model. |
| D5 | **Allocation policy engine is new** (`log_allocation_rules`, `log_policy_exceptions`) and is enforced inside `Assignments::makeCustodian` — the single custody write path — under a row lock, so it runs at execution whatever screen or API called it. Approval-stage checks call the same `AllocationPolicy::check()`. | Brief §13: check at approval *and* execution; branch restrictions must not hide org-wide totals (the query is unscoped by branch). |
| D6 | **Policy precedence (deterministic):** among active rules matching the asset category, the most specific *scope* wins (department > branch > organization), then a rule naming the holder's position beats one for everyone, then the **lowest** limit, then the newest version. One rule decides; it is reported back. | Brief §13 asks for documented deterministic precedence. "Lowest wins" at equal specificity is the safe choice for accountability. |
| D7 | **Exceptions authorize one extra allocation each** within their scope (holder + category [+ asset]) and window; an expired/revoked exception authorizes nothing new; allocations made under it are flagged (never ended) by the daily sweep. | Brief §14. |
| D8 | **Standalone deployment (no Central) is a separate phase (F)**, not done first. Today sign-in is Central OIDC. The RFP requires an independent deployment; the plan is a `PLATFORM_MODE=standalone` with app-managed auth + local roles reusing the same `Member::can()` surface. **[owner to confirm]** — biggest open item, affects contract. | It touches every request; doing it before the domain gaps risks the whole app. |
| D9 | **No WHO branding, synthetic data only**; the client-facing name for the tender is "Asset Tracer by Miles Global Link" in documents, the product stays Miles Assets Management. **[owner to confirm]** | Brief §29. |

## 2. Current application assessment

Laravel 12 + Inertia React/TS + PostgreSQL (SQLite in unit tests), multi-tenant by
`organization_id` (`TenantModel`), Central OIDC SSO, permissions from `platform/catalog.json`
(imported by Central), append-only `AuditTrail`, private work files, queued notifications with
delivery log + email, `logbook:operations` scheduler, CSV/PDF exports (dompdf), Expo phone app with
an offline outbox. 477 tests (2026-11-29). Asset side: ADRs 0031–0037, all deployed.

## 3. Requirements traceability matrix (brief §4–§30 ≈ RFP Section 5)

The RFP PDF itself was **not attached**; this matrix maps the brief's sections, which restate the
20 requirements. **[owner to confirm]** numbering against RFP §5 when the PDF is available.

| Req | Brief § | Status before | Existing pieces | Gap → phase |
| --- | --- | --- | --- | --- |
| R1 Org & branch structure | 4 | Partial | workspace, Central departments + branches, `log_locations` tree, branch-scoped roles | branch filter on assets/reports/exports/attachments; multi-branch user access → **B** |
| R2 Employees & custodians | 5 | Strong | `log_people`, custody to person/member/department/location | inactive (suspended) blocks allocation; leaver/transfer outstanding-assets view → **A**/**B** |
| R3 RBAC & SoD | 6 | Strong | catalog roles/permissions, custom roles in Central, SoD in transfers/disposal/maintenance/requests | RFP role templates (12) as catalog roles; MFA = Central today → **B**, standalone **F** |
| R4 Asset register | 7 | Strong | code unique per org, serial, barcode, ownership (owned/leased/rented/…), cost+currency, supplier, warranty, photos, documents | duplicate-serial *flag*, invoice/PO ref, lease ref, last verification date shown → **C** |
| R5 Categories & specs | 8 | Strong | categories → types, template spec fields with types/required/units | URL field type; ICT default categories → **C** |
| R6 QR / barcode | 9 | Partial | opaque QR token, labels, phone scanner, sign-in before resolve | 1-D barcode render, bulk label sheets with sizes, browser camera scan → **C** |
| R7 Lifecycle & condition | 10 | Strong | `lifecycle_stage` + availability + condition, guarded transitions, disposal only via workflow | Lost/Damaged statuses mapping; "assigned/in transit" derived badges → **C** |
| R8 Requests & approvals | 11 | Partial | asset requests (approve/allocate), transfer/disposal/maintenance approvals, SoD | unified approval inbox, configurable approval steps by type/branch/category → **D** |
| R9 Allocation & custody | 12 | Strong | custodian/operator, one open custodian per asset, history, condition at issue, check-outs with accessories | allocation types (individual/shared/temporary/replacement), custodian acknowledgement, row lock → **A** |
| R10 Allocation limits | 13 | **Missing** | — | rules, precedence, org-wide count, block + explain → **A (built)** |
| R11 Policy exceptions | 14 | **Missing** | — | exception workflow, expiry, flag, sweep → **A (built)** |
| R12 Temporary replacement | 15 | **Missing** | — | replacement record linking original/replacement/repair → **A2** |
| R13 Handover records | 16 | Partial | check-out/in with accessories and condition, transfer receipt | handover reference + both-party acknowledgement + PDF form → **A2** |
| R14 Movement history | 17 | Partial | audit trail + custody rows + transfer rows | one queryable `log_asset_movements` written by the domain services → **B** |
| R15 Inter-branch transfers | 18 | Partial | request → approve → receive, receiver-only confirmation | dispatch/in-transit stage, multi-asset, partial receipt, disputed → **B** |
| R16 Acceptable-use policies | 19 | **Missing** | — | versioned policies + acknowledgements + not-acknowledged report → **A3** |
| R17 Maintenance & warranty | 20 | Strong | maintenance records MR-, plans, costs per currency, warranty date, notifications | warranty claim reference; replacement link → **A2** |
| R18 Physical verification | 21 | Strong | campaigns VC- with expected snapshot, found/missing, reconcile | outcome set (wrong custodian/condition mismatch), discrepancy approval → **C** |
| R19 Retirement & disposal | 22 | Strong | DSP- with SoD, disposed only through it | data-sanitization evidence field → **C** |
| R20 Notifications | 23 | Strong | in-app + email, deliveries, reminders, dedupe | escalation recipients, exception expiry notices → **A**/**D** |
| — Dashboard & reports | 24–25 | Strong | asset dashboard, report groups, CSV/PDF | Excel (xlsx) export, policy/exception/ack reports → **D** |
| — Import | 26 | **Missing** | — | staged CSV/XLSX import with mapping/preview/errors → **E** |
| — Documents | 27 | Strong | private work files, type/expiry | — |
| — Audit | 28 | Strong | append-only `AuditTrail`, before/after | — |
| — Security | 29 | Strong | server-side auth, tenant isolation tests | branch isolation tests for assets → **B** |
| — Backup & restore | 30 | Ops only | server backups (ops) | in-app backup records + scripted restore test → **E** |

## 4. Architecture

Unchanged modular monolith. New domain services live beside the existing ones in `app/Logbook`:
`AllocationPolicy` (rules, precedence, check, sweep) and `PolicyExceptions` (workflow). They are
called from `Assignments::makeCustodian` (execution) and `AssetRequests` approval (approval stage).
No new infrastructure.

### ERD additions (phase A)

```
log_resource_categories 1──* log_allocation_rules (category_id, scope_type org|branch|department,
                                                   scope_id, position_id?, max_active, effective_from,
                                                   effective_to, version, allow_exceptions, active)
log_allocation_rules    1──* log_policy_exceptions (rule_id, holder_type user|person, holder_id,
                                                   resource_id?, justification, requested_by,
                                                   decided_by, status, effective_from, expires_on)
log_policy_exceptions   1──* log_resource_assignments.policy_exception_id (allocations made under it)
log_resource_assignments  + allocation_type (individual|shared|temporary|replacement), flagged_at, flag_reason
```

## 5. Permission matrix additions (catalog 1.11.0)

| Permission | System Admin | ICT Admin | Central ICT | Branch ICT | Approver | Auditor |
| --- | --- | --- | --- | --- | --- | --- |
| `logbook.allocation_rules.manage` | ✓ | ✓ | | | | |
| `logbook.policy_exceptions.request` | ✓ | ✓ | ✓ | ✓ | | |
| `logbook.policy_exceptions.approve` | | ✓ | | | ✓ | |
| view rules/exceptions | all above + `logbook.reports.view` / `logbook.audit.view` | | | | | ✓ |

SoD: the requester of an exception never decides it; `logbook.manage` alone does **not** approve
exceptions (brief §6 "administrators must not automatically bypass approval rules").

## 6. Implementation plan (incremental, each phase: migrations, tests, report)

- **A — Allocation policy & exceptions** (this session): rules, precedence, enforcement in custody,
  exceptions workflow, expiry sweep + flags, pages, tests (scenarios 6, 7-partial, 8-partial).
- **A2** — temporary replacements, handover records with dual acknowledgement + PDF, warranty claim ref.
- **A3** — acceptable-use policies, versions, acknowledgements, not-acknowledged report.
- **B** — branch scope on assets/reports/exports/files; movement history table; transfer dispatch /
  in-transit / multi-asset / partial receipt / disputed; RFP role templates.
- **C** — register refinements (serial flag, refs, URL field, barcode + bulk labels + browser scan,
  lost/damaged, verification outcomes, sanitization evidence).
- **D** — approval inbox + configurable approval steps; xlsx exports; governance reports; escalation.
- **E** — import (staged), backup records + restore test.
- **F** — standalone deployment mode (app-managed auth, local roles, MFA) **[owner to confirm]**.
- **G** — documentation set (§38), UAT scripts for the 20 scenarios, rename on Central/public site/phone.

## 7. Risks and stakeholder decisions

| Risk / question | Impact | Mitigation / owner |
| --- | --- | --- |
| RFP PDF not in repo | RTM numbering may differ | owner supplies PDF; re-map |
| Standalone (no Central) deployment required | contract compliance | phase F; decide hosting (WHO vs ours), identity (Entra ID?) |
| 8–12 week schedule vs phases A–G | delivery | phases ship independently; A–D cover the operational core |
| Data residency, hosting, backup RPO/RTO | contract | WHO to confirm; propose RPO 24h / RTO 8h |
| Catalog bumps need Central re-import on prod | features invisible until imported | deploy runbook step |
| Phone app (offline) is beyond the RFP (web only) | scope | keep, not offered as contractual |
| Renaming Central product / public site / Play listing | outward-facing | not done; owner decides |

## 8. Phase A as built (2026-12-02, local, uncommitted)

- **Migration** `2026_12_04_100000_allocation_policies` (additive; up/down/up tested on pgsql):
  `log_allocation_rules`, `log_policy_exceptions`, and on `log_resource_assignments`
  `allocation_type`, `policy_exception_id`, `flagged_at`, `flag_reason`. pgsql CHECKs on scope,
  limit, dates, statuses, holder type, allocation type.
- **`AllocationPolicy`**: create / revise (new version from a later day, old one ends the day
  before) / end; `governing()` applies D6 precedence; `held()` counts open custodian rows of the
  holder in the category across the whole organization (shared-use excluded); `check()` /
  `assertAllowed()` explain a refusal ("X already holds 1 in IT equipment, counting every branch;
  rule "…" v1 allows 1. Ask for a policy exception…"); `lockHolder()` (pgsql advisory lock);
  `sweep()` in `logbook:operations` expires exceptions, flags their allocations (never ends them),
  notifies 7 days before expiry and on expiry.
- **`PolicyExceptions`**: request (needs a governing rule that allows exceptions; justification,
  expiry required; optional designated approver), approve/reject (SoD: never the requester;
  designated approver only; `logbook.manage` alone cannot approve), revoke (flags), cancel, close;
  references `PEX-YYYY-######`; notifications category `asset`.
- **Custody (`Assignments::makeCustodian`)** now runs its checks inside the transaction with a row
  lock on the asset and the holder lock, refuses `left`/`suspended` employees, records the
  allocation type and the exception used. Departments/locations default to shared use.
- **Transfers**: approving a transfer to a member/person runs the same check; receipt runs it again
  through `makeCustodian`.
- **Web**: Governance nav group — Allocation rules page (rules in force, earlier versions, new
  version form, precedence explained) and Policy exceptions page (tabs, request form, approve /
  reject / revoke / withdraw / close, "Allocations to resolve" list); allocation type on the
  asset's custodian form.
- **Catalog 1.10.0 (local only; superseded by 1.11.0, §9)**: `logbook.allocation_rules.manage`, `logbook.policy_exceptions.request`,
  `logbook.policy_exceptions.approve` (Manager, Administrator); product name "Miles Assets
  Management". Imported into **local** Central and assignments reassigned; prod needs the same.
- **Rename (D1)**: APP_NAME (.env, .env.example), page title fallback, system-actor fallbacks, GPX
  creator. Phone-app wording ("the Miles Logbook app") unchanged until the store listing changes.
- **Tests**: `tests/Feature/AllocationPolicyTest.php` (7: scenario 6 cross-branch block and shared
  use, scenario 7/8 exception + SoD + one-allocation-per-exception, expiry sweep + flag + no new
  authorization, precedence + suspended employee, versioning + permission, transfer approval
  check). Full suite 484 passed / 2 skipped (SQLite); the three asset suites green on pgsql;
  PHPStan back at the 76-error baseline; `tsc` clean.
- **Not yet**: a check at asset-request approval (requests are bookings, not custody — revisit
  with A2 replacements); branch names fall back to "unknown" when Central shows no branches.

## 9. Phase A3 as built (2026-12-02, local, uncommitted)

- **Migration** `2026_12_04_200000_asset_policies` (additive; up/down/up on pgsql):
  `log_asset_policies` (title, topic, audience everyone | departments), `log_asset_policy_versions`
  (draft → published → superseded; pgsql partial unique indexes: one draft and one published per
  policy), `log_policy_acknowledgements` (per version, holder member | person, `in_app` | `paper`,
  recorded_by, note; unique per version and holder; never edited).
- **`AssetPolicies`**: create (draft v1), update details (audited before/after), save draft,
  publish (previous version superseded, its acknowledgements kept; members addressed are
  notified, email on), archive, acknowledge (signed-in member, version in force, audience only),
  record paper form (officer; file reference required; not a digital signature), `status()` =
  audience (active members + active people without login, filtered by department) with
  acknowledged or not for the version in force.
- **Web**: Governance → Asset policies: list with "Waiting for your acknowledgement", outstanding
  counts for managers; policy page with the version in force, "I have read and accept" button,
  draft editor + publish, "Not acknowledged" list, paper-form recording, versions, history.
- **Catalog 1.11.0**: adds `logbook.asset_policies.manage` (Manager, Administrator). 1.10.0 only
  ever existed in local Central; prod goes 1.9.0 → 1.11.0 in one import.
- **Tests**: `tests/Feature/AssetPoliciesTest.php` (2, scenario 13 + paper/audience). Full suite
  486 passed / 2 skipped; new suites green on pgsql; PHPStan 76 baseline; tsc clean.

## 10. Phase A2 as built (2026-12-02, local, uncommitted)

Decisions (taken while the owner was away): every custody change writes a handover; a person's
custody ends only when a *different* officer confirms the return (direct "end" is refused for
started member/person custody); members acknowledge in the app, officers record signed paper forms
for people without a login (never called a digital signature); replacements go through the normal
custody path so allocation limits apply; temporary and replacement custody need an expected return
date.

- **Migration** `2026_12_04_300000_handovers_and_replacements` (additive; up/down/up on pgsql):
  `log_asset_handovers` (HO-, issue | return, status issued | awaiting_receipt | received |
  cancelled, accessories, missing accessories, condition, faults, damage, return location,
  officer + confirmation time, holder acknowledgement method in_app | paper | not_required; pgsql:
  one open return per custody), `log_asset_replacements` (RPL-, original, replacement, holder,
  reason, repair, custody row, dates, resolution), `log_resource_assignments.expected_return_on`,
  `log_maintenance.warranty_claim_reference`.
- **`Handovers`**: `issue()` called inside `Assignments::makeCustodian` (source custody | transfer |
  replacement); `startReturn()` by the holder or an officer; `receive()` by an officer who is not
  the holder — ends custody (`Assignments::close`), moves the asset to the return location, takes
  the returned condition, resolves an open replacement; `acknowledge()`, `recordPaper()`,
  `cancelReturn()`; `remind()` in `logbook:operations` (due within 2 days → holder; overdue →
  holder + asset officers, once per custody).
- **`Replacements`**: `create()` (original must be held personally, replacement available and not
  allocated to a person, one open replacement per original, optional repair of the original),
  `makePermanent()` (only if the rule allows it as an individual assignment then), `resolve()`
  (other, once no longer held), `settle()`.
- **Web**: Asset management → Issue & return: waiting for your acknowledgement, assets you hold
  (Return), returns to receive, outstanding returns (overdue flagged), temporary replacements
  (issue / make permanent / resolve), handover register with PDF form
  (`resources/views/logbook/handover-pdf.blade.php`, signature lines). Asset custodian form gains
  expected-back date and accessories; maintenance work order gains warranty claim reference.
- **No catalog change** (officer actions use `logbook.assets.manage` / `logbook.manage`).
- **Tests**: `tests/Feature/HandoversTest.php` (4: scenario 9 issue/return/receipt/SoD/PDF,
  paper acknowledgement + overdue reminders once, scenario 7 replacement under exception + permanent
  refused + auto-resolve, warranty claim). Full suite 490 passed / 2 skipped; asset suites green on
  pgsql; PHPStan 76 baseline; tsc clean. Not yet seen in a browser.

## 11. Phase B as built (2026-12-02, local, uncommitted)

Decisions (taken while the owner was away):
- **Branch reach = the widest scope of any role the member holds in this app** (Central's branch →
  departments, via `Member::reach`). Assets are filed by department; an asset with no department is
  organization-level and seen only by workspace-wide roles; a member always sees what they hold.
  Monitored places (non-assets) keep logbook access rules. Out-of-reach assets answer **404**.
- **Transfers that change location must be dispatched** before receipt; custody-only transfers in
  the same place can still be received straight after approval (phone flow unchanged). An approved,
  in-transit or disputed transfer blocks other custody changes of the asset.
- Multi-asset = one request creates one transfer per asset; a **consignment** groups what is
  dispatched together. Receipt stays per asset, so partial receipt is tracked.
- Role templates: ICT officer, Storekeeper and Department manager are **not delegable** (owner
  gives them); Asset custodian, Maintenance officer, Verification officer are.

- **B1 Movement history** — migration `2026_12_05_100000_asset_movements` (pgsql append-only trigger,
  as for the audit log). `Movements::record()` is called by: custody issue/reassignment
  (`makeCustodian`), return receipt, transfer dispatch/receipt, register location edits
  (relocation), verification close (found elsewhere), maintenance with an outside provider
  (repair dispatch/return), retirement and disposal. Each row: from/to custodian and location (ids +
  names then), departments, time, reason, initiated/approved/executed by, related record.
  `Movements::correct()` adds a correction row; nothing edits a movement. Movement history page with
  search/kind/date filters, CSV export, Correct action.
- **B2 Transfer stages** — migration `2026_12_05_200000_transfer_dispatch_stages`:
  `log_transfer_consignments` (CON-, carrier = custody in transit, expected arrival, status
  in_transit | partially_received | disputed | received) and transfer columns (dispatch, receipt
  outcome received | damaged | missing | rejected, resolution). Statuses add in_transit, disputed,
  returned, lost. The dispatcher never confirms receipt; disputes are resolved by an approver or asset
  officer other than the receiver (accept damaged, found and received, returned to source, lost).
  Daily reminder for transfers past expected arrival. Transfers page: new tabs, several-assets
  request, dispatch form, receipt outcome, resolve actions. Phone API accepts in-transit receipt.
- **B3 Branch scope** — `Assets::visible()` + middleware `EnsureAssetReach` on every web and API
  route naming `{resource}`; applied to the register, asset dashboard, asset reports and their
  exports, QR scan (web + phone), asset files, movement history.
- **Exports audited** — `AuditTrail::export()` on movement, assets/compliance/departments/sessions,
  entries, activities and stops exports.
- **Catalog 1.12.0** — 8 RFP role templates: ICT administrator, ICT officer (organization scope =
  central ICT officer, branch scope = branch ICT officer), Storekeeper, Approver, Department manager,
  Asset custodian, Maintenance officer, Physical verification officer. Imported into local Central.
- **Tests**: `tests/Feature/BranchMovementTransferTest.php` (4: scenario 1 isolation on register,
  URLs, label, scan, report + CSV; scenario 10 movements + correction + export audit + pgsql
  trigger; scenario 11 batch, consignment, partial receipt, missing/damaged, resolution, blocked
  custody, dispatcher SoD; overdue reminder). Updated: AccountabilityTest (dispatch first),
  PeopleTest (new delegable roles). Full suite 494 passed / 2 skipped; phase B suites green on
  pgsql; PHPStan 76 baseline; tsc clean. Not yet seen in a browser.
- **Not yet scoped by branch**: lists on the Transfers, Issue & return, Verification and Maintenance
  pages (they are scoped by role/person, not by branch), booking/rental pages. Planned with phase D.

## 12. Phase C as built (2026-12-02, local, uncommitted)

Decisions (taken while the owner was away):
- **RFP statuses are derived, never stored or edited** (`AssetStatus`): disposed, retired, lost,
  in transit, under repair, damaged, then custody → assigned / shared use / in store. The only new
  stored fact is "lost" (reported, cleared when found).
- **Issuing to a person is refused** when the asset is held by someone else (return first), lost,
  damaged/unserviceable/out of service, under repair, in transit, retired or disposed. Transfer
  receipts follow their own path.
- Conditions are the RFP's six: New, Good, Fair, Poor, **Damaged** (new), Unserviceable
  (`unusable`, relabelled).
- Duplicate serials are **flagged for review**, never refused; an officer clears with a note.
- **Verification findings never overwrite records**: closing a campaign marks discrepancies
  pending; someone other than the verifier approves (`logbook.verification.resolve`) — then the
  location moves (with a movement), the condition changes, or the asset is marked lost. Custody is
  never changed by verification: it goes through return/transfer.
- **Disposal needs sanitization evidence** when the asset stores data (IT equipment by default,
  settable on the request); "not possible" only for lost/stolen. A person's custody must be
  returned before a disposal is completed.

- **C1 Register** — migration `2026_12_06_100000_register_refinements`: invoice and lease
  references (purchase_reference = purchase order), serial review columns, lost columns,
  `last_verified_at`, condition CHECK with `damaged`. `AssetStatus` (register column + filter, asset
  page), `AssetRegister` (serial check/review, report lost/found). Spec field types text, number,
  integer, decimal, date, dropdown (choices), boolean, url, with **required**; values are checked
  against the asset type's snapshot on registration and edit (`AssetTemplates::metadataInput/specValue`).
  Starter types **ICT laptop, Network switch, UPS** with the brief's specs; IT category types extended
  to the RFP's ICT list (new workspaces; existing ones keep their list). Asset page register panel;
  type editor supports the new types, choices and required.
- **C2 Labels and scan** — `jsbarcode` (MIT) Code 128 of the asset ID; label sheets QR / barcode /
  both in three sizes, by category or location, branch-scoped. New **Scan** page: USB/Bluetooth
  scanners (keyboard input + Enter), camera via the browser's BarcodeDetector where available,
  manual entry; `scan/lookup` resolves label address, token, asset ID, barcode or serial within reach.
- **C3 Verification** — migration `2026_12_06_200000_verification_campaigns` (result widened to 20
  chars): due date, assigned officers, custodian scope or every asset; expected snapshot
  (location, custodian, condition) per item; outcomes Verified, Missing, Wrong location, Wrong
  custodian, Condition mismatch, Damaged, Unable to verify, Unexpected; scans with duplicate
  detection; discrepancy approval/rejection. Catalog **1.13.0**: `logbook.verification.resolve`
  (Manager, Administrator, Approver, ICT administrator).
- **C4 Disposal** — migration `2026_12_06_300000_disposal_sanitization`: `stores_data`, method,
  reference, date, by whom; completion form section.
- **Tests**: RegisterRefinementsTest (4: scenarios 2, 3, 4, 12), ScanLabelsTest (2),
  VerificationCampaignTest (1: scenario 15), DisposalSanitizationTest (2). Updated
  AccountabilityTest (verification approval flow; disposal sanitization; store custody).
  SQLite suite 503 passed / 2 skipped; PHPStan 76 baseline; tsc clean.
- **Found by PostgreSQL only**: `condition_mismatch` overflowed `varchar(16)` and the request
  returned 500 while `assertSessionHasNoErrors` still passed; fixed in the migration. Phase C is
  verified on the full PostgreSQL suite, not only SQLite.

## 13. Phase D as built (2026-12-02, local, uncommitted)

Decisions (taken while the owner was away):
- **Approval rules are optional**: without one, a workflow keeps one step by any holder of its
  approve permission (existing behaviour, all old tests unchanged). A rule (per request type,
  optionally narrowed to branch, department, category; the most specific wins) names step 1 and
  optionally step 2 approvers (a person, or anyone with the permission), the due days and the
  escalation recipient. Steps are decided by different people; any rejection rejects; only the last
  approval changes the record's status. Only Logbook managers configure rules.
- **Escalation is once per request**, to the rule's recipient or else to every approver.
- **Reporting centre** reports read the records directly inside the viewer's branch reach; at most
  5,000 rows per report (the page says so when cut).
- **Branch scope on lists**: transfers, maintenance, disposals and handovers lists are limited to
  the member's reach, but people always see what they asked for, are assigned or receive (including
  transfers to their department), so cross-branch work still reaches both ends.

- **D1 Approval rules** — migration `2026_12_07_100000_approval_rules` (`log_approval_rules`,
  append-only `log_approval_decisions` with pgsql trigger). `ApprovalFlow::rule/decide/progress/
  mayDecide/save` wired into asset requests (stay under review between steps), transfers, policy
  exceptions, maintenance and disposals. Approval rules page (Governance).
- **D2 Approvals inbox** — `Approvals::pending()` gathers requests, transfers, policy exceptions,
  maintenance, disposals, verification findings and returns to receive, with step progress, due
  date, overdue flag and "yours to decide"; `Approvals::escalate()` in `logbook:operations`.
- **D3 Reporting centre** — `ReportCenter` (21 reports in the RFP's groups: current allocations,
  allocation history, outstanding/overdue returns, shared equipment, temporary replacements,
  policy violations, policy exceptions, assets in transit, unconfirmed receipts, transfer
  discrepancies, under repair, repair costs, warranty expiry, warranty claims, verification
  summary, verification findings & resolution, approval history, pending approvals, policy
  acknowledgements, retirement & disposal history, exports & sensitive events) plus links to the
  register reports, movement history and audit trail. `TableExport` writes CSV, **Excel (.xlsx,
  openspout ^4.28 as in the other apps)** and PDF; every export is audited.
- **D4 Branch scope** on transfer, maintenance, disposal and handover lists and the Issue & return
  page.
- **Fixes found by the full PostgreSQL run** (both affect deployed code):
  `2026_12_07_200000_widen_notification_subject_type` (ADR-0036 notified with subject type
  `asset_reservation`, 17 chars > varchar(16): booking-affected and overdue check-out notices failed
  on pgsql) and `2026_12_07_300000_fix_frequency_checks` (ADR-0037 frequencies hourly / every N days
  / fortnightly / quarterly were refused by stale pgsql CHECK constraints). Test helper `addMember`
  made idempotent (it duplicated grants `logbook()` already made; only pgsql's unique index saw it).
- **Tests**: ApprovalRulesTest (2: scenarios 8, 16), ReportCenterTest (3: scenario 17 exports,
  list scope). PHPStan 76 baseline; tsc clean.
- **Dependency scan**: `composer audit` reports advisories in symfony/http-kernel, symfony/mailer
  and symfony/routing (pre-existing; not from openspout). Update with the next deploy.

## 14. Phase E as built (2026-12-03, local, uncommitted)

**E1 — staged import (brief §26).** Administration › Import. Kinds: assets, staff, offices and
stores, initial custody (suppliers are a text field on assets here, not records: nothing to import).
Upload CSV or Excel (≤ 5 000 rows) → columns mapped (guessed from headers, adjustable; required fields
enforced) → **check**: every row runs through the screens' own services (registration via
`ResourceController::registerImported`, `Personnel::add`, `Organization::savePlace`,
`Assignments::makeCustodian`) inside one transaction that is **rolled back**, so the preview is
exactly what the import will do, rows referring to earlier rows included → preview with per-row
errors and warnings (serial repeated in the file or already registered) → **import** of the rows that
passed, each in its own savepoint → results, an error file (CSV of failed rows with reasons), batch
history. Taken codes are errors (never overwritten); the same file (SHA-256) is refused for the same
kind once imported; custody imports obey allocation rules, return-first and branch rules. Dates
YYYY-MM-DD, DD/MM/YYYY or Excel dates; numbers with thousands separators; currency upper-cased and
checked by the form's rules. Migration `2026_12_10_100000_import_batches`; references `IMP-`.

**E2 — backups (brief §30).** `Backups`: one AES-256 ZIP per organization (all tenant tables as
JSON lines, the users they name, every stored document, a manifest with counts, id digests and
SHA-256), on `LOGBOOK_BACKUP_DISK`, encrypted with `LOGBOOK_BACKUP_KEY`. **Verify** restores it into an
isolated SQLite database built by the migrations and compares rows, ids and documents, recording
passed/failed and the measured restore seconds. `logbook:backups` (daily at `LOGBOOK_BACKUP_TIME`,
`--verify` optional) prunes by retention and tells managers of failures; `logbook:restore-backup`
restores into a named connection that holds none of the organization's records (disaster recovery).
Administration › Backups for monitoring, back up now, verify, download (audited — also the brief's
complete export). Runbook `docs/runbooks/asset-backups.md` with proposed RPO 24h / RTO 8h and an
empty drill log: no claim of working recovery until a production drill is recorded.

**Tests:** `ImportsTest` (3), `BackupsTest` (3). Phase F (standalone deployment without Central)
remains an owner decision.
