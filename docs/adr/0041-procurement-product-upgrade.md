# ADR-0041: Procurement & Sourcing product upgrade (phased)

Status: **Accepted (2026-12-03). Phases 0–2 done (local, uncommitted, 2026-12-04); Phase 3 is the next checkpoint.**
Brief: the owner's "Procurement & Sourcing — Comprehensive Product Upgrade" (47 sections, given
2026-12-03); section numbers below (§n) refer to it. Builds on ADR-0023
(standalone `procurement-app`, P1) and keeps ADR-0020 (project purchasing stays in Projects).

This is a commercial Miles Softwares product. No UNICEF policy, branding or RFI response is built in;
the DPS RFI is only a capability reference.

## 1. Phase 0 — what exists (verified in code, 2026-12-03)

| Area | Today | Gap against the brief |
| --- | --- | --- |
| App | `procurement-app` (Laravel 13, Inertia React, `@miles/ui`), committed `4e28838`; **not deployed**; Central product `procurement` is `planned` | — |
| Identity, tenancy | Central OIDC + PKCE via `platform-client`; `BelongsToTenant` fail closed; composite tenant FKs; `IsolationTest` | supplier-company identity (Phase 3) |
| Settings | one row per tenant: `allow_self_approval`, `require_plan`, `min_quotations` (3), `method_limits`, `invoice_tolerance_percent`, currencies, Finance switch | policy profiles per funding source, deadline policy, sealing mode, committee and COI requirements, numbering |
| Plans | plan + items, approve, revise (revision+1), close | quarter/department plans, planned vs actual, unplanned justification |
| Requisitions | lines (goods/services), approval, amend (revision+1), cancel, close when done | emergency flag, funding references per line, line allocation (aggregation) |
| Suppliers | staff register: name, type, contacts, registration/tax numbers, `categories` **free-text JSON**, status active/inactive/suspended | structured categories, documents with expiry, qualification, performance |
| Sourcing | one engine for RFQ/RFP/tender/direct/framework *label*; one `requisition_id` per event; items link to `requisition_line_id`; invitations; criteria fixed at issue | lots, addenda/versioning, clarifications, policy snapshot, aggregation |
| Quotations | **staff-entered only**; currency + rate; `late` flag (server time) | supplier submissions, versions, withdrawal rules, deadline policy |
| Sealed bids | `sealed` forced on RFP/tender; prices **hidden from the Inertia payload until close — not encrypted at rest** (verified `Sourcing::comparison`) | controlled opening by permission, opening record, encryption (checkpoint, §4) |
| Evaluation | criteria `pass_fail` or score (`max_score`), mandatory flag; scores per evaluator | weights, minimum technical score, methods (lowest compliant / weighted / QCBS-style), consolidation |
| Award | one quotation per award; recommend → approve; deviation reason required when not lowest compliant or fewer than `min_quotations` | lots, partial and multiple awards, unsuccessful notices |
| Orders, receiving, invoices | PO from award or direct; amend with snapshot; receipts (goods/services) bounded by order; three-way match; optional `finance.bill.received` outbox | delivery schedule, supplier acknowledgement (Phase 3/4) |
| Approvals | rule engine: amount band, department, method, ≤6 ordered steps (permission or member); SoD refusals **enforced** in code unless `allow_self_approval` | committee steps, delegation |
| Audit | append-only trigger on `procurement_audit_events` (pgsql) | grants review, export |
| Documents | `procurement_documents` attached to records | document packages (Phase 2) |
| Tests | **36 cases: 35 pass, 1 skipped** (SQLite; the skip is pgsql-only) | — |

Not found in the repository: the earlier "UNICEF DPS gap assessment" the brief mentions. Findings
above are from the code itself.

## 2. Decisions

- **D1 One engine, capability groups.** Standard / Professional / Enterprise are permissions and
  settings on the same records (catalog roles and a `capabilities` setting), never separate engines or
  copies. Turning a capability off hides new actions; history stays readable.
- **D2 Policy snapshot.** When a sourcing event is issued, the applicable policy (method limits,
  min quotations, deadline policy, sealing mode, evaluation method, weights, COI requirement) is copied
  into the event (`policy_snapshot` JSON, versioned config — allowed by the brief §43). Later setting
  changes never alter a running competition.
- **D3 Deadline policy** per organization (and per event at issue): `strict` (refuse after the
  deadline), `record_late` (keep, ineligible), `exception` (accept with an authorized, recorded reason).
  Server time only; the check runs under a row lock on the event.
- **D4 Sealed opening.** Sealed prices stay unreadable (payload, comparison, exports, documents,
  notifications, audit details) until an **opening** by a holder of `procurement.bids.open` after the
  deadline, recorded with who/when. The opener cannot be the event's creator when SoD is enforced.
  Encryption at rest of bid contents is a **checkpoint** decision (key management), not done silently.
- **D5 Weighted evaluation.** Criteria get `weight` (percent) and an optional minimum technical
  score; methods: lowest compliant, weighted (technical + financial), technical-then-financial.
  Weights must sum to 100 at issue. Mandatory failures exclude a bid whatever its price. The system
  recommends; people decide; deviations are recorded.
- **D6 Committees and conflict of interest.** Committees are named member sets with roles
  (chair, technical, financial, observer…). An event may require a committee and COI declarations
  (by policy). Evaluators without a declaration — or who declared a conflict — cannot score.
- **D7 Structured categories** replace the free-text `suppliers.categories` by an additive migration:
  a `procurement_categories` tree (category → subcategory), a supplier–category pivot, backfilled from
  the JSON text (exact-name match, else a created category flagged for review); the JSON column stays
  until a later release.
- **D8 Supplier documents** with type, issue/expiry, verification and versions, reusing
  `procurement_documents` storage and access checks. Expiry shows in compliance status and an
  expiring-documents list until the notifications slice adds scheduler reminders (§5.3).
- **D9 Supplier portal (Phase 3) is a checkpoint**: a supplier-company identity on Central (separate
  from staff membership) needs a Central change; designed in its own ADR before code.

- **D10 Policy profiles** (decided 2026-12-04 while building the policy screen): a profile is a named
  set of rule changes for some funding (a donor, a fund): minimum quotations, method limits, deadline
  policy, committee methods, declarations, sealed methods. It is matched by the requisition's funding
  reference (case ignored) or chosen on the draft, and copied into the snapshot at issue.
  Self-approval stays the organization's: a profile never loosens separation of duties. RFP and
  tender are always sealed; the organization or a profile may seal more methods.

## 3. Phases (brief §42) and checkpoints

| Phase | Content | Status |
| --- | --- | --- |
| 0 | inspection, baseline, this ADR | **done** |
| 1 | policy snapshot, deadline policy, controlled sealed opening, SoD enforcement settings, audit grants, regression tests | **done** (§4) |
| 2 | categories, supplier documents/expiry, weighted evaluation, committees, COI, policy configuration UI, notifications, document packages, reports | **done** (§5) |
| 3 | supplier identity + portal + qualification | **checkpoint** (Central identity change) |
| 4 | e-submissions, encryption of sealed bids, clarifications, publication | **checkpoint** (key management) |
| 5–7 | DPS pools, aggregation, frameworks/LTAs, auctions | later, each a checkpoint |
| 8–9 | operational readiness, future | — |

## 4. Phase 1 as built (2026-12-03, local, uncommitted)

- **Migration** `2026_12_11_100000_sourcing_governance` (additive): `workspaces.late_policy`
  (default `record_late`, today's behaviour); `sourcing_events.policy_snapshot`, `late_policy`,
  `bids_opened_at`, `bids_opened_by`; `quotations.eligible`, `late_reason`, `late_accepted_by`.
  Sealed events already closed before the release count as opened (nothing visible becomes hidden).
  pgsql CHECKs on the policy values.
- **Policy snapshot (D2):** `Sourcing::issue` stores `SourcingEvent::policy()` (min quotations,
  method limits, self-approval, late policy). Award checks read the event's policy, so changing
  settings after issue changes nothing in a running competition.
- **Deadline policy (D3):** judged on server time under the event's row lock.
  - `strict` refuses;
  - `record_late` keeps the offer, flagged and ineligible: listed, never ranked, never awardable, not
    counted toward the minimum;
  - `exception` needs a written reason, recorded with who accepted it.
  - An offer received in time can no longer be replaced after the deadline.
- **Sealed opening (D4):** prices stay hidden after closing until `Sourcing::openBids`.
  - Needs the new permission `procurement.bids.open` (catalog **1.1.0**, manager role, sensitivity 3,
    separation-of-duties warning with `sourcing.manage`).
  - Only after closing, once, never by the event's creator unless the policy allows self-approval.
  - Recorded as `sourcing.bids_opened` with counts, never amounts.
  - Award recommendation requires it.
  - Encryption at rest is **not** done: values are protected in the application (payload, comparison,
    audit, award), not from database administrators — stated, not claimed otherwise (checkpoint, §3).
- **Separation of duties:** already enforced in code (not only warned): own requisition, two steps of
  one round, receiving one's own order; now also opening one's own sealed event.
- **Audit:** the PostgreSQL trigger keeps `procurement_audit_events` append-only for every role,
  including the owner, so no grant review was needed for protection.
- **UI:** "Open sealed bids" for holders of the permission; the event shows the deadline policy and
  who opened the bids; late offers say "late, not eligible" or "late, accepted" with the reason; the
  quotation form asks for the reason only when the event allows exceptions; Settings → "Quotations
  after the deadline".
- **Tests:** `SourcingGovernanceTest` (5) plus the reworked sealed-price test.
  - SQLite: 40 passed, 1 skipped. PostgreSQL: 41 passed.
  - PHPStan: 0 errors (as before). TypeScript clean.

## 5. Phase 2 progress (2026-12-03, local, uncommitted)

### 5.1 Weighted evaluation (D5) — done

- **Migration** `2026_12_11_200000_weighted_evaluation`: `sourcing_events.evaluation_method`
  (`lowest_compliant` default = previous behaviour, `weighted`, `technical_then_financial`),
  `financial_weight`, `min_technical_score`; `evaluation_criteria.weight`; pgsql CHECKs.
- Set with the criteria while the event is a draft (so fixed at issue); `issue` re-checks the weights.
  - Weighted: scored criteria + price = 100.
  - Technical-first: scored criteria = 100 plus a minimum technical score (percent).
- **Comparison**:
  - a scored criterion earns `average / max × weight`;
  - technical percent = points ÷ technical weight;
  - financial points = price weight × lowest qualified price ÷ this price, computed only once prices
    are open (sealed events show none before opening);
  - weighted ranks by total points (price breaks ties); technical-first ranks by price among offers at
    or above the minimum.
  - Mandatory failures, late offers and offers below the minimum are never ranked or awardable,
    whatever the price or points.
  - Choosing other than rank 1 needs a written deviation ("not the highest-scoring offer" under
    weighted).
- **UI**: the criteria panel shows the method, price weight, technical minimum and per-criterion
  weights, with a running total; the quotation table shows technical % and points; new compliance labels.
- **Tests**: `WeightedEvaluationTest` (4). SQLite 44 passed / 1 skipped, PostgreSQL 45, PHPStan 0.

### 5.2 Structured categories (D7) — done

- **Migration** `2026_12_11_300000_procurement_categories`:
  - `procurement_categories`: two levels; names unique per level via `name_key` + `parent_key`; kinds
    goods / services / works / mixed; deactivated rather than deleted.
  - `supplier_categories`: links suppliers to categories.
  - `sourcing_events.category_id`.
  - **Backfill:** every free-text name in `suppliers.categories` became a top-level category per
    organization, flagged `needs_review`, and linked to its suppliers. The text column stays, kept in
    step, for one release.
- **`Categories`** service:
  - a supplier's categories are given by id or by name; an unknown name becomes a flagged category,
    so nothing typed is lost;
  - a parent category's supplier list includes its subcategories';
  - an event takes only an active category of its own organization.
- **UI**:
  - Buying › Categories: the tree, a "to review" badge, supplier counts that link to the filtered
    supplier list; managed by holders of `procurement.suppliers.manage`.
  - Supplier list: "Serves" filter.
  - Event details: category picker. The invite list marks the suppliers serving that category.
- **Tests**:
  - `CategoriesTest` (3), plus an isolation case for categories and sealed-bid opening.
  - The `requisition()` test helper now picks the newest requisition by number, since two made in the
    same second share a timestamp.
  - SQLite 48 passed / 1 skipped, PostgreSQL 49, PHPStan 0, TypeScript clean.

### 5.3 Supplier documents and expiry (D8) — done

- **Migration** `2026_12_11_400000_supplier_documents` (additive):
  - `supplier_document_types`: what each organization asks suppliers for. Names unique per organization
    via `name_key`; required or not; with or without an expiry date; optionally only for one category;
    deactivated rather than deleted.
  - `supplier_documents`: one version of one supplier's document of a type. The file is a
    `procurement_documents` row (same storage and download checks). Reference, issue date, expiry date,
    status `pending` / `verified` / `rejected` / `superseded`, who uploaded it and who verified it.
  - PostgreSQL checks on the status and on expiry not preceding issue, and one current document per
    supplier and type (partial unique index; superseded rows stay).
- **`SupplierDocuments`**:
  - an organization may adopt a standard starter set once, then change which kinds are required;
    a repeated name is refused;
  - a new upload supersedes the previous version, which is kept;
  - a kind that expires cannot be filed without its expiry date;
  - verification is a separate decision (`verified` or `rejected`). A rejection needs a written note.
    The uploader cannot verify it unless the organization allows self-approval;
  - compliance for a supplier is `missing`, `pending`, `rejected`, `expired`, `expiring` (within 30
    days) or `verified`. A kind tied to a category is asked only of suppliers serving that category.
    Required documents count as in date when verified, including those expiring inside the window.
- **UI**: Buying › Supplier documents (the kinds of document, adopting the standard set, and what is
  expiring), and a compliance panel on the supplier page (upload and verify, with the rejection reason
  in the form). Managed by holders of `procurement.suppliers.manage`.
- **Reminders**: procurement has no notifier yet. Expiry is the compliance state and the expiring-documents
  list. Scheduler reminders wait for the notifications slice; they are not built here.
- **Tests**: `SupplierDocumentsTest` (5). SQLite 53 passed / 1 skipped, PostgreSQL 54, PHPStan 0,
  TypeScript clean.

### 5.4 Committees and conflicts of interest (D6) — done

- **Migration** `2026_12_11_500000_committees_and_conflicts` (additive):
  - `procurement_committees` (names unique per organization, deactivated rather than deleted) and
    `procurement_committee_members` (one row per person; roles chair, member, technical, financial,
    secretary, observer; one chair).
  - `sourcing_events.committee_id` and `committee_snapshot`: the members copied at issue (D2).
  - `conflict_declarations`: one per person and event; pgsql CHECK that a conflict has details.
  - `workspaces.committee_methods` (methods that need a committee) and
    `require_conflict_declaration`. Defaults keep today's behaviour.
- **`Committees`** service:
  - managed by holders of `procurement.sourcing.manage`; members must belong to the organization;
  - the committee is chosen while the event is a draft; `issue` refuses without one when the policy
    asks for it, refuses a committee with nobody who scores, and copies the members;
  - with a committee, only its chair, members and technical/financial evaluators score (they still
    need `procurement.evaluate`); secretaries and observers do not;
  - without a committee, holders of `procurement.evaluate` declare;
  - with declarations required (fixed in the policy snapshot), nobody scores before declaring;
  - "no conflict" may later become "conflict"; a conflict is never withdrawn. Whoever declared one
    cannot score, and their earlier scores stop counting in the comparison;
  - audited: `committee.*`, `sourcing.committee_set`, `sourcing.conflict_declared` /
    `sourcing.no_conflict_declared` (the details stay in the declaration, shown to sourcing managers).
- **UI**: Buying › Committees; a committee panel on the event (choose it, members with their
  declaration state, "Declare conflicts of interest"); the Evaluate button is hidden with the reason
  shown when the person may not score; Settings → "Committees and conflicts of interest".
- **Tests**: `CommitteesTest` (5, including isolation). SQLite 58 passed / 1 skipped, PostgreSQL 59,
  PHPStan 0, TypeScript clean. Migrated on the local dev database.

### 5.5 Notifications — done

- **Migration** `2026_12_11_600000_notifications`: `procurement_notifications` (title, short text, link
  inside Procurement, one per recipient and dedupe key, read/emailed times) and
  `procurement_notification_settings` (email on/off per category: approvals, sourcing, suppliers).
- **`Notifications`** (after Logbook's engine): runs on the queue after the change commits
  (`App\Jobs\RunInWorkspace`). Each recipient is checked against Central's effective access (and
  the permission the notice is about). Nobody is told about what they did themselves. Important
  notices are also emailed (`ProcurementNotice`) unless the person turned the category off. No bid
  prices in anything told.
- **`Notices`** (what is told):
  - an approval step waiting: to the member it names, or everyone holding its permission, never the
    submitter unless self-approval is allowed. Hooked once in `Approvals::start`/`decide`, so it
    covers plans, requisitions, sourcing, awards and orders;
  - the outcome (approved, rejected, returned with the note): to the submitter;
  - a sealed event closed: to holders of `procurement.bids.open`, except its creator;
  - evaluation open: to the committee's scoring members, or without a committee to evaluators;
  - daily `procurement:reminders` (scheduled 06:00): supplier documents expiring within 30 days, then
    again once expired, to the supplier managers.
- **UI**: a bell with the unread count in the top bar; Notifications page (all/unread, mark all
  read, email choices); opening one marks it read and goes to its record (access checked there).
- **Local dev**: `QUEUE_CONNECTION=database`, so a `queue:work` must run for notices to appear.
- **Tests**: `NotificationsTest` (4). SQLite 62 passed / 1 skipped, PostgreSQL 63, PHPStan 0,
  TypeScript, lint and format clean. Migrated on the local dev database.

### 5.6 Procurement policy screen and profiles (D10) — done

- **Migration** `2026_12_11_700000_policy_profiles`: `procurement_policy_profiles` (name unique per
  organization, funding match, overrides JSON, in use or not), `sourcing_events.policy_profile_id`,
  `workspaces.sealed_methods`.
- **`PolicyProfiles`**: `effective()` merges the organization's rules with a profile's changes; method
  limits and sealing at creation follow the profile; `SourcingEvent::policy()` reads it until the
  snapshot fixes it at issue (the snapshot records the profile's name). A draft may change or drop its
  profile (limits re-checked).
- **UI**: Oversight › Policy, readable by everyone with `procurement.view`. It shows the
  organization's rules and each profile's rules, marking what differs. Holders of
  `procurement.settings.manage` add and change profiles. The event details form has a profile picker,
  the event summary names its profile, and the sealed box is locked when the policy requires sealing.
  Settings gained "Sealed besides requests for proposal and tenders".
- Fixed in passing: a misplaced docblock in `Sourcing` (from the categories slice).
- **Tests**: `PolicyProfilesTest` (5, including isolation). SQLite 67 passed / 1 skipped, PostgreSQL
  68, PHPStan 0, TypeScript, lint and format clean. Migrated on the local dev database.

### 5.7 Document packages — done

- **`Packages`** builds the procurement file of a sourcing event as a ZIP, on each download (nothing
  is stored).
  - `summary.html`, a printable summary, covers: the requisition and its lines; the policy followed
    (profile, rules, dates, who opened sealed bids); every approval; invitations; offers (late,
    compliance, technical %, points, rank); criteria and every evaluator's scores, with conflicted
    scores marked "not counted"; the committee and declarations; the award and its deviation; orders,
    receipts and invoices; attachments; the audit trail.
  - Every file attached to the requisition, the event, its offers, award, orders, receipts and
    invoices goes under `attachments/<record>/`, with names made safe and unique.
  - Sealed prices are left out, and the summary says so, until the bids are opened (D4).
  - Each download is recorded as `sourcing.package_downloaded`, with the file count and whether
    prices were in.
- **Access**: `GET sourcing/{event}/package` for holders of `procurement.sourcing.manage` or
  `procurement.audit.view` (throttled); the event page shows "Procurement file" once issued.
- **Tests**: `PackagesTest` (2).

### 5.8 Sourcing and compliance reports — done

- **`SourcingReports`**, for events created in the report period, counts only, no bid prices:
  - by method: events, awarded, cancelled, eligible offers per award, awards made with fewer offers
    than the event's expected minimum, and awards setting the expected choice aside;
  - late offers and those accepted by exception;
  - conflicts declared, and in how many events;
  - average days open for offers, and from closing to the approved award;
  - active suppliers' required documents now: complete, expired, missing or rejected, waiting for
    verification;
  - events per policy profile.
- **Reports page**: a "Sourcing and compliance" panel and a "Sourcing events (CSV)" export
  (`reports/sourcing.csv`, `procurement.reports.view`) with method, policy, offers, expected,
  committee, conflicts, awardee, deviation and dates. No prices.
- **Tests**: `SourcingReportsTest` (1).

### 5.9 Phase 2 closed (2026-12-04)

- SQLite 70 passed / 1 skipped, PostgreSQL 71 passed.
- PHPStan 0, Pint clean, TypeScript, lint and format clean, production build passes.
- Migrations `…100000` to `…700000` applied on the local dev database.
- All local and uncommitted. Not deployed: Central product `procurement` is still `planned`.
- Not built (decide with the owner if needed): numbering formats per organization.
- **Next: Phase 3 is a checkpoint (D9).** A supplier-company identity on Central, separate from
  staff membership, needs its own ADR and a Central change before any portal code.
