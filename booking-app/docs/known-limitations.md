# Known limitations

- **No browser end-to-end tests.** Pages are covered by HTTP feature tests (every page renders
  per role) and a manual checklist; there is no Playwright/Dusk suite.
- **Bookings stay within one day.** A meeting must start and end on the same day inside the
  hall's opening hours; multi-day events need one booking per day (or a daily series).
- **No drag-to-move in the calendar.** Changing a booking goes through the Modify form, which
  re-checks every rule.
- **Equipment is per hall**, not a shared pool moved between halls; there is no equipment
  inventory or check-out.
- **No external calendar sync** (Outlook/Google/iCal) and no Teams/Zoom links.
- **Completion is assumed** when an approved meeting ends (if auto-complete is on); attendance
  is not recorded.
- **No LDAP**, **no payments**, **no mobile app**. Sign-in, workspaces and subscriptions are
  Central's (the brief excluded them; ADR-0038 revision added them).
- **E-mail needs a queue worker and SMTP settings**; without a worker e-mails wait in the
  queue. In-app notifications work without either.
- **PostgreSQL only** (exclusion constraints and triggers).
- **Translations**: English only.
- **Accessibility**: semantic markup, labels and keyboard use were built in; no formal WCAG
  audit has been done.
