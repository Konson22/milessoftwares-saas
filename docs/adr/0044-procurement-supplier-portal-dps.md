# ADR-0044: Procurement supplier portal, e-submission, pools, frameworks and auctions

Status: **Accepted (2026-12-15). Phases 3–7 built locally, uncommitted, not deployed.**
Builds on ADR-0041 (procurement upgrade, Phases 0–2) and ADR-0023 (`procurement-app`).
The DPS RFI (a large buyer's "Dynamic Purchasing System" RFI) was the capability reference used to find the
gaps; no buyer's policy, wording or branding is built in.

## Decisions (owner, 2026-12-15)

- Scope: all of Phases 3–7 below.
- **Supplier identity: Central accounts.** A supplier's people sign in with their own Central account. No
  Central change: `/oauth/authorize` already lets any Central user through, and membership is checked in the
  product. The shared sign-in package gained a *handoff*: the product starts sign-in naming a route; after the
  callback the verified identity is handed to that route (once, within 120 s, for that workspace only)
  instead of being checked for workspace membership.
- **Sealed bids: a dedicated app key.** `PROCUREMENT_SEALING_KEY` (AES-256-GCM, Laravel `Encrypter`,
  rotation through `PROCUREMENT_SEALING_PREVIOUS_KEYS`). Without it, sealed offers are refused rather than
  stored in the clear.
- No new catalog permissions. Pools and qualification use `procurement.suppliers.manage`; clarifications,
  addenda, revised offers, frameworks and auctions use `procurement.sourcing.manage`; call-offs use
  `procurement.orders.manage`; opening still `procurement.bids.open`.

## Phase 3: supplier portal and qualification

- `supplier_contacts`: a person (Central user) acting for a supplier, `admin` or `bidder`, invited by email
  with a one-time token (hash kept, 14 days). Accepting needs the invited address, verified on Central.
- Portal under `{workspace}/procurement/supplier/*` on its own `supplier` guard. Workspace membership plays
  no part, and a portal session never grants a member session. `SupplierSession` checks that the portal is
  open, that the session is for this workspace, and the person's active contacts. Every record is fetched
  through the acting supplier (404 otherwise).
- Self-registration (setting `supplier_self_registration`): creates the supplier **inactive, qualification
  pending**, with required declarations (code of conduct, anti-fraud and corruption, no exclusion or
  sanctions, conflicts disclosed) and an optional environmental and social statement.
- Qualification: `unqualified → pending → qualified | rejected → expired`. Qualifying needs every required
  document verified and in date, and a decider who is not a contact of the supplier. It lasts
  `qualification_months` (12 by default); reminders go out at 30 and 7 days, and it expires daily
  (`procurement:reminders`). Setting `require_qualification` limits competition to qualified suppliers.
- What portal users do: update contact details (identity fields stay with the organization), upload
  documents (verified by staff), ask for review, invite or remove colleagues (admins), acknowledge purchase
  orders.

## Phase 4: e-submission

- Portal offers go through the same `Sourcing::recordQuotation` as staff entries (`submitted_via`).
  The portal closes at the deadline (server time). Late exceptions are only ever recorded by staff.
- **Encryption at rest:** on a sealed event, prices are encrypted into `quotations.sealed_payload`, and the
  money columns and line prices are zeroed. `openBids` decrypts them; the rules on who opens, and when, are
  unchanged (ADR-0041 D4).
- Every replaced version is kept (`quotation_revisions`, encrypted while sealed). Withdrawal is allowed until
  the deadline, with a reason.
- Clarifications: questions from suppliers (until `questions_due_at`) or from staff. Answers are shared with
  every invited supplier, without naming the asker, unless deliberately private. Numbered addenda may move
  the deadline. Everyone invited is told.
- Publication: `visibility` invited | open. An open event takes offers from any supplier that may compete
  (not for single source).
- Revised offers (BAFO): after closing and opening, the chosen bidders get a new round with a new deadline
  and a reason. Only they may submit; for sealed events the prices are re-sealed until opened again.
- Suppliers are told about invitations, answers, addenda, revision rounds, award outcome and orders. Emails
  never carry prices.

## Phase 5: dynamic supplier pools

- `supplier_pools` / `supplier_pool_members` (applied, admitted, rejected, suspended, withdrawn). Pools are
  open for applications throughout their life. Admission needs the pool's required documents verified and
  in date, and qualification if required. A rejection or suspension needs a reason, which the supplier sees.
- An event drawn on a pool (`sourcing_events.pool_id`, chosen while draft) invites every admitted member at
  issue and refuses anyone else.
- Off until `dps_enabled`, the organization's approval to use pools.

## Phase 6: frameworks and demand aggregation

- `framework_agreements` (LTA-yyyy-nnnn) with `framework_items`: product, accessory, consumable,
  installation, training and service lines; configuration attributes; parent item (an accessory of a
  product); recommended package. Drafted by hand or from an approved award. Activated by someone other than
  who prepared it. Expire daily after `ends_on`.
- Call-offs: `Orders::callOff`, from an approved requisition at the agreement's prices (also when the order
  is edited or amended), within its dates and ceiling (agreement row locked). Method `framework`.
- Aggregation: further approved requisitions joined to a draft event (`sourcing_event_requisitions`). Their
  lines become items. Method limits and approval amount use the **combined** demand, so splitting buys
  nothing. Joined requisitions count as in use, and close with the lead requisition.
- Demand signals: the same item (description and unit) on more than one approved requisition not yet bought.

## Phase 7: reverse auctions and safeguards

- After evaluation, among suppliers whose offers are **compliant**: a timed round of total-price bids. Each
  bid is at least `auction_decrement_bp` under the supplier's own last price. A bid in the last
  `auction_extension_minutes` moves the end. Bidders see their rank, and the best price only if chosen.
  Bids are append-only (pgsql trigger).
- When it ends (on first read, on recommend, or in the daily job), each final bid becomes a discount on the
  offer. The offer before is kept as a revision. Recommending waits for the end.
- Never for sealed prices not yet opened, nor for **sensitive** categories (`procurement_categories.sensitive`,
  inherited from the parent). A sensitive category also cannot be evaluated by `lowest_compliant`.
- Reports: supplier participation (invited, offered, through the portal, awarded).

## Out of scope / risks

- Not built: a public API, a test environment, translation (i18n), AI and service-level commitments.
- Event attachments are not shown in the portal. Internal and public files are not yet distinguished, so
  the solicitation must be written in the event and its addenda.
- The auction board polls every 10 s. There is no live push.
- Not tried in a browser or end to end against Central; covered by feature tests only.
- Production must set `PROCUREMENT_SEALING_KEY` before the portal is opened on a workspace that seals
  events.
