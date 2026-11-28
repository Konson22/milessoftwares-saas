

<pasted_content id="7457">
# Miles Assets — Advanced Logbook and Log Sheet Refinement

## 1. Objective

Act as a senior software architect, full-stack engineer, database engineer, mobile application engineer and UX designer.

Inspect, refine and extend the existing Logbook and Log Sheet functionality within Miles Assets.

The objective is to provide a comprehensive digital operational recordkeeping system that replaces traditional paper logbooks and supports configurable data collection, operational monitoring, inspections, scheduled readings, session-based activities, issue reporting and management analytics.

The Logbook module must:

- Function independently of Asset Management.
- Support general-purpose operational records.
- Support asset-linked operational records.
- Integrate with Vehicle Management.
- Integrate with Rental & Hire Management.
- Integrate with Maintenance and Inspections.
- Support configurable recording workflows.
- Support online and offline recording.
- Provide meaningful operational reports.
- Maintain historical accountability.

Do not rebuild the application or introduce a separate form builder, entry engine, scheduling engine or reporting infrastructure.

## 2. Mandatory Existing Application Inspection

Before implementation, inspect:

- Existing application architecture.
- Logbooks and log sheets.
- Existing form builder.
- Supported field types.
- Template publishing and versioning.
- Entry creation and submission.
- Entry review workflows.
- Recurring schedules.
- Expected recording occurrences.
- User and department assignments.
- Asset-linked log sheets.
- Vehicle Management.
- Driver reports and trip recording.
- Generator and equipment operational records.
- Rental & Hire Management.
- Inspections and condition assessments.
- Maintenance requests and work orders.
- Issues and exceptions.
- Asset usage measurements.
- Tasks and notifications.
- Reporting and exports.
- Central SSO.
- Workspace memberships.
- Module entitlements.
- Roles and permissions.
- Mobile application.
- Offline synchronization.
- Database schema and relationships.
- Existing automated tests.

Classify functionality as:

1. Existing and working.
2. Existing but incomplete.
3. Existing but requiring refinement.
4. Missing.
5. Duplicated.
6. Obsolete or unnecessary.

Prepare a gap analysis and phased implementation plan.

Reuse existing models, services, components, APIs and workflows wherever possible.

Do not rewrite working functionality simply because it appears in this specification.

## 3. Core Architectural Principles

Maintain:

- One shared Logbook engine.
- One shared form builder.
- One shared template versioning system.
- One shared entry submission engine.
- One shared conditional logic engine.
- One shared calculation engine.
- One shared scheduling infrastructure.
- One shared review system.
- One shared issue management system.
- One shared reporting infrastructure.
- One existing application database.
- One existing web application.
- One existing mobile application.

Asset-specific and vehicle-specific interfaces should reuse the shared Logbook infrastructure.

Use dedicated domain models only where transactional workflows, concurrency, safety restrictions or relational integrity require them.

## 4. Logbook Navigation

Refine the Logbook navigation into clear functional groups.

### Overview

- Logbook Dashboard.
- My Activities.
- Due Entries.
- Active Sessions.

### Recordkeeping

- Logbooks.
- Log Sheets.
- All Entries.
- My Entries.
- Draft Entries.

### Configuration

- Templates.
- Template Packages.
- Recording Schedules.
- Assignments.

### Monitoring and Control

- Reviews.
- Exceptions & Issues.
- Missing Entries.
- Reports & Analytics.
- Activity History.

Use collapsible navigation groups and permission-aware visibility.

Avoid duplicate pages that display the same underlying records.

## 5. Logbooks, Log Sheets and Entries

Maintain clear distinctions between the following entities.

| Entity | Responsibility |
|---|---|
| Logbook | Organizes related log sheets |
| Log Sheet | Defines operational information to be recorded |
| Template | Reusable log sheet configuration |
| Template Version | Immutable published form definition |
| Entry | Individual operational record |
| Schedule | Defines when records are expected |
| Occurrence | Individual expected recording obligation |
| Assignment | Defines responsible users or departments |
| Session | Tracks an operational activity with a start and end |
| Review | Verification of submitted records |

A logbook may contain multiple log sheets.

A log sheet may contain multiple entries.

A log sheet may be associated with an asset, department, location, project or operational activity.

General-purpose log sheets must remain usable without asset registration.

## 6. Logbook Categories

Support configurable logbook categories, including:

- General Operations.
- Vehicle Operations.
- Generator Operations.
- Equipment Monitoring.
- Asset Inspections.
- Security Operations.
- Warehouse Operations.
- Cold Storage.
- Facility Management.
- Cleaning and Housekeeping.
- ICT Operations.
- Medical Equipment.
- Water Operations.
- Maintenance.
- Rental and Hire.
- Departmental Activities.
- Custom Categories.

Do not hardcode each category as an independent application module.

Categories should primarily provide organization, filtering and reusable template configurations.

## 7. Log Sheet Configuration

Each log sheet should support:

- Name.
- Unique reference or code.
- Description.
- Associated logbook.
- Category.
- Instructions.
- Recording mode.
- Assigned users.
- Assigned departments.
- Associated locations.
- Associated assets.
- Associated asset categories.
- Associated vehicles.
- Associated projects, where applicable.
- Recording schedules.
- Review requirements.
- Form definition.
- Validation rules.
- Conditional logic.
- Calculated fields.
- Issue creation rules.
- Notification settings.
- Display configuration.
- Reporting configuration.
- Active status.
- Published version.
- Effective start and end dates.

Allow administrators to duplicate existing log sheets and customize their configurations.

## 8. Flexible Recording Modes

Refine the existing recording engine to support the following operational recording patterns.

### Scheduled Recording

Entries are expected according to configured schedules.

Examples:

- Cold room temperature every two hours.
- Generator readings every four hours.
- Daily driver reports.
- Weekly equipment inspections.

### Event-Driven Recording

Entries are created when a particular activity occurs.

Examples:

- Fuel refueling.
- Vehicle breakdown.
- Equipment maintenance.
- Asset handover.
- Security incident.
- Rental return.

### On-Demand Recording

Users create entries whenever necessary.

Examples:

- General observations.
- Daily activities.
- Operational notes.
- Unscheduled inspections.

### Session-Based Recording

Records contain an operational start, optional intermediate observations and an operational end.

Examples:

- Vehicle trip.
- Generator operation.
- Equipment usage.
- Water pump operation.
- Security patrol.

### Shift-Based Recording

Entries are associated with configured operational shifts.

Examples:

- Morning security shift.
- Night shift report.
- Warehouse shift.
- Equipment operator shift.

Do not implement five independent entry engines.

Where practical, represent session-based and shift-based functionality as lifecycle and scheduling capabilities layered onto the existing shared recording infrastructure.

## 9. Advanced Session-Based Recording

Support operational sessions that remain active until completed.

### Session start

Capture:

- Associated log sheet.
- Asset, where applicable.
- Responsible operator.
- Start date and time.
- Opening readings.
- Initial condition.
- Opening location.
- Required inspection.
- Supporting evidence.
- Remarks.

### During an active session

Support:

- Intermediate readings.
- Operational observations.
- Activity records.
- Pauses and resumptions, where required.
- Issue reporting.
- Supporting photographs.
- Operator handovers, where permitted.

### Session completion

Capture:

- End date and time.
- Closing readings.
- Final condition.
- Closing location.
- Calculated duration.
- Calculated usage.
- Issues encountered.
- Completion remarks.
- Supporting evidence.
- Operator confirmation.

Support overnight and multi-day sessions.

An interrupted mobile application must not automatically terminate an active session.

Define whether multiple simultaneous sessions are permitted according to the relevant operational context.

For vehicles and other exclusive-use assets, prevent conflicting active sessions.

Reuse existing trip records as the authoritative source of vehicle trip lifecycle information rather than creating a second vehicle trip system.

## 10. Advanced Visual Log Sheet Builder

Extend the existing form builder into a flexible visual log sheet designer.

Administrators should be able to:

- Add fields.
- Remove fields from unpublished drafts.
- Reorder fields.
- Create sections.
- Duplicate fields.
- Configure field properties.
- Configure conditional visibility.
- Configure required fields.
- Define calculations.
- Configure validation rules.
- Add repeating groups.
- Preview the form.
- Preview mobile layouts.
- Save drafts.
- Publish new versions.

Reuse the existing frontend component library.

Do not introduce another frontend framework or form builder when the existing implementation can be extended.

## 11. Supported Field Types

Inspect existing field types and extend only where necessary.

### Text fields

- Short text.
- Long text.
- Email.
- Phone number.
- Reference number.

### Numerical fields

- Integer.
- Decimal.
- Percentage.
- Duration.

### Selection fields

- Dropdown.
- Radio buttons.
- Multiple selection.
- Yes/No.
- Checkbox.

### Date and time

- Date.
- Time.
- Date and time.
- Start and end time.
- Time duration.

### Operational assessments

- Pass/Fail.
- Good/Fair/Poor.
- Good/Defective/Not Applicable.
- Configurable checklist.
- Condition rating.
- Severity rating.

### Measurement fields

- Temperature.
- Humidity.
- Pressure.
- Odometer.
- Operating hours.
- Fuel quantity.
- Fuel level.
- Water flow.
- Electricity consumption.
- Custom measurement units.

### Evidence fields

- Photograph.
- Multiple photographs.
- File attachment.
- Signature or acknowledgement.
- Supporting document.

### Location fields

- GPS coordinates.
- Configured location.
- Address.
- Departure location.
- Arrival location.

### Reference fields

- Asset.
- Vehicle.
- User.
- Department.
- Location.
- Project.
- Existing issue.
- Maintenance request.
- Rental agreement.
- Reservation.

### Structured fields

- Repeating groups.
- Table rows.
- Configurable checklist sections.

### System-generated fields

- Current authenticated user.
- Workspace.
- Entry reference.
- Recording timestamp.
- Current asset.
- Current assignment.
- Template version.

System-generated fields must be validated and resolved by the server where authoritative information is required.

## 12. Field Configuration

Each field should support applicable settings such as:

- Stable internal field identifier.
- Display label.
- Description.
- Help text.
- Placeholder.
- Required or optional.
- Default value.
- Read-only status.
- Minimum value.
- Maximum value.
- Decimal precision.
- Measurement unit.
- Selection options.
- Maximum text length.
- Attachment requirements.
- Conditional visibility.
- Conditional requirements.
- Warning thresholds.
- Critical thresholds.
- Calculation formula.
- Reporting visibility.
- Table column visibility.
- Print visibility.
- Sensitive-field access restrictions where required.

Use stable field identifiers rather than relying on display labels.

Renaming a field must not break historical entries, calculations or reports.

## 13. Conditional Logic

Support configurable conditional rules.

Examples:

- If vehicle condition is defective, require a defect description.
- If an inspection item fails, require remarks.
- If a temperature exceeds the configured threshold, require corrective action.
- If a vehicle was not used, require a reason.
- If fuel was purchased, display quantity and receipt fields.
- If an asset is damaged, require photographic evidence.
- If an issue is critical, display a safety warning.

Support appropriate operators:

- Equals.
- Does not equal.
- Greater than.
- Less than.
- Greater than or equal to.
- Less than or equal to.
- Contains.
- Is empty.
- Is not empty.
- Between.
- Selected option.

Support simple AND and OR conditions.

Conditional logic should work consistently on web, mobile and offline forms.

The backend must independently validate conditional requirements.

Define how previously entered values are handled when a field becomes hidden.

Hidden fields must not bypass validation or trigger unintended actions.

Detect circular or invalid conditional dependencies before publishing.

## 14. Calculated Fields and Formula Engine

Support a restricted, deterministic calculation engine.

Examples:

- Closing odometer minus opening odometer.
- Closing operating hours minus opening operating hours.
- End time minus start time.
- Sum of repeating numerical rows.
- Average temperature.
- Minimum reading.
- Maximum reading.
- Total equipment usage.
- Percentage completion.
- Fuel efficiency where actual consumption is known.

Support approved mathematical operations and functions such as:

- Addition.
- Subtraction.
- Multiplication.
- Division.
- Sum.
- Average.
- Minimum.
- Maximum.
- Count.
- Rounding.
- Date and time differences.

Requirements:

- Reference fields using stable identifiers.
- Detect invalid formulas.
- Detect circular dependencies.
- Handle missing values explicitly.
- Handle division by zero.
- Enforce compatible measurement units where applicable.
- Apply consistent decimal precision.
- Recalculate values on the server.
- Preserve formula definitions within published versions.
- Produce consistent results on web and mobile.

Do not execute arbitrary user-provided JavaScript, PHP, SQL or unrestricted expressions.

Do not calculate fuel efficiency by treating fuel purchased as actual fuel consumed.

## 15. Repeating Rows and Table-Based Entries

Support log sheets containing multiple operational records within one submission.

Examples:

- Daily generator operation intervals.
- Security patrol observations.
- Daily equipment readings.
- Visitor records.
- Maintenance inspection items.
- Warehouse temperature measurements.
- Daily activity records.

Administrators should be able to configure:

- Table columns.
- Column field types.
- Required columns.
- Default values.
- Minimum row count.
- Maximum row count.
- Row-level validation.
- Conditional fields within rows.
- Automatic row calculations.
- Column totals.
- Average values.
- Minimum and maximum values.
- Row ordering.

Users should be able to add, edit and remove rows while preparing a draft.

Submitted repeating rows must follow the normal entry correction and audit rules.

Use stable identifiers for rows.

Do not use repeating rows as a replacement for dedicated domain records when each row requires independent custody, approval, issue resolution or transactional integrity.

## 16. Asset-Linked Log Sheets

Allow log sheets to be associated with:

- Individual assets.
- Multiple assets.
- Asset categories.
- Asset groups.
- Vehicles.
- Departments.
- Locations.
- Projects.
- Rental agreements.
- Reservations.
- Operational assignments.

Examples:

| Asset | Log Sheet |
|---|---|
| Generator | Running hours and fuel readings |
| Vehicle | Daily driver report |
| Cold room | Temperature and humidity |
| Air conditioner | Operating condition |
| Water pump | Pressure and flow readings |
| Laptop | Condition inspection |
| Medical equipment | Calibration and usage |
| Excavator | Operating hours and daily activity |
| Building | Cleaning and safety inspection |

When creating an entry from an asset profile, automatically populate the appropriate asset context.

When creating an entry during an active rental, reservation or operational assignment, associate the relevant context where appropriate.

Do not require users to repeatedly select information already available from the active workflow.

All relevant entries must appear in the corresponding asset's operational history.

## 17. Log Sheet Assignments

Allow authorized administrators to assign log sheets to:

- Individual users.
- Multiple users.
- Departments.
- Job positions.
- Operational roles.
- Asset custodians.
- Assigned operators.
- Assigned drivers.
- Locations.
- Assets.
- Asset categories.
- Projects.
- Shifts.

Support:

- Effective start date.
- Effective end date.
- Temporary assignments.
- Multiple responsible users.
- Department-based assignments.
- Assignment history.
- Active and inactive assignments.

### Responsibility models

Support the following assignment models:

**Individual responsibility**

Each assigned person must complete their own expected entry.

**Shared responsibility**

Any one authorized assigned person can complete the expected entry.

**Asset responsibility**

An expected entry must be completed for each applicable asset.

**Department responsibility**

A department must complete the required operational record.

**Shift responsibility**

The assigned shift operator or team must complete the record.

The selected responsibility model must determine how expected occurrences and submission compliance are calculated.

Do not create duplicate expected occurrences merely because multiple users are authorized to complete the same record.

## 18. Flexible Recording Schedules

Extend the existing scheduling infrastructure.

Support:

- Hourly recording.
- Configurable time intervals.
- Multiple fixed times per day.
- Daily recording.
- Selected working days.
- Weekly recording.
- Monthly recording.
- Quarterly recording.
- Annual recording.
- Per-shift recording.
- Before-operation recording.
- After-operation recording.
- Configurable recurring schedules.

### Schedule configuration

Capture:

- Associated log sheet.
- Effective start date.
- Effective end date.
- Timezone.
- Frequency.
- Expected recording times.
- Submission window.
- Grace period.
- Responsible users or departments.
- Applicable assets.
- Reminder configuration.
- Escalation rules.
- Holiday policy.
- Non-working-day policy.
- Active status.

Use an explicit workspace timezone and store authoritative timestamps consistently.

Handle overnight shifts and timezone changes correctly.

## 19. Expected Recording Occurrences

Maintain a reliable system of expected recording obligations.

For scheduled log sheets, generate identifiable expected occurrences.

Each occurrence should track:

- Log sheet.
- Applicable published version.
- Responsible entity.
- Associated asset, where applicable.
- Expected date and time.
- Submission window.
- Grace period.
- Completion status.
- Submitted entry.
- Actual submission time.
- Approved exception.
- Escalation status.

Support appropriate occurrence states:

- Upcoming.
- Due.
- Submitted on time.
- Submitted late.
- Missed.
- Excused.
- Cancelled.

Generate occurrences idempotently.

Changing a future schedule must not silently alter historical recording obligations.

Do not generate duplicate occurrences when scheduled jobs are retried.

Avoid generating an unlimited number of future occurrences.

Use a reasonable rolling generation window according to the existing scheduling architecture.

## 20. Entry Creation and Submission

Users should be able to create entries from:

- Log sheet lists.
- Assigned activities.
- Asset profiles.
- Vehicle profiles.
- Active sessions.
- Scheduled occurrences.
- Inspection workflows.
- Maintenance activities.
- Rental agreements.
- Reservations.
- QR code scanning.
- Mobile quick actions.

### Entry metadata

Record:

- Unique entry identifier.
- Workspace.
- Logbook.
- Log sheet.
- Published version.
- Author.
- Responsible user.
- Department.
- Associated asset.
- Applicable operational context.
- Scheduled occurrence.
- Recorded date and time.
- Device capture time, where applicable.
- Server receipt time.
- Submission time.
- Submission source.
- Review status.
- Synchronization status.

Distinguish the time an activity occurred from the time an entry was submitted.

Allow backdated entries only according to authorized organizational policies.

Require a reason where appropriate.

## 21. Entry Lifecycle and Review

Support a configurable entry lifecycle.

Draft → Submitted → Under Review → Approved.

Support additional states where necessary:

- Returned for correction.
- Rejected.
- Correction pending.
- Voided.

Not every log sheet requires approval.

Support review configurations such as:

- No review required.
- Supervisor review.
- Assigned reviewer.
- Department manager review.
- Authorized inspection verification.
- Existing multi-stage review workflow, where supported.

Reviewers should be able to:

- Review submitted responses.
- View attachments.
- Review calculated values.
- Review related issues.
- Add comments.
- Approve entries.
- Return entries for correction.
- Reject entries with reasons.
- Request supporting evidence.

Prevent unauthorized users from reviewing or approving entries.

Apply separation of duties where configured.

Avoid implementing an unnecessarily complex generic approval engine.

## 22. Entry Corrections and Historical Integrity

Submitted records must not be silently overwritten.

Support controlled corrections that preserve:

- Original entry.
- Original field values.
- Corrected values.
- Correction reason.
- Requesting user.
- Approving user, where required.
- Correction timestamp.
- Related attachments.
- Review history.

Distinguish ordinary draft editing from correction of submitted records.

Historical reports should clearly distinguish current approved values from previous revisions where appropriate.

Do not permanently delete submitted entries that have operational, compliance or audit significance.

Provide authorized voiding with a mandatory reason.

Ensure correction or voiding of a source entry does not silently delete already-created issues, maintenance records or safety restrictions.

## 23. Log Sheet Templates and Versioning

Refine the existing template library.

Templates should support:

- Name.
- Category.
- Description.
- Field definitions.
- Sections.
- Conditional logic.
- Formula definitions.
- Default recording mode.
- Default schedules.
- Default inspection rules.
- Default issue triggers.
- Reporting configuration.
- Draft versions.
- Published versions.
- Archived versions.

Published versions must remain immutable.

When a published template requires modification:

1. Create a new draft version.
2. Modify the draft.
3. Validate the definition.
4. Preview the form.
5. Publish the new version.
6. Apply the new version according to the configured effective date.

Existing entries must retain their original template version.

Existing offline drafts and active sessions must retain their applicable version until safely completed or explicitly migrated.

Do not invalidate historical records by changing field definitions in place.

## 24. Industry and Asset Template Packages

Provide reusable template packages.

### Vehicle Operations

- Vehicle Movement Log.
- Daily Driver Report.
- Fuel Refueling Log.
- Pre-trip Inspection.
- Post-trip Inspection.
- Fault Report.
- Vehicle Cleaning Log.
- Vehicle Handover Log.
- Service and Maintenance Log.

### Generator Operations

- Generator Start and Stop Log.
- Operating Hours Log.
- Fuel Log.
- Daily Condition Inspection.
- Fault Report.
- Maintenance Log.

### Cold Storage

- Temperature Log.
- Humidity Log.
- Equipment Condition Log.
- Door Inspection.
- Power Interruption Report.
- Corrective Action Report.

### Security Operations

- Shift Report.
- Visitor Log.
- Patrol Log.
- Incident Report.
- Handover Report.

### Equipment Rental

- Rental Handover Inspection.
- Equipment Usage Log.
- Daily Operator Report.
- Operating Hours Log.
- Fault Report.
- Rental Return Inspection.

Do not introduce rental charges, deposits, payments or financial settlements.

### ICT Operations

- Server Inspection.
- Network Condition Log.
- Equipment Fault Report.
- ICT Maintenance Log.
- Equipment Handover.

### Facilities

- Cleaning Log.
- Building Inspection.
- Safety Inspection.
- Air Conditioner Condition Log.
- Maintenance Report.

### General Operations

- Daily Activity Report.
- Weekly Activity Report.
- Shift Report.
- General Observation Log.
- Incident Report.

Allow administrators to preview, customize, duplicate and apply packages.

Applying a package repeatedly must not create unintended duplicate log sheets or schedules.

Implement the highest-value packages first rather than delaying core functionality to complete every industry package.

## 25. Automated Exceptions and Operational Actions

Allow configured field responses and operational conditions to trigger actions.

Supported actions may include:

- Display warning.
- Require remarks.
- Require evidence.
- Notify supervisor.
- Create or link an issue.
- Create a task.
- Generate a maintenance requirement.
- Flag a verification discrepancy.
- Restrict asset operation where authorized.
- Request additional review.

Examples:

| Trigger | Action |
|---|---|
| Temperature outside configured range | Create alert or issue |
| Failed vehicle inspection | Create or link defect |
| Critical braking problem | Apply safety restriction |
| Generator reaches service interval | Generate maintenance occurrence |
| Scheduled entry missed | Notify responsible supervisor |
| Asset reported missing | Create verification discrepancy |
| Rental asset returned damaged | Create or link asset issue |
| Abnormal operating pressure | Notify responsible operator |

Use a predefined, permission-controlled set of actions.

Do not introduce unrestricted user-defined code execution.

Ensure actions execute idempotently.

Repeated submissions, retries, corrections and offline synchronization must not create duplicate issues or maintenance tasks.

## 26. Thresholds and Measurement Management

Integrate with the existing asset measurement infrastructure.

Support:

- Point-in-time measurements.
- Cumulative readings.
- Calculated measurements.
- Configurable units.
- Warning thresholds.
- Critical thresholds.
- Expected operating ranges.
- Reading history.

Allow threshold configuration at appropriate levels:

- Template.
- Log sheet.
- Asset category.
- Individual asset.

Define clear precedence rules when multiple threshold configurations apply.

Preserve the applicable threshold values used when an entry was recorded.

Validate cumulative readings against historical values.

Support authorized meter corrections, meter replacements and resets.

Do not silently overwrite authoritative asset measurements.

A generic log sheet submission should not modify an asset's authoritative meter or safety status unless the field mapping and operational rules explicitly permit it.

## 27. Log Sheet Display Formats

Provide multiple views of the same underlying records.

### Form View

Individual entry recording and review.

### Table View

Traditional log sheet presentation with:

- Entries as rows.
- Configurable fields as columns.
- Recording timestamps.
- Responsible users.
- Asset information.
- Review statuses.
- Exception indicators.
- Filtering.
- Sorting.
- Pagination.
- Calculated totals where appropriate.

### Calendar View

Display:

- Expected occurrences.
- Completed entries.
- Missing entries.
- Late submissions.
- Upcoming activities.

### Timeline View

Display chronological operational activity.

### Session View

Display:

- Session start.
- Intermediate records.
- Session completion.
- Duration.
- Usage calculations.
- Related issues.

### Measurement View

Display:

- Trends.
- Minimum values.
- Maximum values.
- Averages.
- Threshold indicators.

### Print View

Provide clean printable log sheet layouts suitable for organizational records.

Use the existing print and export infrastructure.

Do not create independent databases or entry models for different display formats.

## 28. Log Sheet Configuration Lifecycle

Support appropriate configuration statuses:

- Draft.
- Published.
- Paused.
- Archived.

Track superseded status at the version level where appropriate.

When a log sheet is paused:

- Prevent new recording according to configured rules.
- Stop generating new expected occurrences where applicable.
- Preserve existing entries.
- Preserve historical reports.
- Handle already-active sessions explicitly.
- Preserve existing offline drafts for reconciliation.

Archiving a log sheet must not delete submitted records.

Reactivation must not generate unintended duplicate historical occurrences.

## 29. Logbook Dashboard

Refine the existing Logbook dashboard.

Include permission-scoped indicators for:

- Active logbooks.
- Active log sheets.
- Expected entries.
- Entries submitted on time.
- Late entries.
- Missing entries.
- Excused occurrences.
- Draft entries.
- Pending reviews.
- Returned entries.
- Open exceptions.
- Active sessions.
- Scheduled activities.
- Submission compliance.

Provide relevant visualizations for:

- Submission trends.
- Department compliance.
- Log sheet completion.
- Abnormal readings.
- Review workload.
- Missing records.
- Session activity.

Reuse the existing chart library.

Do not introduce another charting framework.

Avoid duplicating the main Miles Assets dashboard.

## 30. Reporting and Analytics

Extend the shared reporting infrastructure.

### Submission Reports

- Expected entries.
- Completed entries.
- Missing entries.
- Late submissions.
- Excused occurrences.
- Submission compliance.

### User Reports

- Assigned log sheets.
- Expected responsibilities.
- Submitted entries.
- Missing entries.
- Returned entries.
- Review history.
- Operational activities.

### Department Reports

- Department logbooks.
- Recording compliance.
- Submitted entries.
- Missing entries.
- Outstanding issues.
- Scheduled activities.

### Asset Reports

- Asset-linked entries.
- Operational history.
- Measurement trends.
- Inspection results.
- Usage records.
- Issues and corrective actions.

### Session Reports

- Session history.
- Active sessions.
- Session duration.
- Equipment operating hours.
- Vehicle movement.
- Session interruptions.

### Measurement Reports

- Latest readings.
- Average readings.
- Minimum readings.
- Maximum readings.
- Threshold violations.
- Historical trends.

### Review Reports

- Pending reviews.
- Approved entries.
- Returned entries.
- Rejected entries.
- Review turnaround time.

### Exception Reports

- Abnormal readings.
- Failed inspections.
- Critical observations.
- Open issues.
- Corrective actions.
- Unresolved exceptions.

## 31. Configurable Log Sheet Reports

Where practical, allow administrators to configure reusable reports from log sheet fields.

Support:

- Selecting a log sheet.
- Selecting report columns.
- Selecting supported field identifiers.
- Filtering by date range.
- Filtering by users.
- Filtering by departments.
- Filtering by assets.
- Filtering by response values.
- Grouping by supported dimensions.
- Counting records.
- Summing numerical fields.
- Calculating averages.
- Calculating minimums and maximums.
- Saving report configurations.
- Exporting authorized results.

Implement a structured reporting interface first.

Do not build a complete business intelligence platform or allow arbitrary SQL queries.

Handle different published template versions explicitly.

Do not combine fields with incompatible meanings or measurement units.

Use appropriate pagination, indexing and query optimization.

## 32. Reporting Accuracy

Define reporting metrics clearly.

Distinguish:

- Total submitted records.
- Expected recording occurrences.
- Fulfilled occurrences.
- On-time submissions.
- Late submissions.
- Missing occurrences.
- Excused occurrences.
- Extra unscheduled entries.
- Pending review entries.
- Approved entries.

Calculate submission compliance using eligible expected occurrences rather than total submitted records.

Do not count additional unscheduled entries toward scheduled compliance.

Do not penalize individual users for missing shared-responsibility occurrences unless they were explicitly accountable.

Do not automatically treat issue reporting as poor employee performance.

Ensure historical metrics remain reproducible after assignments, schedules or template versions change.

## 33. Integration with Asset Management

Integrate log sheets with existing asset profiles.

Asset-related entries should contribute to:

- Operational history.
- Usage history.
- Measurement trends.
- Inspection history.
- Condition assessments.
- Maintenance requirements.
- Issue reporting.
- Asset accountability.

Do not duplicate asset information in independent log sheet asset registers.

Use the existing asset identity and relationships.

Preserve standalone Logbook functionality for workspaces without Asset Management enabled.

## 34. Integration with Vehicle Management

Preserve existing Vehicle Management workflows.

Support:

- Vehicle movement logs.
- Daily driver reports.
- Fuel records.
- Pre-trip inspections.
- Post-trip inspections.
- Vehicle condition reports.
- Fault reports.
- Maintenance logs.
- Vehicle handovers.
- Incident reports.

Automatically retrieve existing trip and fuel information where appropriate.

Do not require drivers to submit duplicate records.

Vehicle trips must retain their existing authoritative lifecycle and concurrency controls.

Log sheets should provide configurable operational recording around the existing vehicle domain models.

Critical vehicle issues must integrate with existing safety restrictions and authorized clearance workflows.

## 35. Integration with Rental, Reservations and Maintenance

Allow operational entries to reference:

- Active rental agreements.
- Internal asset requests.
- Reservations.
- Asset check-out records.
- Asset check-in records.
- Maintenance requests.
- Work orders.
- Inspection activities.

Examples:

- Equipment usage during rental.
- Opening readings during check-out.
- Return condition inspection.
- Maintenance activity report.
- Generator operating log during project assignment.

Reuse existing authoritative reservation, custody and maintenance records.

A log sheet entry alone must not bypass required approvals, custody confirmations or operational restrictions.

Keep Rental & Hire entirely non-financial.

Do not introduce deposits, charges, payment records or settlements.

## 36. People, Departments and Permissions

Reuse the existing People and Organization module.

Allow authorized administrators to:

- Assign users to logbooks.
- Assign users to log sheets.
- Assign departments.
- Assign reviewers.
- Configure recording responsibilities.
- Review user activity.
- Review department reporting compliance.

Extend existing RBAC with permissions for:

- Viewing logbooks.
- Creating logbooks.
- Managing log sheets.
- Configuring fields.
- Managing templates.
- Publishing templates.
- Managing schedules.
- Managing assignments.
- Creating entries.
- Submitting entries.
- Reviewing entries.
- Returning entries.
- Approving corrections.
- Voiding records.
- Managing sessions.
- Configuring operational actions.
- Viewing reports.
- Exporting reports.
- Viewing audit history.

Support workspace, department, location, asset, logbook, log sheet and personal-record access scopes.

Enforce permissions on the backend.

Do not rely solely on frontend navigation visibility.

## 37. Notifications and Reminders

Reuse existing notification infrastructure.

Support notifications for:

- New log sheet assignments.
- Upcoming scheduled entries.
- Due entries.
- Overdue entries.
- Missed entries.
- Submitted entries awaiting review.
- Returned entries.
- Rejected entries.
- Approved corrections.
- Active sessions requiring completion.
- Abnormal measurements.
- Failed inspections.
- Critical issues.
- Maintenance thresholds.
- Template changes affecting users.

Support configurable reminder and escalation rules.

Prevent duplicate notifications.

Respect user preferences where appropriate.

Critical safety notifications should follow the existing mandatory safety alert policies.

## 38. Mobile Application

Extend the existing Miles Assets mobile application.

Do not create a separate Logbook mobile application.

### Mobile Logbook interface

Provide access to:

- My Logbooks.
- My Log Sheets.
- Due Today.
- Upcoming Entries.
- Overdue Entries.
- New Entry.
- Draft Entries.
- Active Sessions.
- My Submitted Entries.
- Returned Entries.
- QR Asset Scanning.
- Notifications.
- Synchronization Status.

### Mobile recording capabilities

Support:

- Configurable fields.
- Conditional logic.
- Calculated fields.
- Repeating rows.
- Photographs.
- Attachments.
- GPS capture where required.
- Asset selection.
- Scheduled entries.
- Session start.
- Intermediate session records.
- Session completion.
- Entry corrections.
- Issue reporting.
- Offline drafts.

Make forms easy to complete on mobile devices.

Optimize long forms using sections and appropriate navigation.

Allow users to save incomplete drafts and resume later.

Do not force administrators' configuration functionality into the mobile application.

## 39. Offline Recording and Synchronization

Preserve and strengthen the existing offline architecture.

Support offline access to authorized:

- Logbooks.
- Log sheet definitions.
- Published template versions.
- Assigned assets.
- User assignments.
- Scheduled occurrences.
- Active session information.
- Reference values required for forms.

Support offline creation of:

- Entries.
- Drafts.
- Measurements.
- Inspection responses.
- Session observations.
- Issue reports.
- Supporting photographs.

Implement or verify:

- Stable client-generated identifiers.
- Idempotent synchronization.
- Secure local storage.
- Workspace separation.
- Attachment upload queues.
- Retry mechanisms.
- Synchronization status.
- Conflict detection.
- Template version compatibility.
- Permission revalidation.
- Server-side recalculation.
- Server-side validation.
- Explicit conflict reconciliation.

Distinguish between:

- Local draft.
- Pending synchronization.
- Uploading.
- Synchronized.
- Rejected.
- Conflict requiring review.

The server remains authoritative for final record acceptance and operational state changes.

Do not silently discard offline entries if permissions, assignments or template versions change.

Preserve conflicting submissions for authorized reconciliation.

Do not claim that offline devices can guarantee globally exclusive asset sessions or vehicle availability.

## 40. Database Architecture and Data Integrity

Inspect the existing schema before introducing additional tables.

Reuse existing entities wherever appropriate.

Maintain clear relationships between:

- Logbooks.
- Log sheets.
- Templates.
- Published versions.
- Fields.
- Form definitions.
- Entries.
- Entry responses.
- Repeating rows.
- Recording schedules.
- Expected occurrences.
- Assignments.
- Sessions.
- Reviews.
- Corrections.
- Assets.
- Users.
- Departments.
- Locations.
- Issues.
- Maintenance records.
- Attachments.
- Audit events.

Use structured form definitions and response storage appropriate to the existing architecture.

Avoid both extremes:

- Creating separate database tables for every customizable log sheet.
- Storing all operational lifecycles and transactional records inside unstructured JSON.

Use dedicated relational records for workflows requiring:

- Referential integrity.
- Concurrency controls.
- Scheduling.
- Approvals.
- State transitions.
- Safety restrictions.
- Asset custody.
- Historical accountability.

Define stable field identifiers and reporting strategies for configurable form responses.

Use appropriate indexes, unique constraints, foreign keys, transactions and tenant-scoped queries.

## 41. Security and Audit

Implement or verify:

- Tenant isolation.
- Server-side authorization.
- Module entitlement enforcement.
- Assignment-scoped access.
- Secure attachment delivery.
- Input validation.
- Formula validation.
- Conditional logic validation.
- Secure offline storage.
- API security.
- Export authorization.
- Audit history.

Audit important events including:

- Logbook creation.
- Log sheet configuration changes.
- Template publishing.
- Schedule changes.
- Assignment changes.
- Entry submission.
- Review decisions.
- Corrections.
- Entry voiding.
- Session changes.
- Automated issue creation.
- Threshold configuration changes.
- Report configuration changes.

Avoid destructive deletion of historical records.

Prevent unauthorized access through direct URLs, APIs, reports, exports, attachments and offline synchronization.

## 42. UI and UX Requirements

Use the existing Miles Assets design system.

Implement:

- Clear navigation.
- Responsive layouts.
- Search and filtering.
- Consistent status indicators.
- Accessible forms.
- Organized form sections.
- Clear validation messages.
- Helpful empty states.
- Loading states.
- Draft saving.
- Mobile-friendly recording.
- Printable log sheets.
- Familiar table layouts.
- Clear synchronization feedback.

Avoid:

- Duplicate dashboards.
- Excessive menu items.
- Non-functional controls.
- Hardcoded demonstration records.
- Duplicate chart libraries.
- Separate form builders.
- Unnecessary administration pages.
- Overly complicated recording workflows.

The user experience should make transitioning from paper logbooks straightforward.

## 43. Implementation Phases

### Phase 1 — Audit and Core Foundation

- Inspect existing functionality.
- Identify incomplete workflows.
- Verify template versioning.
- Verify existing entries and schedules.
- Refine logbook navigation.
- Refine assignments and permissions.
- Preserve existing data.

### Phase 2 — Advanced Form Builder

- Field configuration.
- Form sections.
- Conditional logic.
- Calculated fields.
- Repeating rows.
- Validation rules.
- Published definition validation.
- Web and mobile rendering consistency.

### Phase 3 — Recording and Scheduling

- Scheduled recording.
- Event-driven recording.
- On-demand recording.
- Session-based recording.
- Shift-based recording.
- Expected occurrences.
- Shared responsibilities.
- Missed-entry tracking.
- Entry reviews and corrections.

### Phase 4 — Operational Integration

- Asset-linked log sheets.
- Vehicle Management integration.
- Rental and reservation integration.
- Maintenance integration.
- Measurement management.
- Automated issue creation.
- Operational alerts.
- High-priority template packages.

### Phase 5 — Reporting and Presentation

- Traditional table views.
- Calendar views.
- Timeline views.
- Session views.
- Measurement trends.
- Submission compliance.
- Department reports.
- User reports.
- Configurable report definitions.
- Print and exports.

### Phase 6 — Mobile and Offline Refinement

- Mobile navigation.
- Configurable form rendering.
- Conditional fields.
- Calculated fields.
- Repeating rows.
- Active sessions.
- Offline recording.
- Synchronization.
- Conflict handling.
- End-to-end testing.

Adjust implementation sequencing based on actual codebase dependencies.

Do not postpone existing mobile compatibility until the final phase when earlier schema or API changes affect the mobile application.

Complete and verify each phase incrementally.

## 44. Mandatory Automated Testing

Add or update tests covering:

### Logbooks and templates

- Logbook creation.
- Log sheet creation.
- Template publishing.
- Template version preservation.
- Template package application.
- Duplicate template prevention.
- Archived log sheets.

### Form engine

- Required fields.
- Conditional visibility.
- Conditional requirements.
- Calculated fields.
- Invalid formulas.
- Circular dependencies.
- Division by zero.
- Repeating rows.
- Row-level validation.
- Measurement units.
- Attachment requirements.

### Scheduling

- Recurring schedules.
- Fixed recording times.
- Overnight shifts.
- Timezone handling.
- Expected occurrence generation.
- Duplicate occurrence prevention.
- Shared responsibilities.
- Individual responsibilities.
- Late submissions.
- Approved exceptions.
- Schedule changes.

### Entries and sessions

- Draft creation.
- Entry submission.
- Entry review.
- Entry correction.
- Entry voiding.
- Historical data preservation.
- Session start.
- Intermediate observations.
- Session completion.
- Overnight sessions.
- Concurrent exclusive session prevention.

### Operational integration

- Asset-linked entries.
- Vehicle trip integration.
- Inspection failures.
- Threshold violations.
- Issue creation.
- Duplicate issue prevention.
- Maintenance triggers.
- Safety restrictions.
- Rental-related log sheets.

### Security

- Tenant isolation.
- Scoped permissions.
- Unauthorized template publishing.
- Unauthorized entry review.
- Unauthorized corrections.
- Unauthorized exports.
- Attachment access.
- Module entitlements.

### Mobile and offline

- Offline draft creation.
- Offline submission.
- Template version compatibility.
- Conditional logic consistency.
- Formula consistency.
- Duplicate synchronization prevention.
- Attachment retries.
- Permission changes.
- Session conflicts.
- Workspace isolation.

### Reporting

- Expected occurrence counts.
- Submission compliance.
- Shared responsibility calculations.
- Measurement aggregation.
- Version-aware reporting.
- User and department access scopes.
- Export accuracy.

Run existing regression tests.

Do not claim implementation completion merely because the application compiles or pages render.

## 45. Mandatory End-to-End Acceptance Scenarios

### Scenario A — General-purpose operational logbook

An administrator creates a daily activity log sheet without registering an asset.

Users receive assignments, submit records and supervisors review them.

The Logbook module works independently of Asset Management.

### Scenario B — Cold room monitoring

An administrator creates a temperature log sheet scheduled every two hours.

Users submit temperature readings.

An abnormal reading generates the configured warning or issue.

Management reviews historical readings and missing occurrences.

### Scenario C — Generator operating session

An operator starts a generator session with opening operating-hour readings.

Intermediate observations are recorded.

The operator completes the session with closing readings.

The system calculates operational duration and usage and evaluates maintenance thresholds.

### Scenario D — Vehicle daily report

A driver submits a daily vehicle report.

Existing trips and fuel information are automatically retrieved where applicable.

A reported mechanical defect creates or links an existing vehicle issue.

No duplicate trip or fuel record is created.

### Scenario E — Repeating-row log sheet

An operator records multiple equipment operating intervals within one daily log sheet.

Each row is validated.

The system calculates totals and displays the submitted record in a printable table.

### Scenario F — Shared departmental responsibility

Five employees are assigned to complete one departmental inspection each day.

One authorized employee completes the inspection.

The expected occurrence is fulfilled once.

The remaining four employees are not incorrectly marked as missing individual submissions.

### Scenario G — Template update

An administrator publishes a new version of an existing log sheet.

Previous entries remain associated with their original version.

New entries use the applicable published version.

Historical reports remain accurate.

### Scenario H — Offline recording

A field worker completes a log sheet offline.

Conditional logic and supported calculations operate correctly.

The entry synchronizes when connectivity returns.

The backend validates the record and prevents duplicate submissions.

### Scenario I — Critical safety defect

A vehicle inspection identifies a critical braking issue.

The system creates or links a defect and applies the appropriate safety restriction.

An ordinary log sheet correction cannot silently remove that restriction.

Authorized verification and clearance are required.

### Scenario J — Rental equipment monitoring

An excavator is hired from an external provider.

The operator submits operating-hour readings and daily activity records linked to the asset and rental agreement.

Management reviews its usage and condition.

No financial transactions are generated.

### Scenario K — Missed scheduled entry

A scheduled temperature reading is not submitted within its required window.

The occurrence becomes missed according to configured rules.

The responsible supervisor receives the appropriate notification.

Any later submission is recorded accurately without erasing historical lateness.

## 46. Scope Restrictions

Do not introduce:

- A separate form-building application.
- A separate Logbook database.
- Independent entry engines for different assets.
- Duplicate vehicle trip systems.
- Duplicate issue management systems.
- Duplicate maintenance systems.
- A full business intelligence platform.
- Arbitrary user-defined code execution.
- Full accounting functionality.
- Rental billing.
- Deposits.
- Payments.
- Financial settlements.
- Continuous employee surveillance.
- Unnecessary IoT infrastructure.
- Complex generic workflow engines without a demonstrated requirement.

Keep the Logbook module focused on operational recording, accountability, monitoring, inspections and actionable reporting.

## 47. Final Deliverables

After implementation, provide:

1. Existing application audit findings.
2. Gap analysis.
3. Phased implementation plan.
4. Updated architecture.
5. Functionality reused.
6. Functionality added.
7. Functionality refined.
8. Updated Logbook navigation.
9. Supported field types.
10. Conditional logic design.
11. Formula engine design.
12. Template versioning strategy.
13. Recording mode implementation.
14. Scheduling and occurrence design.
15. Database schema changes.
16. Migration strategy.
17. Updated permission matrix.
18. Web application changes.
19. Mobile application changes.
20. API changes.
21. Offline synchronization changes.
22. Reporting changes.
23. Automated test results.
24. End-to-end acceptance results.
25. Security verification.
26. Known limitations.
27. Deferred functionality.
28. Deployment and rollback instructions.
29. Updated technical documentation.
30. Updated user documentation.

Clearly distinguish existing, implemented, partially implemented, deferred and unverified functionality.

Do not fabricate test results.

Do not perform destructive migrations or deploy to production without explicit authorization.

## Final Instruction

Begin by inspecting the existing Miles Assets Logbook implementation.

Refine the existing shared Logbook engine rather than building another system.

The completed Logbook module must support flexible form configuration, scheduled and unscheduled recording, operational sessions, shifts, repeating rows, conditional logic, calculations, asset-linked records, reviews, exceptions, maintenance triggers and meaningful reporting.

Preserve existing Asset Management, Vehicle Management, Rental & Hire, Maintenance, People Management, Central SSO, subscription entitlements, tenant isolation and mobile application functionality.

Implement incrementally, preserve historical records, verify all completed workflows and resolve regressions before proceeding.

The final objective is to make Miles Assets Logbook a reliable replacement for traditional paper-based operational log sheets across different industries.

**Product:** Miles Assets

**Slogan:** Every asset. Every activity. On record.
</pasted_content id="7457">
