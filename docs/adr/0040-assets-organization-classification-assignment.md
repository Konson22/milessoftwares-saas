# ADR-0040 — Assets Management: organization, classification and assignment refinement

- **Status:** Accepted 2026-12-03. Owner direction: "branches, offices and staff should not be on
  Central, only the owner"; then "continue with current structure" = **identity stays on Central**
  (accounts, sign-in, the owner, subscription; nothing organizational), **organization moves into
  the Asset app**. Other apps unchanged for now.
- **Brief:** `docs/briefs/asset-tracer-organization-refinement.md` (30 sections).
- **Builds on:** ADR-0039 (Asset Tracer phases A–D) and ADR-0031..0037.

## 1. Assessment — what exists and is reused

| Brief area | Today | Reused | Gap |
| --- | --- | --- | --- |
| Organization / main account (§3–4) | Central organization = workspace | workspace, owner | main branch designation |
| Branches (§5) | **Central** branches, read through `Departments::branchNames()` | the service as single entry point | local table, profile, one main branch |
| Departments (§6) | **Central** departments (`Departments::all()`, written by `DepartmentController` via Central API); 33 files read them | the service | local table, cross-branch |
| Offices, stores (§7, §14) | `log_locations` tree (name, parent, active) | the tree = one place model | kind, branch, codes, office type, building/floor/room, responsible person, status |
| Staff (§8) | `log_people` (employee id, department, position, supervisor, status, account link) | all of it | branch, office, job title text, photo, start/end dates, wider statuses, profile |
| Branch access (§23) | Central role scopes (`Member::reach`) | permissions from Central roles | where a member reaches: set in the app |
| Categories / subcategories (§9–10) | categories + free-text types + type templates with typed specs (ADR-0039 C1) | categories, spec engine, templates | subcategory records, inherited fields, multiline/multi-select types, defaults, order |
| Register (§11) | one register; branch derived from department | everything | accountable branch column, asset tag |
| Assignment types (§12–13) | custody to member/person/department/location + allocation type | the one custody engine (`makeCustodian`), limits, handovers | office target with accountable custodian, unallocated in a store, assignment type shown |
| Movements, transfers (§16–17) | ADR-0039 B1/B2 | all | assignment type and office before/after in movements |
| Dashboards, reports, verification (§20–22) | ADR-0039 C/D | all | branch/office/subcategory breakdowns, office and staff statements, store inventory |

## 2. Decisions

1. **Identity on Central, organization in the app.** Users still sign in through Central (owner,
   invited members); branches, departments, offices, stores, staff and branch/office access are the
   Asset app's own data. Staff who need a login are invited from the app.
2. **Local tables keep Central's ids.** `log_branches` and `log_departments` are filled once from
   Central's (same ids), so every record, logbook and role scope that points at them keeps
   working; from then on they are edited only in the app. `Departments` reads the local tables
   (Central only when the local ones are still empty).
3. **Exactly one main branch per organization** (pgsql partial unique index); created
   automatically as "Main branch" when an organization has none.
4. **One place model.** Offices, stores, buildings and rooms are `log_locations` rows with a
   `kind`; offices and stores belong to a branch. No second location table.
5. **Where a member reaches** = rows in `log_member_scopes` (whole organization, branches, or
   offices), set in the app. Without rows the member keeps the reach of their Central roles
   (transition; today almost everyone is workspace-wide). Assets are scoped by their **accountable
   branch** (`log_resources.branch_id`), with the department rule kept for assets not yet backfilled.
6. **Staff moving branch or office never moves their assets** (brief §8): only movements do.
7. Classification, assignment types and the rest follow in phases O2–O6 (below), each tested.

## 3. Phases

- **O1 Organizational foundation** — local branches (one main), departments, offices and stores
  (typed locations), staff fields, member scopes, asset accountable branch, import + backfill
  command, Organization pages (branches with profile tabs, departments, offices, stores, staff).
- **O2 Classification** — subcategory records (from today's types), inherited spec fields, new
  field types, registration form sections with dependent dropdowns, asset profile tabs.
- **O3 Assignment** — office / staff / unallocated assignment types on the one custody engine,
  office accountable custodian (not counted against personal limits), store custody.
- **O4 Movements** — assignment type and office in movements; store/office/staff paths; transfers
  between stores, offices and staff across branches.
- **O5 Dashboards, profiles, reports, verification** — main and branch dashboards, office and
  staff statements, store inventory, subcategory/office breakdowns, verification by office/store/
  staff/subcategory with expected vs actual assignment.
- **O6 Quality** — reconciliation tests, authorization tests, regression, documentation, RTM.

## 4. O1 as built (2026-12-03, local, uncommitted)

- **Migration** `2026_12_08_100000_organization_foundation` (additive; up/down/up on pgsql):
  `log_branches` (name, code, main flag — pgsql partial unique index = one main per organization —,
  manager, country, region, city, address, phone, email, opening date, description, status),
  `log_departments` (name, code, optional home branch, parent, description, status),
  `log_locations` + kind (site/building/office/store/room/other), branch, department, code, office
  type, building, floor, room, responsible person, description; `log_people` + branch, office, job
  title, photo path, start/end dates, statuses active/inactive/on leave/suspended/resigned/
  terminated/retired (+ legacy left); `log_member_scopes`; `log_resources` + `branch_id`, `asset_tag`.
- **`Organization`**: `ensure()` copies Central branches and departments **with their ids** (forceFill:
  ids are guarded from mass assignment — the test caught a first version that silently made new
  ids), creates "Main branch" when none, backfills assets and staff without a branch (department's
  home branch, else main); `saveBranch`, `makeMain` (swap in one transaction; the main branch stays
  active), `saveDepartment`, `savePlace` (office/store within reach), `setScopes`.
- **`MemberScopes`**: the app's rows decide (organization / branches / offices with places in them);
  without rows, Central roles decide as before. `Assets::visible` uses branch + office rules when the
  app has rows for the member, else exactly the previous department rule.
- **`Departments`** reads the app's tables once they exist (Central until the first import);
  `DepartmentController` no longer writes to Central.
- **Staff**: `Person::INACTIVE` (no new allocations; not offered as custodian) used everywhere the
  old `left/suspended` list was; `Person::GONE` for leavers. Staff edits that change branch or office
  record `person.moved`; assets never move with them.
- **Assets**: registration takes `branch_id` (must be reachable) and `asset_tag`; a new asset without a
  branch takes its department's home branch, else the main branch.
- **Web**: Organization group — Branches (list, create), branch profile with the brief's 12 tabs,
  Departments (existing page, now local), Offices and Stores (one page by kind), Staff (filters by
  branch/office/status, add/edit; held-asset counts), Users (existing people/invitations page),
  Member access (organization / branches / offices).
- **Catalog 1.14.0**: `logbook.organization.manage` (Manager, Administrator, ICT administrator) and
  role templates Central asset manager, Branch administrator (both not delegable), Office manager.
  Imported locally.
- **Tests**: `OrganizationFoundationTest` (3). Fixture fix: `EntryContextsTest` used rental party kind
  `supplier` (allowed: customer/provider/both) — only pgsql's CHECK caught it. Full SQLite suite 511
  passed / 2 skipped; full pgsql suite green after the fixture fix; PHPStan 76; tsc clean.

## 5. O2 as built (2026-12-03, local, uncommitted)

- **Migration** `2026_12_08_200000_asset_subcategories` (additive): categories + `code`, `icon`,
  `fields`; `log_resource_subcategories` (category, name, code, description, fields, maintenance
  interval, active, sort; unique per category by name); `log_resources` + `subcategory_id`,
  `spec_fields` (the definitions the asset was registered or reclassified with);
  `log_allocation_rules` + `subcategory_id`. Backfill: every category type and every type an asset
  uses becomes a subcategory, and assets are linked.
- **`Classification`**: `subcategoryFor` (find by name, case-insensitive, or make it), `fields`
  (category fields, then subcategory fields; same name: the subcategory wins), `saveCategoryFields`,
  `saveSubcategory` (rename carries to assets' type and the category's type list), `remove` (refused
  while assets use it: deactivate instead), `applyPreset` (the brief's ICT set, idempotent; fills
  fields of existing empty subcategories). A category's `types` stay in step with its subcategories
  (model event both ways), so logbooks that read types keep working.
- **Spec engine** (`AssetTemplates`, one engine for templates too): field types text, multiline
  text, number, whole number, decimal, date, dropdown, multiple selection, yes/no, web address;
  required, default, unit, min/max, choices; order = list order.
- **Registration**: subcategory must belong to the category; a typed type resolves to its
  subcategory; reclassifying snapshots the effective fields into `spec_fields`, otherwise the asset
  is validated against the definitions it already has. Form: subcategory select (loads its fields
  with defaults, keeps typed values), asset tag, accountable branch with locations filtered by it.
- **Allocation rules**: optional subcategory; a subcategory rule outranks a category rule and counts
  only assets of that subcategory. A branch rule now matches the staff member's own branch first,
  then their department's home branch.
- **Web**: "Categories and subcategories" page (replaces "Categories & types" in the nav; templates
  stay as registration presets): category fields/code/icon, subcategory add/change/deactivate/remove,
  ICT preset. Asset page shows branch, category › subcategory and tag.
- **Tests**: `ClassificationTest` (4). `AssetFoundationTest` fixture now removes subcategories before
  the categories it deletes (categories are never deleted by the app; the key stays restrictive).

## 6. O3 as built (2026-12-03, local, uncommitted)

- **Migration** `2026_12_09_100000_assignment_types`: custody rows get `assignment_type` (staff,
  office, store, location, department; pgsql CHECK; backfilled from the target and the place's kind)
  and `accountable_person_id`; handovers get `accountable_person_id`. A unique partial index keeps
  **one open custody per asset** in the database (both drivers), beside the engine's row lock.
- **One engine** (`Assignments::makeCustodian`), the type following the target: a member or person
  = staff; an office or room = office; a store = in store (unallocated); a site, building or other
  place = location; a department = department. No custodian at all = unallocated.
- **Office custody** names an accountable staff member (default: the office's responsible person;
  required). Allocation limits count only custody a person holds themself, so it is never their
  personal allocation. The office's issue handover waits for that person's acknowledgement (in the
  app if they sign in, or a signed paper form an officer records); it shows on their handovers page
  and on the printed form. Stores, departments and other places need no acknowledgement.
- **No conflicting assignments**: while a person holds an asset, nothing else takes it until a
  return is received (previously only issues to people were checked; an issue to a place silently
  ended a person's custody, bypassing A2). Lost, damaged, under repair, in transit and the like are
  not issued to staff or offices; a store takes an asset in any state.
- **Branches**: an office, store or staff member of another branch is reached only by a transfer. A
  transfer to an office with no responsible person is refused at request time. On receipt, the
  asset's accountable branch becomes the destination's (audited `resource.branch_changed`).
- **Web**: issue form "Assign to" staff (with or without a login), office (accountable custodian),
  store (optional storekeeper), department or other place; places of another branch are marked
  "transfer". Asset page shows the assignment type and accountable custodian; the asset list shows
  each asset's assignment and filters by staff / office / unallocated (incl. in store) / department /
  place.
- **Tests**: `AssignmentTypesTest` (3). `AssetFoundationTest` custody-history test now starts at a
  place and checks that a person's custody must be returned first.

## 7. O4 as built (2026-12-03, local, uncommitted)

- **Migration** `2026_12_09_200000_movement_assignment_detail`: movements get, on both sides, the
  accountable branch, assignment type (staff, office, store, location, department, unallocated,
  outside), office and custodian (the staff member; an office's accountable custodian), plus the
  condition, who received it, and a `path` (`store_to_office`, `staff_to_store`…) indexed with the
  branches for search. Existing rows are backfilled once with the append-only trigger paused for
  that statement only (pgsql).
- **`Movements::record`** derives all of it from the custody rows its callers already pass, so every
  path the brief lists (store/office/staff in any direction, branch to branch, repair out and back,
  retirement, disposal) is described without changing the callers. Transfer receipts and return
  receipts also pass the branch before, the condition and the receiver. Corrections copy the detail.
- **Register bypass closed**: the accountable branch is not edited on the register while staff, an
  office or a department holds the asset, or a transfer is open ("transfer it"). An unallocated
  asset's branch may be corrected, and that is recorded as a relocation movement with both branches.
  Location edits were already movements. Physical relocation and custody change stay separate kinds.
- **Movement history page**: filters by from/to assignment and by branch (either side); each side shows
  its assignment, accountable custodian and branch (when it changed); receiver and condition shown;
  CSV export gains branch, assignment, accountable, condition and receiver columns.
- **Tests**: `MovementPathsTest` (2); `AssignmentTypesTest` checks the transfer receipt movement.

## 8. O5 as built (2026-12-03, local, uncommitted)

- **Dashboard** (`OrgDashboard`, Organization › Dashboard): the main account view, or one branch's
  (`?branch=`; a member who reaches one branch only gets that one; an unknown or unreachable branch is
  404). One pass over the assets in reach: organization figures (branches, offices, departments,
  staff, assets in use), **assignment** (offices, staff, unallocated, of which in stores, departments
  and other places) and **status** (in transit, under repair, damaged, missing, retired, disposed)
  shown as separate rows: an assigned asset may also be under repair, and each asset counts once in
  each. Work waiting: pending requests, my approvals, outstanding returns, active policy exceptions,
  warranties ending in 60 days, maintenance due in 30 days. Breakdowns by branch, office, department,
  category, subcategory, assignment, status, condition and ownership. Figures and breakdown rows
  open the asset register filtered (`?assignment=`, `?assetStatus=`, `?branch=`, `?office=`,
  `?category=`); the register gained branch and office filters and reads them from the address.
- **Reports** (`OrgReports`, merged into the reporting centre with its print/CSV/xlsx/PDF):
  branch, office, department and staff summaries; assets by subcategory; asset value by currency
  (per currency only, never added across currencies); assets assigned to offices / to staff; staff
  and office asset statements (the office statement keeps "assigned to the office" apart from "staff
  asset kept here"); unallocated assets; store inventory; custodian accountability; office-to-office,
  staff-to-staff and inter-branch movements. New filters: branch (any report) and subject (office,
  store or staff member, for the reports that take one); export headers name them.
- **Verification**: scope by branch and subcategory too (a subcategory must belong to the chosen
  category); an office or store scope also counts what is assigned to it. Each item snapshots the
  expected branch, assignment and accountable custodian; checking records the branch it was found
  in (flagged when it differs) and an optional photo (served only to who sees the count). Still no
  official record changes until a discrepancy is resolved.
- **Migration** `2026_12_09_300000_verification_scopes`. `Person::office()` relation added.
- **Tests**: `OrgDashboardReportsTest` (3).

## 9. O6 quality, navigation and traceability (2026-12-03, local, uncommitted)

**Navigation (brief §24)**, reordered without new or duplicated pages: Overview › Organization
(dashboard, branches, departments, offices, stores, staff, users, member access) › the logbook
groups (Recordkeeping, Configuration, Monitoring and control) › **Assets** (asset dashboard,
register, vehicles, categories and subcategories, labels, scan) › **Operations** (requests,
approvals, issue and return, transfers, movement history, check-outs, availability, booking rules,
rentals, trips, GPS routes) › **Physical verification** (counts; discrepancies and missing assets
are the count's findings and the centre's verification reports) › Governance (approval rules,
allocation rules, asset policies, policy exceptions) › Maintenance › Reports. Items stay hidden by
permission, empty groups with them. Not added: Suppliers, Import/Export, Backup/Recovery, System
settings — ADR-0039 phases E/F, not built; Users/roles stay on Central (owner decision).

**Acceptance criteria (brief §27) → tests**

| Criterion | Test |
| --- | --- |
| Main account creates and manages branches; exactly one main branch | OrganizationFoundationTest › copies Central branches… keeps exactly one main branch (+ pgsql partial unique index) |
| A branch holds several offices and stores | OrganizationFoundationTest › keeps offices and stores in branches… |
| Staff assigned to branches, departments and offices | OrganizationFoundationTest › …staff apart from logins |
| Categories hold several subcategories | ClassificationTest › makes the category types subcategories… |
| Subcategories have configurable specifications | ClassificationTest › inherits category fields, adds and overrides… |
| Assets assigned directly to offices / to staff | AssignmentTypesTest › assigns to an office…; MovementPathsTest › store, office and staff paths |
| Office assets have accountable custodians | AssignmentTypesTest › assigns to an office with an accountable custodian… |
| Office custody not counted in personal limits | AssignmentTypesTest › …is not charged with it |
| Unallocated assets held in stores | AssignmentTypesTest › refuses conflicting assignments… (store custody); OrgDashboardReportsTest (store inventory) |
| No conflicting active assignments | AssignmentTypesTest › refuses conflicting assignments… |
| Simultaneous allocation cannot double-assign | Engine: asset row lock + holder advisory lock in one transaction (ADR-0039 A); database: one-open-custody unique index, asserted in AssignmentTypesTest. True parallel requests are not exercised in-process. |
| Allocation limits effective across branches | AllocationPolicyTest › blocks a second laptop issued from another branch |
| Staff relocation does not relocate assets | OrganizationFoundationTest › …moving staff moves no asset |
| Movements keep complete history | MovementPathsTest; BranchMovementTransferTest › records every movement permanently |
| Inter-branch transfers need destination receipt | AssignmentTypesTest › reaches another branch only by a transfer…; BranchMovementTransferTest › dispatches… receives… |
| Unauthorized branch access blocked | BranchMovementTransferTest › isolates branches…; OrganizationFoundationTest › limits members…; OrgDashboardReportsTest (unknown branch 404) |
| Verification finds assignment and location discrepancies | OrgDashboardReportsTest › verifies by branch and subcategory…; AccountabilityTest (verification) |
| Dashboard and report totals reconcile with the register | OrgDashboardReportsTest › reconciles…, reports branches… |
| Historical records stay accessible | AssetFoundationTest › keeps one custodian at a time and the custody history; staff/office statements include past custody |
| Existing WHO acceptance tests still pass | Full suite: SQLite 523 passed / 2 skipped; pgsql 525 passed (`--processes=4`) |

**Behaviour changes to note for users**: a person's custody must be returned before the asset is
assigned anywhere else; an office assignment needs an accountable custodian; another branch is
reached only by a transfer; the accountable branch of a held asset is not editable on the register.
