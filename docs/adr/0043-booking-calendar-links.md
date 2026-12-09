# ADR-0043: Miles Booking in people's calendars (invites and subscription links)

- **Status:** Accepted (2026-12-09). The user asked to link Booking to Google Calendar and chose
  the recommended first step: invites and subscription links; a direct Google connection later.
- **App:** `booking-app`. Builds on ADR-0042 (resources and booking lines).

## Context

People live in Google Calendar, Outlook or Apple Calendar and want their bookings there. Three
ways were weighed:

1. **Invites in e-mails** (`.ics` attachment): no setup, works with every mail client.
2. **Subscription links** (iCalendar feed): read-only, works with every calendar app; Google
   refreshes subscribed calendars only every few hours.
3. **Writing into each person's Google Calendar** through the Google Calendar API: near-instant,
   but needs each person to connect their Google account, a stored token per person, and Google's
   review of the sensitive `calendar.events` scope (usually weeks) before outside users can use it.

Two-way sync is rejected: Booking stays the single place that decides who holds a resource, so
its double-booking guarantee (ADR-0042) cannot be bypassed from a calendar app.

## Decision

Build 1 and 2 now; keep 3 as an optional later phase.

### Invites

- The e-mail copy of `approved` carries an invite (`METHOD:PUBLISH`); `modified` carries one when
  the booking is still approved, and a withdrawal (`METHOD:CANCEL`) when the change sent it back
  for approval; `cancelled` carries a withdrawal.
- Only the organizer and the creator get the invite: it is their calendar. Managers get the
  notice as before.
- The person who acted is still not notified (unchanged rule), so cancelling one's own booking
  sends no withdrawal; a subscription link removes it on the next refresh.
- One UID per booking (`booking-{id}-{organization}@booking.milessoftwares.com`) and a growing
  `SEQUENCE` (seconds since creation at the last change), so a later invite replaces an earlier
  one. Times are written in UTC; no time-zone block is needed.

### Subscription links

- Table `calendar_feeds`: owner, optional resource, token hash (SHA-256, unique, used for lookup)
  and the token itself encrypted (so the owner can copy the link again), `last_used_at`.
- Two kinds: **my bookings** (organizer or creator; pending shown as tentative with a "Pending:"
  prefix, approved and completed as confirmed) and **one resource** (approved and completed
  bookings plus active blocks; needs `calendar.view`). Window: 30 days back, 365 ahead, at most
  2,000 events.
- URL `{workspace}/booking/feeds/{48-char token}.ics`, outside the signed-in routes: only
  `platform.tenant` (the workspace from the host) and a 60-per-minute throttle. Every fetch checks
  that the owner still uses Booking here (and still has `calendar.view` for a resource feed);
  otherwise 404, as for an unknown token.
- Every event is shown as the owner may see it (BookingVisibility via `Present::booking`):
  occupancy-only bookings read "Reserved" or "Private meeting" with no reference or organizer.
- The owner can copy, renew (the old link stops at once) or remove a link; each is audited.
  Screens: profile page ("Calendar subscriptions") and each resource page ("In your calendar").

## Consequences

- Anyone holding a link sees what its owner sees, without signing in. The help text says to keep
  it private; renewing it cuts off a leaked link.
- Google's refresh delay applies to links; invites arrive with the e-mail.
- No Google account data is stored, and no Google review is needed.
- A later direct connection (option 3) can reuse `BookingCalendar` for event contents and the same
  UIDs, so subscribed and pushed copies do not drift.
