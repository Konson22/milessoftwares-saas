# ADR-0042: Miles Booking as a general booking platform

- **Status:** Accepted (2026-12-08); the user asked for the recommended option on every open
  decision (§5). Supersedes ADR-0038's scope (a meeting hall system); ADR-0038's engineering
  decisions 2–9 carry over unless changed here.
- **App:** `booking-app` (port 9800), `{workspace}.milessoftwares.com/booking`. Catalog
  `booking-app/platform/catalog.json` (next major version).
- **Origin:** user direction 2026-12-08: "this is not for meeting halls, this should allow users
  to create assets, events, etc. for booking". Answers the same day:
  - bookable: **spaces, assets/equipment, events with seats, services/appointments**;
  - assets: **Booking's own list** (independent of Miles Assets; a link can come later);
  - who books: **workspace members + a public booking page + payment**;
  - approach: **a new design**, not a rename of the hall app.

## 1. What exists and what changes

The current app (ADR-0038) is built around one bookable thing, the hall: `halls`, `hall_id` on
every booking, hall managers, capacity as seats, equipment as hall add-ons. It is on production
but **no workspace is entitled and no plan exists**, so there is no customer data to migrate.

Kept (moved into the new model, not rewritten): the overlap guarantee in PostgreSQL, the
lock-then-recheck write path, half-open intervals and buffers, UTC storage with the workspace
time zone, all-or-nothing recurring series, notifications after commit, the append-only audit
trail, the visibility levels, settings per workspace, reports and exports, and the 2026-12-08
review fixes (expiry, per-workspace references, buffer re-application, displaced notices,
literal search).

Replaced: the hall-only schema and screens, the hall-specific permissions and roles, the demo
data.

## 2. Concepts

| Concept | Meaning | Examples |
|---|---|---|
| **Resource** | Something with a calendar that a booking occupies for a time. Kind `space`, `asset` or `provider` (a person whose time is booked). | Conference room, Land Cruiser, 6 projectors, Dr Akol |
| **Resource type** | Workspace-defined category with a kind and defaults (hours, rules, price). | "Meeting room", "Vehicle", "Camera kit", "Consultant" |
| **Capacity mode** | `exclusive`: one booking at a time. `pooled`: N identical units; overlapping bookings allowed while the units last. | a room is exclusive; "Projector × 6" is pooled |
| **Service** | Something offered for a fixed duration on one or more providers (and optionally a space). The customer picks a service and a free slot. | 30-min consultation, vehicle inspection |
| **Event** | Something scheduled that many people register for. Has **sessions** (dated occurrences), each with a capacity, and **ticket types** (name, price, quantity). It may occupy a space for each session. | Training course, conference, workshop |
| **Booking** | One request or order by one customer. Holds **lines**: a resource reservation (resource, quantity, start, end), an appointment (service, provider, slot) or a registration (session, ticket type, quantity, attendees). One booking is approved, paid and cancelled as a unit; lines can be cancelled one by one. | "Room A 09–12 + 2 projectors"; "3 seats, Day 1" |
| **Customer** | Who the booking is for: a workspace member, or an external person (name, e-mail, phone) who books on the public page without an account. | |

## 3. Decisions

1. **One resource model for spaces, assets and providers.** A resource has a kind, a capacity
   mode and quantity, opening hours (weekly schedule plus exceptions), blocks (maintenance,
   leave, closure), managers, an approval policy, booking rules (duration, notice, advance,
   buffer, slot step) that default from its type, attributes (seats, location, plate number…),
   photos, and prices.
2. **Overlap protection per capacity mode.**
   - `exclusive`: the PostgreSQL exclusion constraint, now on
     `(resource_id, tstzrange(starts_at, blocked_until))` over `reservation_slots` in holding
     statuses, plus the block triggers (as ADR-0038 decision 3).
   - `pooled`: no constraint can sum quantities, so the write path locks the resource row and
     checks `sum(quantity)` of overlapping holding slots ≤ resource quantity, inside the same
     transaction. A test proves two concurrent writers cannot oversell.
   - event sessions: the session row is locked and seats sold + held ≤ capacity (per ticket type
     and overall).
3. **What holds capacity.** Confirmed bookings hold. A booking waiting for **approval** does not
   hold (ADR-0038 decision 4, unchanged). A booking in **checkout** (waiting for online payment)
   holds for a short time (default 15 minutes, a setting), then expires and releases it; this
   stops two customers paying for the same slot.
4. **Services book providers.** An appointment is a reservation slot on the provider (and on the
   service's space if it needs one), so a provider's appointments and other bookings of that
   provider can never overlap. Slot finding uses the provider's hours, blocks and existing
   slots; the step and the duration come from the service.
5. **Events are their own flow.** Creating an event session that uses a space reserves the space
   like any booking (through the same write path, so it can conflict). Registrations take seats,
   never time slots. Optional: approval of registrations, a waitlist (promoted automatically
   when a seat is freed, with a time limit to confirm or pay), attendee names per seat, and a
   check-in list.
6. **Public booking page.** Each workspace can publish a booking page at
   `{workspace}.milessoftwares.com/booking/book` showing the resources, services and events it
   marks as public. These routes use `platform.tenant` only (the platform client already
   supports a tenant without a signed-in member). Guests book with name, e-mail and phone,
   confirm by e-mail, and manage their booking through a signed link (view, cancel within the
   rules, pay). Abuse controls: rate limits per IP and e-mail, e-mail confirmation before a
   request reaches approvers, honeypot field; no captcha service unless needed.
7. **Prices and currencies.** Prices on resources (per booking, hour, half-day, day; per unit for
   pooled), services and ticket types. Every amount carries its currency (house rule: pick the
   currency on every amount). A booking is quoted line by line; optional deposit; cancellation
   policy per resource type or event (free until X hours before, then a fee or no refund).
   Taxes and discount codes are out of the first version unless decided otherwise (D6).
8. **Payments in two steps.** First **offline**: invoice and receipt documents, staff record
   payments (cash, bank transfer, mobile money) against a booking, balance and refunds tracked.
   Then **online**: one provider integration behind a `PaymentGateway` interface, with signed
   webhooks, idempotent payment records, checkout holds (decision 3) and refunds. Central today
   has no online payment integration (its invoices are paid outside the platform), so the
   provider is a new decision (D1).
9. **Booking statuses.** `draft` (public checkout started), `held` (awaiting online payment),
   `pending` (awaiting approval), `confirmed`, `rejected`, `cancelled`, `expired` (hold or
   approval ran out), `completed`, `no_show`. Payment status is separate:
   `unpaid | partly_paid | paid | refunded | partly_refunded`.
10. **Members and roles from Central** (as ADR-0038 revision). New catalog roles: Booking
    administrator, Resource manager (runs assigned resources and approvals), Event organizer,
    Front desk (books for customers, records payments, checks in), Staff (books for
    themselves), and the public (no role, public page only).
11. **Schema replaced, not migrated.** New migrations create the new tables; the hall tables are
    dropped. Safe because no workspace on production has Booking data; the local demo is
    reseeded. Production deployment of the first phase drops the empty `booking` schema
    (confirmed with the user before running).

## 4. Phases

| Phase | Content |
|---|---|
| **B1 Resources and member bookings** | resource types, resources (space/asset, exclusive/pooled), hours, blocks, managers; bookings with several lines; approvals; conflicts and alternatives; recurrence; calendar by resource and type; My bookings; notifications; audit; basic reports. Replaces the hall app. |
| **B2 Services and appointments** | providers, services, slot finder, provider calendars, appointment booking for members. |
| **B3 Events** | events, sessions, ticket types, registrations, attendees, waitlist, check-in list, event reports. |
| **B4 Public booking page** | public catalog per workspace, guest booking for resources, services and events, e-mail confirmation, manage-booking link, abuse controls, branding. |
| **B5 Prices and offline payments** | rates and quotes, deposits, cancellation policies and fees, invoices/receipts (print/PDF), recorded payments and refunds, payment reports. |
| **B6 Online payments** | gateway integration (D1), checkout holds, webhooks, online refunds. |
| **B7 Reports and polish** | utilisation by resource/type, revenue, no-shows, exports; demo data; user and admin guides. |

Each phase ends green on Pest (PostgreSQL), PHPStan, Pint, tsc and build, with tests for the
concurrency rules it adds.

## 5. Decisions taken (2026-12-08, recommended options)

- **D1 Online payment provider:** payments go through a `PaymentGateway` interface; the first
  integration is **Flutterwave** (cards and mobile money in many African countries, USD
  settlement). Confirmed again before B6 starts, since coverage for South Sudanese mobile money
  must be checked then; another provider can be added behind the same interface.
- **D2 Public page address:** the workspace host, `{workspace}.milessoftwares.com/booking/book`.
- **D3 Checkout hold:** 15 minutes by default (a setting). Approval-pending bookings do not hold.
- **D4 Hall schema:** replaced by new migrations; production's empty `booking` schema is rebuilt
  when B1 deploys (the deploy itself is still confirmed with the user).
- **D5 Events:** attendee names optional by default, required per event when the organizer
  switches it on; the waitlist is part of B3.
- **D6 Taxes and discounts:** tax rates (inclusive or exclusive, per workspace, chosen per price)
  are part of B5 because invoices need them; discount codes move to B7.
- **D7 Finance link:** after B6.
