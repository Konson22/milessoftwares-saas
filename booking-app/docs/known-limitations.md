# Known limitations

- **No browser end-to-end tests.** Pages are covered by HTTP feature tests (every page renders
  per role) and a manual checklist; there is no Playwright/Dusk suite.
- **Rooms are booked within one day** (hours mode "within opening hours, same day"); an event
  over several days needs one booking per day or a daily series. Vehicles and equipment can be
  out for several days.
- **No drag-to-move in the calendar.** Changing a booking goes through the Modify form, which
  re-checks every rule.
- **No check-out or return record.** A loan ends when its time ends; nothing records who
  collected an item, or its condition. Units of a stock are counted, not told apart.
- **Calendars are one way.** Invites and subscription links show bookings in Google, Outlook and
  Apple calendars; changes there never reach Booking. Subscriptions refresh on the calendar app's
  own schedule, and cancelling your own booking sends no withdrawal. No Teams/Zoom links.
- **Not built yet** (later phases of ADR-0042): services and appointments, events with seats, a
  public booking page and payments.
- **Completion is assumed** when an approved meeting ends (if auto-complete is on); attendance
  is not recorded.
- **No LDAP**, **no mobile app**. Sign-in, workspaces and subscriptions are
  Central's (the brief excluded them; ADR-0038 revision added them).
- **E-mail needs a queue worker and SMTP settings**; without a worker e-mails wait in the
  queue. In-app notifications work without either.
- **PostgreSQL only** (exclusion constraints and triggers).
- **Translations**: English only.
- **Accessibility**: semantic markup, labels and keyboard use were built in; no formal WCAG
  audit has been done.
