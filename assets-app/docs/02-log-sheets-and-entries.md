# 2. Log sheets and entries

## Logbooks

A logbook groups the log sheets for one area of work.

- A manager creates a logbook with a name, description, icon, **department** (or the whole
  workspace) and an optional **category** (vehicle operations, cold storage, security…), and
  edits it later. Categories are for filtering and are the workspace's own list.
- A logbook is **open** (every member with the right Logbook role, in its department, reaches it)
  or **restricted** (only the people listed on it). See [Access and trust](05-access-and-trust.md).
- A logbook can be **archived** when it is no longer used and **restored** later. Archived
  logbooks take no new entries; their records stay readable.
- The logbook page lists its log sheets and, for managers, who has access.

### Packages

**Logbooks → Install a package** sets up a working logbook in one step: the logbook with its
category, its log sheets copied from the starters, a default schedule for each scheduled sheet,
and assignments. Eight packages:

| Package              | Log sheets                              | Default schedule                              |
| -------------------- | --------------------------------------- | --------------------------------------------- |
| Vehicle operations   | Trips, inspection, servicing, incidents | Inspection every Monday                       |
| Generator operations | Runs, inspection, servicing             | Inspection every Monday                       |
| Cold storage         | Temperatures, repairs                   | Temperatures at 08:30 and 16:30, one per unit |
| Security operations  | Patrols, visitor log, incidents         | Patrol every 4 hours                          |
| Rental and hire      | Condition check, incidents              | —                                             |
| ICT operations       | IT maintenance, inspection              | Inspection monthly on the 1st                 |
| Facility management  | Pumps, inspection, repairs, incidents   | Inspection Monday and Thursday                |
| General operations   | Daily activity, incidents               | —                                             |

Sheets about an asset are assigned to the asset's custodians (or operators, for trips, runs and
pumps). With a department chosen, every sheet is also assigned to it. A code already used in the
workspace moves to the next free one (`INS`, `INS2`). The sheets can instead be left as drafts to
review first. Normal ranges and thresholds are left for the organization to set. Everything
installed is ordinary configuration afterwards: change, add or archive any part.

## Building log sheets

A log sheet has a name, a short **code** (for example `GEN`) used in its reference numbers, an
optional category, and a setting for whether its entries **need review**. Codes used by other
records (`TASK`, `EXC`, `INV`, `MR`, `TR`, `DSP`, `VC`, `RNT`, `REQ`, `CKO`) are reserved.

The form builder shows the fields on one side and a **live preview** on the other.

- Changes are kept as a **draft** until they are published. The draft can be saved and
  discarded.
- **Publishing** makes a new version. Entries already written stay on the version they were
  written on. Publishing checks the whole form: rules that point at later or unknown fields,
  calculations that loop, mismatched units.
- A log sheet can be **duplicated** (to start a similar one), **archived** and **restored**.
- Confirmations (publish, discard, remove) open in a dialog inside the page.

### How it is recorded

| Mode        | Use                                                                                                    |
| ----------- | ------------------------------------------------------------------------------------------------------ |
| On demand   | Written whenever there is something to log                                                             |
| Scheduled   | Expected at set times (see [Operations](03-operations.md))                                             |
| Event-based | A session with a start and an end: a trip, a generator run. The start and end readings give the usage. |

Options: shifts (off, optional, required), the **main asset** field, **assigned only** (the
author may choose only assets assigned to them that day), **stops** on trips, the fuel estimate
(by distance or running hours), **exclusive use** (an asset in one open session cannot be in
another), and the **asset's day** for daily reports: each entry keeps what the records showed for
its asset that day when it was sent (trips with their references, kilometres, first and last
odometer, fuel added and estimated, open issues). It is read from the trip and fuel entries
already made, never copied into new ones.

### Location (GPS)

| Setting                  | What happens                                                                                       |
| ------------------------ | -------------------------------------------------------------------------------------------------- |
| No (default)             | No location is taken or kept. Any location sent is ignored.                                        |
| Where each entry is made | The entry form shows **Take my location**; the location is read once, when pressed.                |
| Record a route (trips)   | People record trips on the phone app; entries written on a trip are linked to it (see Operations). |

Options: whether each entry **needs a location** (or, for routes, a location or a trip), whether
a route **needs its vehicle or resource**, and an **accuracy** in metres to aim for.

### Field types

| Type                           | Use                                                                       |
| ------------------------------ | ------------------------------------------------------------------------- |
| Section heading                | Splits a long form into parts, with an optional description               |
| Short text, Long text          | Names, identifiers, descriptions, remarks                                 |
| Whole number, Decimal number   | Mileage, litres, running hours, readings                                  |
| Date, Time, Date and time      | When something happened                                                   |
| Single choice, Multiple choice | A status, a category                                                      |
| Yes / No                       | Checks such as "Oil level OK?"                                            |
| Checklist                      | Several items, each passed, failed or not applicable                      |
| Rating                         | A condition scale, for example 1 (damaged) to 5 (as new)                  |
| Signature                      | Signed on the screen                                                      |
| Location (GPS point)           | A position taken when pressed                                             |
| Calculated                     | Worked out from other fields (see below); never typed                     |
| Table (repeating rows)         | Several rows of the same columns, for example the parts used              |
| Reference                      | The code of a rental, booking, check-out, entry or task, checked to exist |
| File or photo                  | Pictures from the camera, PDFs, Word, Excel and other documents           |
| Person                         | A member of the workspace, for example the operator                       |
| Resource                       | An asset from the register                                                |

The builder's **Inspection item** adds a Good / Fair / Defective / N/A choice whose _Defective_
answer raises an issue.

### Field settings

- **Required or optional**, help text, a default value, read-only, and a pattern for text.
- **Hard limits** on numbers: a value outside them is refused.
- **Normal range** on numbers, for example an expected temperature between 2 and 8 °C. A reading
  outside it is still recorded, because that is what the log is for, and is flagged as _out of
  range_.
- **Unit** on numbers (km, litres, hours, °C), and whether readings **add up** (litres, hours) or
  are **never totalled** (temperatures, levels, pressures). By default the unit decides.
- **Open an exception:** a number outside its normal range, a failed checklist item, or chosen
  answers (such as "No" or "Faulty") can open an exception when the entry is submitted, with a
  severity.
- **Safety checks:** a failed checklist or a chosen answer (such as _Defective_ brakes) can also
  put the entry's asset on **restricted use** or **out of service** at once. Correcting the entry
  later does not lift it: someone resolves the issue and another person clears the asset.
- **Reported again:** when the asset already has an open issue for the same check (the same field,
  or a field with the same label on another sheet, such as _Brakes_ on the inspection and on the
  daily report), the entry is linked to that issue instead of opening a second one. The issue
  page lists it under **Reported again**. A stronger safety restriction asked by the field is
  applied to the issue; none is ever lifted this way.

### Rules

A field can have up to 10 rules. Each says **when** (all or any of up to 10 conditions on fields
above it) and **then**: _show_ the field, _require_ it, or _warn_ with a message. Conditions: is,
is not, more than, at least, less than, at most, between, is one of, contains, is empty, is
answered.

A hidden field is not asked, not required, raises no exception, and any answer it had is dropped
when the entry is saved. The web, the phone and the server run the same rules, checked against
one shared table of cases.

### Calculated fields

Chosen from a list, never typed as a formula: sum, average, lowest, highest, count of answers,
product (over several fields or a table column), difference, ratio, percentage (of two), and the
duration between two times, with fixed decimal places.

- A missing input gives no result ("missing"), never 0. Dividing by zero says so.
- Shown as you type on the web and the phone, and always worked out again by the server at save
  and submit. The server's value is the one kept.

### Tables

A table field has columns (text, numbers, dates and times, a choice, yes/no, rating, calculated),
a minimum and maximum number of rows, and totals, averages, lowest and highest under its columns.
Rows are kept inside the entry, so its versions, review and audit work as for any answer.

### Thresholds

On a published sheet's page, managers set **thresholds** for its number fields: a normal band
(warning outside it) and critical limits, for one asset, a type or category of asset ("Freezer"),
or every asset on the sheet. The most specific one applies; where none does, the field's normal
range does.

- **In the warning band:** an exception at the field's severity.
- **Past a critical limit:** a critical exception, "Critical reading: Temperature".
- **Automatic actions**, when a reading reaches the chosen band (critical by default): restrict
  the asset or take it out of service; open a maintenance request with the issue linked (urgent
  when critical); notify up to 10 chosen people. Each runs once per entry and field, and is in the
  audit trail.

Thresholds are checked when the entry reaches the server. While filling in a form, the hint shown
is still the field's normal range.

### Starter templates

The starters page shows each template as a card with a preview of its fields. Pick one, give it a
name and code, and adjust the copy.

- Daily Activity Log (`ACT`)
- Generator Operation Log (`GEN`): event-based, hour meter and fuel
- Vehicle Movement Log (`VEH`): event-based trips, odometer and fuel, stops, assigned vehicles
- Temperature Monitoring Log (`TMP`): scheduled; set the normal range or thresholds first
- Equipment Inspection Log (`INS`)
- Equipment Maintenance Log (`MNT`)
- Water Pump Operation Log (`PMP`): event-based, hour meter
- General Incident Report (`INC`)
- IT Maintenance Log (`ITM`)
- Security Patrol Log (`PTL`): scheduled, a checklist of the round and the guard's signature
- Visitor Log (`VIS`)
- Rental Condition Check (`RCC`): at handover or return, with the rental agreement as a reference

## Entries

### Writing an entry

- Start from **New entry**, which lists the log sheets you can write on, grouped by logbook.
- Or start **from a record**: a check-out, a rental item or a planned trip has **Record an
  entry**. Only the sheets that fit are offered; the asset, the opening reading and the reference
  are filled in, and the entry is linked to the record and listed on it.
- Fill in the form. Required fields, limits, rules and calculations are checked as you go.
- **Save as draft** to finish later, or **Submit**.
- Attach photos and files in file fields. They can be removed while the entry is a draft or
  returned.
- On log sheets that take a location, press **Take my location**. Without it, no location is
  kept: none is ever guessed.
- A draft can be deleted. A submitted entry is never deleted.

### Sessions

On event-based sheets an entry is a session: started, then ended.

- While it is open: **pause** and **resume** (paused time is left out of its duration), add an
  **intermediate reading** or an **observation**.
- **Hand over** to another person, who confirms they take it on. The session then carries on in
  their name.
- An asset with exclusive use cannot be in two open sessions. A phone session started offline is
  checked when the phone syncs.

### An entry's life

- **With review:** Draft → Submitted → Reviewed, or Submitted → Returned → (corrected) →
  Submitted → Reviewed.
- **Without review:** Draft → Recorded (finalized). A recorded entry is never shown as reviewed.
- **Correction after review:** the author or a logbook manager can **ask for a correction** of a
  reviewed or recorded entry, with a reason. It goes back to the author as returned; the corrected
  version is always reviewed again. The earlier reviewed version stays in its history.

The reference number is given at first submission, in order per log sheet code and year (the year
in the workspace's own time zone).

### The entry page

- The answers, with units, out-of-range flags, tables and warnings.
- Its **versions**: each submission is kept, so a corrected entry still shows what was first
  sent.
- Its **reviews** and **corrections**: who decided, when, and with what comment or reason.
- Its **session**: start, end, pauses, readings, observations and handovers.
- Its **history**: every action on it from the audit trail.
- **Download as PDF.**
- Links to any exception it opened, and a button to **report a problem** by hand.
- Its **location**, if one was taken, and a link to the route it was written on, for people
  allowed to see that route.

## Reviewing

- **Reviews** lists the entries waiting for you, in the logbooks you reach.
- Open an entry, then **mark it reviewed** or **return it** with a comment (a comment is required
  to return).
- A review is tied to the version you were shown. If the author resubmits while you are looking,
  your decision is refused and you see the new version first.
- Nobody can review their own entry.

## Reports and exports

The **Reports** page works within the logbooks you reach. Every view takes the same filters:
period (quick: today, 7 days, 30 days, this month), logbook, log sheet, person and how they relate
to the entry, status, review state, flags, shift, recording mode, asset, asset category and kind,
location, and a search on reference or text.

| View                 | What it shows                                                                                                           |
| -------------------- | ----------------------------------------------------------------------------------------------------------------------- |
| Overview             | Counts by status, day, logbook and person; the number fields of one sheet; where issues need investigating              |
| Table                | The entries, a column per field                                                                                         |
| Calendar             | A month: entries and entries with exceptions each day, and the expected readings met, late or missed; a day opens Table |
| Timeline             | What happened, in order                                                                                                 |
| Sessions             | Open sessions first, then closed: duration less pauses, usage and fuel; totals by asset and by person                   |
| Trends               | A number field per day: total, average, highest                                                                         |
| Measurement          | One number field over time, each reading coloured by its band, with the warning and critical limits drawn               |
| Map                  | Where entries were made                                                                                                 |
| Activities and fuel  | Event-based activities, usage and estimated against actual fuel                                                         |
| By asset             | One row per asset: records, readings out of range, open exceptions, checks on time and missed, fuel                     |
| Scheduled compliance | Expected readings by sheet and asset: on time, late, missed, excused, awaiting review, completion rate                  |
| Departments          | One row per department (the whole workspace as its own): logbooks, entries, reviews, expected readings, issues, tasks   |

- **Number fields:** average, lowest and highest of each, and a total only for readings that add
  up.
- Submission timeliness is kept apart from review: an entry submitted on time is on time however
  long its review takes.
- **Exports:** the entries to CSV or PDF; the activities and stops to CSV; the asset, compliance,
  department and session reports to CSV or PDF. Every export says, at its head, the period and the
  filters it was made with.
- **Print sheet:** with one log sheet chosen, a PDF of it as on paper: a landscape page per week,
  a column per field, out-of-range cells shaded, and a line to sign it off.
- **Saved reports:** keep the view on screen, with its filters, under a name. Its period is either
  the dates in the filters or rolling (today, last 7 or 30 days, this week, this month, last
  month, this year), worked out each time it is opened. A saved report is private, or **shared**
  with everyone who reads reports. Opening a shared report shows each reader only what they may
  see. Its author or a Logbook manager can update or remove it.
- A log sheet's page links to its Table, Calendar, Timeline, Sessions and Measurement, and to Print.

## The web app's pages

The menu is in groups. Pages and buttons you have no permission for are not shown.

| Group                   | Pages                                                                                                                                                    |
| ----------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Overview                | Dashboard, My activities (tasks), Due entries                                                                                                            |
| Recordkeeping           | Logbooks (with packages and starters), My entries, All entries, Draft entries                                                                            |
| Configuration           | Recording schedules, Assignments, Shifts                                                                                                                 |
| Monitoring and control  | Reviews, Issues & defects, Missing entries, Reports & analytics, Activity history (audit trail)                                                          |
| Asset management        | Asset dashboard, register, Vehicles, categories, requests, check-outs, calendar, booking rules, rentals, transfers, counts, QR labels, Trips, GPS routes |
| Maintenance & condition | Maintenance, Investigations                                                                                                                              |
| People & organization   | People, Departments                                                                                                                                      |
| Asset reports           | Asset costs, Booking report, Rental report                                                                                                               |
| Coming soon             | GPS devices, Fleet management: what is planned, nothing to connect yet                                                                                   |

A **bell** in the top bar opens the notifications.
