# Asset Tracer — Enterprise ICT Asset Management and Accountability System

## 1. Project objective

Act as a senior software architect, full-stack engineer, database architect, cybersecurity engineer, UI/UX designer and quality assurance specialist.

Design and implement a production-ready, centralized ICT Asset Management System named **Asset Tracer**, developed by **Miles Global Link**.

The application shall satisfy all 20 technical requirements specified in the WHO South Sudan Request for Proposals:

**RFP Reference:** WCO/SSD/SERVICES/SOFTWARE/010/BOC/2026

**Project:** Development of Asset Tracer System.

The system must manage ICT assets throughout their entire lifecycle, including acquisition, registration, allocation, custody, movement, maintenance, physical verification, retirement and disposal.

The primary objectives are:

- Centralized asset visibility.
- Asset accountability and traceability.
- Employee and custodian responsibility.
- Asset allocation policy enforcement.
- Controlled asset movement.
- Approval-based operational workflows.
- Physical inventory verification.
- Security, auditability and data protection.

This must be a functional enterprise application, not a demonstration consisting only of CRUD pages and dashboards.

## 2. Mandatory inspection before implementation

Before writing implementation code:

1. Inspect the existing repository, if available.
2. Identify the technology stack and architectural conventions.
3. Review authentication, authorization, database structures and existing reusable components.
4. Identify existing asset management, employee management, reporting and approval functionality.
5. Identify functionality that can safely be reused without introducing unwanted dependencies.
6. Review the complete attached WHO RFP, especially Section 5.
7. Create a requirements traceability matrix covering all 20 requirements.
8. Identify missing functionality, technical risks and unclear requirements.
9. Develop an incremental implementation plan.
10. Document assumptions requiring stakeholder confirmation.

Do not duplicate existing functionality or rebuild working components unnecessarily.

If the repository is empty, initialize a new standalone application.

## 3. Technical architecture

Use a modular monolithic architecture.

Recommended technology stack for a new application:

- Backend: Laravel.
- Frontend: React, TypeScript and Inertia.js.
- Database: PostgreSQL.
- UI: Tailwind CSS and reusable accessible components.
- Authentication: Secure application-managed authentication, with an extensible enterprise identity integration layer.
- Background processing: Laravel queues.
- Scheduling: Laravel scheduler.
- File storage: Configurable private local or S3-compatible storage.
- Reporting: Excel, CSV and PDF generation.
- QR code and barcode generation and scanning.
- Responsive web application.

Use stable, mutually compatible framework and dependency versions.

If an existing repository uses a suitable alternative stack, preserve its conventions unless there is a documented architectural reason to change them.

The system must support independent deployment without requiring an external Miles Softwares subscription, central authentication service or shared production database.

Avoid unnecessary microservices, Kubernetes, multiple frontend frameworks and excessive infrastructure complexity.

Design for low-bandwidth operational environments.

## 4. Organization and branch management

Implement a centralized organizational structure.

Support:

- Organization.
- Country office.
- Regional and field offices.
- Branches.
- Departments.
- Warehouses.
- Stores.
- Buildings.
- Rooms.
- Other configurable asset locations.

Allow hierarchical locations.

Example:

WHO South Sudan
- Juba Country Office
  - ICT Department
  - Main ICT Store
  - Administration Department
  - Meeting Room
- Field Office
  - Administration
  - ICT Store
  - Operations Room

Each asset must have an identifiable registered location.

Authorized central ICT staff must be able to access all branches.

Branch users must only access records within their authorized organizational scope.

Users may be assigned access to multiple branches.

Enforce branch-level access restrictions at the backend, including direct URLs, APIs, reports, exports and attachments.

Do not rely on frontend visibility for security.

## 5. Users, employees and custodians

Separate application user accounts from employee and custodian records.

An employee may hold an asset without requiring an application account.

Employee records should include:

- Employee ID.
- Full name.
- Job title.
- Department.
- Branch.
- Email address.
- Telephone number.
- Employment status.
- Supervisor, where applicable.
- Associated user account, if applicable.

Support active and inactive employees.

Prevent new allocations to inactive employees.

Display all assets held by an employee.

When an employee leaves the organization or transfers to another branch, identify outstanding assets requiring return or reassignment.

Shared equipment must have a named accountable custodian.

## 6. Authentication and role-based access control

Implement configurable RBAC with granular permissions.

Provide initial system roles:

- System Administrator.
- ICT Administrator.
- Central ICT Officer.
- Branch ICT Officer.
- Storekeeper.
- Approver.
- Department Manager.
- Asset Custodian.
- Maintenance Officer.
- Physical Verification Officer.
- Auditor.
- Read-only User.

These roles are initial configuration templates, not hard-coded authorization rules.

Allow administrators to create custom roles.

Permissions should cover:

- Viewing assets.
- Creating and editing assets.
- Managing employees.
- Requesting assets.
- Approving requests.
- Issuing assets.
- Receiving assets.
- Dispatching transfers.
- Confirming transfer receipt.
- Managing maintenance.
- Approving policy exceptions.
- Performing verification.
- Resolving discrepancies.
- Approving disposal.
- Viewing reports.
- Exporting data.
- Viewing audit logs.
- Managing system configuration.

Implement separation of duties.

A requester must never approve their own request.

System administrators must not automatically bypass operational approval rules.

Support optional multifactor authentication and configurable session security.

## 7. Centralized asset register

Create a complete asset register.

Each asset record should include:

### Identification

- Internal system identifier.
- Unique asset ID.
- Asset name.
- Asset category.
- Subcategory.
- Manufacturer.
- Model.
- Serial number.
- Description.
- QR code.
- Barcode.

### Organizational information

- Branch.
- Department.
- Current physical location.
- Responsible custodian.
- Current allocation.
- Current operational status.

### Procurement and ownership

- Supplier.
- Purchase date.
- Purchase cost.
- Purchase currency.
- Invoice reference.
- Purchase order reference, where available.
- Ownership type.
- Warranty start date.
- Warranty expiry date.
- Lease or rental reference, where applicable.

### Additional information

- Physical condition.
- Photographs.
- Supporting documents.
- Notes.
- Registration date.
- Registered by.
- Last verification date.

Ownership types must include:

- Organization-owned.
- Leased.
- Rented.

Procurement information is for asset traceability. Do not implement a complete procurement, accounting or financial management system.

Maintain a unique database constraint for asset IDs.

Flag potentially duplicated serial numbers for review rather than automatically rejecting all duplicated serial numbers.

## 8. Asset categories and configurable specifications

Administrators must be able to create asset categories and define category-specific fields.

Initial categories may include:

- Laptops.
- Desktop computers.
- Servers.
- Monitors.
- Printers.
- Scanners.
- Network switches.
- Routers.
- Wireless access points.
- Firewalls.
- UPS devices.
- Mobile phones.
- Tablets.
- Storage devices.
- ICT accessories.
- Other equipment.

Example laptop specifications:

- Processor.
- RAM capacity.
- Storage capacity.
- Storage type.
- Operating system.
- Screen size.
- MAC address.

Example network device specifications:

- Number of network ports.
- Port speed.
- PoE capability.
- MAC address.
- Management IP address.
- Firmware version.

Example UPS specifications:

- Power rating.
- Battery capacity.
- Input voltage.
- Output voltage.

Support configurable field types:

- Text.
- Number.
- Decimal.
- Date.
- Dropdown.
- Boolean.
- URL.

Support validation, required fields and category-specific units.

Keep core asset information relational and use a controlled flexible structure for category-specific specifications.

Do not create a separate database table for every asset category.

## 9. QR code and barcode management

Generate printable QR codes and barcodes for each asset.

Support:

- Individual label printing.
- Bulk label printing.
- Configurable label sizes.
- Printable label sheets.
- Asset identification through scanning.
- USB and Bluetooth barcode scanners operating as keyboard input devices.
- Mobile browser camera scanning.
- Manual asset ID entry as a fallback.

QR codes should contain a stable asset identifier or a secure application URL.

Do not encode sensitive procurement or employee information directly inside the QR code.

Unauthenticated scanning must not expose confidential asset details.

Scanning should open the relevant authorized asset record.

## 10. Asset lifecycle and condition management

Support the following lifecycle statuses:

- In Store.
- Assigned.
- Shared Use.
- In Transit.
- Under Repair.
- Lost.
- Damaged.
- Retired.
- Disposed.

Distinguish asset lifecycle status from physical condition and request workflow status.

Example physical conditions:

- New.
- Good.
- Fair.
- Poor.
- Damaged.
- Unserviceable.

Define and enforce valid lifecycle transitions.

An asset must not be issued when:

- Already allocated.
- In transit.
- Under repair.
- Lost.
- Unavailable due to damage.
- Retired.
- Disposed.

Do not allow direct status editing to bypass controlled operational workflows.

Disposed assets must remain available in historical and audit reports.

## 11. Asset requests and approval workflows

Implement a unified request management engine.

Request types must include:

- Asset issue.
- Asset transfer.
- Asset return.
- Asset repair.
- Asset disposal.
- Policy exception.
- Temporary replacement.

Support configurable approval steps based on:

- Request type.
- Branch.
- Department.
- Asset category.
- Authorized role.

Request lifecycle should support:

- Draft.
- Submitted.
- Pending Approval.
- Approved.
- Rejected.
- Returned for Correction.
- Cancelled.
- In Execution.
- Completed.

Record:

- Requester.
- Requested assets or category.
- Justification.
- Submission date.
- Assigned approvers.
- Approval decisions.
- Decision reasons.
- Approval timestamps.
- Supporting documents.
- Execution details.

Approval and execution must be separate actions.

Approving an asset request does not automatically mean the asset has been physically issued.

Prevent self-approval and unauthorized approval.

Provide a centralized approval inbox.

## 12. Asset allocation and custody management

Implement controlled allocation of assets to employees and responsible custodians.

Allocation records must include:

- Asset.
- Employee or custodian.
- Employee ID.
- Department.
- Branch.
- Issue date.
- Expected return date, when applicable.
- Allocation type.
- Issuing officer.
- Related approved request.
- Condition at issue.
- Accessories issued.
- Supporting documents.
- Custodian acknowledgement.

Allocation types may include:

- Individual assignment.
- Shared-use assignment.
- Temporary assignment.
- Replacement assignment.

Maintain complete allocation history.

An individually identified asset must not have multiple active custody allocations.

Shared-use assets must have one accountable custodian.

Use database transactions and concurrency controls to prevent duplicate allocation when multiple users attempt to issue the same asset simultaneously.

## 13. Asset allocation policies and limits

Implement configurable allocation limits.

ICT administrators must be able to configure policies according to:

- Asset category.
- Employee role or job classification.
- Applicable organizational scope.
- Maximum active allocations.
- Effective date.
- Policy version.
- Exception approval requirements.

Example:

An employee may hold only one active laptop across all branches.

When an authorized officer attempts to issue a second laptop:

1. Check all active allocations across the organization.
2. Identify the relevant allocation policy.
3. Block the allocation if the limit would be exceeded.
4. Explain the violation.
5. Allow an exception request where the policy permits it.
6. Require approval before issuance.

Branch restrictions must not prevent the policy engine from checking organization-wide allocation totals.

Use deterministic policy precedence and document how conflicting policies are resolved.

Perform policy validation at both approval and execution stages.

## 14. Policy exception management

Create a dedicated policy exception workflow.

Each exception must record:

- Employee or custodian.
- Applicable allocation policy.
- Asset or asset category.
- Justification.
- Requested by.
- Designated approver.
- Approval decision.
- Effective date.
- Expiry or review date.
- Supporting documents.
- Exception status.

Exception statuses should include:

- Pending.
- Approved.
- Rejected.
- Active.
- Expired.
- Closed.
- Revoked.

Approved exceptions must be limited to their specific authorized scope.

An expired exception must not authorize new allocations.

Existing allocations associated with an expired exception must be flagged for resolution, not silently deleted.

Provide exception monitoring and escalation.

## 15. Temporary asset replacement

Support temporary replacement of faulty, damaged or unavailable assets.

A replacement record must link:

- Original asset.
- Replacement asset.
- Employee.
- Reason for replacement.
- Related repair or incident record.
- Approved exception, where required.
- Replacement issue date.
- Expected return date.
- Final resolution.

Example:

An employee has a laptop that is under repair.

ICT approves a temporary replacement laptop.

The replacement remains linked to the original asset until:

- The original asset is repaired and returned.
- The replacement is returned.
- The replacement becomes a permanently approved assignment.
- Another authorized resolution is completed.

Track outstanding temporary replacements and overdue returns.

Prevent replacement workflows from silently bypassing allocation limits.

## 16. Asset issue and return handover

Every physical issue and return must create a handover record.

The handover record must capture:

- Unique handover reference.
- Asset details.
- Issuing party.
- Receiving party.
- Accessories.
- Condition.
- Photographs, where applicable.
- Date and time.
- Related request.
- Acknowledgement by both parties.
- Remarks.
- Supporting documents.

Support authenticated electronic acknowledgement and authorized recording of signed external handover documents.

Generate printable PDF handover forms.

Do not claim a legally binding digital signature unless an approved signature mechanism has been implemented.

For returns, capture:

- Returned accessories.
- Missing accessories.
- Physical condition.
- Reported faults.
- Damage.
- Return location.
- Receiving officer.

Maintain visibility of outstanding and overdue returns.

Do not mark an allocation as returned until physical receipt is confirmed.

## 17. Asset movement history

Implement a permanent, searchable asset movement history.

Every movement must record:

- Asset ID.
- Source branch.
- Source location.
- Destination branch.
- Destination location.
- Previous custodian.
- New custodian.
- Movement date and time.
- Movement reason.
- Initiator.
- Approver.
- Executing officer.
- Supporting documents.
- Related request or transfer.

Record movements caused by:

- Asset issuance.
- Asset return.
- Internal relocation.
- Branch transfer.
- Custodian reassignment.
- Repair dispatch.
- Repair return.
- Retirement.
- Disposal.

Asset location and custody changes must be executed through domain services that automatically generate movement records.

Do not allow users to rewrite completed movement history.

Corrections must be recorded through authorized corrective events.

## 18. Inter-branch asset transfers

Implement a complete branch-to-branch transfer workflow.

The required transfer stages are:

Requested → Approved → Dispatched → In Transit → Received.

Support additional exception states:

- Rejected.
- Cancelled.
- Partially Received.
- Disputed.

A transfer may contain one or multiple assets.

Record:

- Source branch and location.
- Destination branch and location.
- Dispatch officer.
- Receiving officer.
- Dispatch date.
- Expected arrival date.
- Actual receipt date.
- Condition at dispatch.
- Condition at receipt.
- Dispatch documents.
- Delivery documents.
- Transfer discrepancies.

Business rules:

- Source staff prepare and dispatch the transfer.
- Approved assets become unavailable for conflicting operations.
- Dispatched assets enter in-transit status.
- Destination staff confirm actual receipt and condition.
- Final destination custody changes only after confirmed receipt.
- Missing, damaged or rejected deliveries remain visible for resolution.
- Partial receipts must be tracked per asset.
- Transfers cannot be completed while unresolved items remain.

Implement explicit custody responsibility during transit.

Do not allow source staff to impersonate destination receipt confirmation.

## 19. Acceptable use and asset policies

Create a version-controlled policy management module.

ICT administrators should be able to create and publish policies covering:

- Permitted use of ICT assets.
- Equipment care.
- Software installation.
- External movement.
- Loss reporting.
- Information security responsibilities.
- Asset return obligations.
- Employee accountability.

Policy records must include:

- Policy title.
- Policy content or document.
- Version.
- Effective date.
- Applicable audience.
- Publication status.
- Published by.
- Publication date.

Maintain historical policy versions.

Users must be able to acknowledge applicable policies.

Record:

- Employee.
- Policy version.
- Acknowledgement date and time.
- Acknowledgement method.

Publishing a new version must preserve historical acknowledgement records.

Provide reports showing employees who have not acknowledged applicable policies.

## 20. Maintenance, repairs and warranty management

Implement a complete asset maintenance history.

Support:

- Fault reporting.
- Corrective maintenance.
- Preventive maintenance.
- Internal repairs.
- External service providers.
- Warranty claims.
- Scheduled servicing.

Maintenance records should contain:

- Asset.
- Reported issue.
- Reported by.
- Reported date.
- Diagnostic findings.
- Assigned technician.
- Service provider.
- Repair status.
- Repair cost.
- Currency.
- Warranty claim reference.
- Repair start date.
- Expected completion date.
- Actual completion date.
- Parts replaced, where applicable.
- Supporting documents.
- Completion notes.
- Condition after repair.

Support temporary replacement assets during repairs.

Implement warranty expiry monitoring.

Repair completion must not automatically assign the asset to another employee without authorization.

Maintain maintenance history throughout the asset lifecycle.

## 21. Physical asset verification

Implement physical inventory verification and reconciliation.

Authorized personnel must be able to create verification campaigns covering:

- All assets.
- Selected branches.
- Departments.
- Locations.
- Asset categories.
- Selected custodians.

Verification campaign records should include:

- Campaign reference.
- Scope.
- Assigned verification officers.
- Start date.
- Due date.
- Status.

Create an expected inventory snapshot when a campaign begins.

Allow verification using:

- QR code scanning.
- Barcode scanning.
- Manual asset identification.

Capture:

- Actual physical location.
- Actual custodian.
- Actual condition.
- Verification date and time.
- Verification officer.
- Photographic evidence, where applicable.
- Remarks.

Verification outcomes should include:

- Verified.
- Missing.
- Wrong Location.
- Wrong Custodian.
- Condition Mismatch.
- Unexpected Asset.
- Unable to Verify.

Support duplicate-scan detection.

Display campaign progress and outstanding assets.

Discrepancies must have a documented resolution workflow.

A verification finding must not silently overwrite official custody or location records.

Require authorized approval before correcting discrepancies that affect asset accountability.

## 22. Asset retirement and disposal

Implement controlled retirement and disposal workflows.

Record:

- Asset.
- Retirement or disposal reason.
- Condition.
- Requester.
- Approver.
- Disposal method.
- Effective date.
- Responsible officer.
- Supporting documents.
- Data sanitization evidence for storage-bearing equipment, where applicable.

Retired assets must be unavailable for ordinary issuance.

Disposed assets must not return to active inventory through ordinary editing.

Maintain complete historical records.

Do not implement disposal auctions, sales accounting or payment processing unless separately approved.

## 23. Alerts and notifications

Implement a centralized notification system.

Generate notifications for:

- Pending approvals.
- Overdue approvals, where configured.
- Upcoming asset returns.
- Overdue asset returns.
- Unconfirmed transfers.
- Transfer discrepancies.
- Expiring warranties.
- Scheduled maintenance.
- Overdue maintenance.
- Expiring policy exceptions.
- Expired exceptions.
- Outstanding physical verification.
- Missing assets.
- Outstanding policy acknowledgements.

Support:

- In-app notifications.
- Optional email notifications.
- Configurable reminder intervals.
- Configurable escalation recipients.
- Notification preferences.
- Read and unread status.
- Links to authorized records.

Use scheduled background jobs.

Prevent duplicate notifications and unnecessary repeated escalation.

## 24. Dashboard and analytics

Create a centralized dashboard that respects user permissions and branch access.

Display:

- Total registered assets.
- Assets in store.
- Assigned assets.
- Shared-use assets.
- Assets in transit.
- Assets under repair.
- Lost assets.
- Damaged assets.
- Retired assets.
- Disposed assets.
- Pending requests.
- Pending approvals.
- Outstanding returns.
- Unconfirmed transfers.
- Active allocation exceptions.
- Expiring warranties.
- Upcoming maintenance.
- Physical verification progress.

Provide analytical breakdowns by:

- Branch.
- Department.
- Asset category.
- Lifecycle status.
- Physical condition.
- Custodian.
- Ownership type.

Dashboard cards should link to filtered operational records.

Use the existing chart library if one is available.

Do not introduce multiple competing chart libraries or unnecessary real-time socket infrastructure.

Data should reflect committed transactions when the dashboard is refreshed.

## 25. Reporting module

Create one organized reporting center.

### Asset reports

- Complete Asset Register.
- Asset Register by Branch.
- Asset Register by Department.
- Asset Register by Category.
- Asset Register by Location.
- Asset Status Report.
- Asset Condition Report.
- Asset Ownership Report.

### Custody and allocation reports

- Assets by Employee.
- Assets by Custodian.
- Current Allocations.
- Allocation History.
- Outstanding Returns.
- Overdue Returns.
- Shared Equipment.
- Temporary Replacements.
- Allocation Policy Violations.
- Approved Policy Exceptions.

### Movement reports

- Asset Movement History.
- Internal Movements.
- Branch Transfers.
- Assets in Transit.
- Unconfirmed Receipts.
- Transfer Discrepancies.

### Maintenance reports

- Maintenance History.
- Assets Under Repair.
- Repair Cost Report.
- Upcoming Maintenance.
- Warranty Expiry Report.
- Warranty Claims.

### Verification reports

- Physical Verification Summary.
- Verified Assets.
- Outstanding Verification.
- Missing Assets.
- Location Discrepancies.
- Custodian Discrepancies.
- Condition Discrepancies.
- Discrepancy Resolution History.

### Governance reports

- Approval History.
- Pending Approvals.
- Policy Acknowledgements.
- Policy Exception History.
- Retirement and Disposal History.
- Audit Trail.

Support appropriate date, branch, department, category, employee and status filters.

Support:

- Excel export.
- PDF export.
- Print-friendly views.
- Pagination.
- Search and sorting.

Ensure report totals reconcile with underlying transactional records.

Apply authorization checks to reports and export endpoints.

## 26. Data import and migration

Implement controlled asset data import from CSV and Excel.

Provide downloadable import templates.

Support:

- Asset import.
- Employee import.
- Location import.
- Supplier import.
- Approved initial custody data import.

Import workflow:

1. Upload file.
2. Map columns.
3. Validate records.
4. Detect duplicates.
5. Preview proposed changes.
6. Display errors and warnings.
7. Confirm import.
8. Execute import.
9. Generate import results.

Validate:

- Asset ID uniqueness.
- Required fields.
- Asset categories.
- Employee references.
- Location references.
- Dates.
- Numeric values.
- Currency codes.
- Serial number duplicates.
- Initial allocation conflicts.

Imports must not bypass custody controls or allocation policies.

Maintain import batch history.

Never silently overwrite existing asset records.

Provide error files for failed rows.

Support idempotent import processing where practical.

## 27. Documents and attachments

Create a secure document management layer for attachments associated with:

- Assets.
- Procurement records.
- Invoices.
- Warranty documents.
- Handover records.
- Transfer records.
- Maintenance records.
- Verification evidence.
- Policies.
- Policy exceptions.
- Disposal records.

Implement:

- Private storage.
- Authorized downloads.
- File type validation.
- Configurable upload size limits.
- Malware scanning integration where available.
- Attachment metadata.
- Upload history.
- Secure file access.

Prevent unauthorized access through guessed URLs.

Do not build a separate general-purpose document management system.

## 28. Audit trail and accountability

Implement an append-only application audit trail.

Capture critical activities, including:

- Asset creation.
- Asset modification.
- Allocation.
- Return.
- Movement.
- Transfer.
- Approval.
- Rejection.
- Policy changes.
- Policy acknowledgement.
- Exception approval.
- Maintenance activity.
- Verification.
- Discrepancy resolution.
- Retirement.
- Disposal.
- Permission changes.
- Data imports.
- Sensitive exports.
- Security-related events.

Each audit event should record:

- Actor.
- Action.
- Entity type.
- Entity identifier.
- Timestamp.
- Previous values.
- New values.
- Reason, where applicable.
- Related transaction reference.

Users must not edit or delete audit history through the application.

Protect audit tables with appropriate database and infrastructure permissions.

Do not log passwords, authentication tokens or unnecessary confidential information.

Distinguish business movement history from technical audit logs.

An application-level append-only audit trail must not be represented as tamper-proof against unrestricted infrastructure administrators.

## 29. Security and data protection

Implement security throughout the application.

Requirements:

- HTTPS/TLS.
- Secure password hashing.
- CSRF protection.
- Input validation.
- SQL injection prevention.
- Cross-site scripting prevention.
- Secure session management.
- Authentication rate limiting.
- Server-side authorization.
- Branch-level data isolation.
- Secure attachment access.
- Least-privilege database access.
- Secrets management.
- Dependency security scanning.
- Sensitive data protection.
- Configurable retention policies.

Support configurable identity integration with Microsoft Entra ID or another approved identity provider if requested by WHO.

Do not make external identity integration a prerequisite without stakeholder approval.

Ensure ordinary users cannot bypass business rules using direct API calls, modified requests or direct URLs.

Use synthetic data during development and demonstration.

Do not use WHO branding or real employee records without authorization.

## 30. Backup, restoration and disaster recovery

Implement configurable backup and recovery processes.

Backups must cover:

- Application database.
- Asset records.
- Allocation records.
- Movement history.
- Audit logs.
- Supporting documents.
- Required application configuration.

Support:

- Scheduled automated backups.
- Encrypted backup storage.
- Configurable retention.
- Backup job monitoring.
- Backup failure notifications.
- Restoration documentation.
- Restoration verification.

Provide an actual restoration test in an isolated environment.

Verify that restored database records and attachments are accessible and consistent.

Document recovery time and recovery point objectives for stakeholder approval.

WHO must retain ownership of its operational records and be able to export complete asset data, movement history and associated attachments.

Do not claim successful disaster recovery until restoration has been tested.

## 31. Database architecture

Design a normalized relational database with appropriate constraints, indexes and foreign keys.

Proposed entities include:

### Organization and access

- organizations
- branches
- departments
- locations
- users
- employees
- roles
- permissions
- user_branch_access

### Asset management

- assets
- asset_categories
- asset_specification_definitions
- asset_specification_values
- asset_accessories
- suppliers
- asset_allocations
- asset_handovers
- asset_movements
- asset_transfers
- asset_transfer_items

### Workflow and policies

- requests
- request_items
- approval_workflows
- approval_workflow_versions
- approval_steps
- approval_decisions
- policies
- policy_versions
- policy_acknowledgements
- allocation_rules
- policy_exceptions
- asset_replacements

### Maintenance and verification

- maintenance_records
- maintenance_schedules
- warranty_claims
- verification_campaigns
- verification_items
- verification_findings
- discrepancy_resolutions
- disposal_records

### System operations

- attachments
- notifications
- import_batches
- import_errors
- audit_logs
- backup_job_records
- system_settings

These are proposed logical entities, not a mandatory requirement to create every table exactly as listed.

Inspect existing database conventions and consolidate equivalent entities where appropriate.

Enforce:

- Unique asset IDs.
- Referential integrity.
- One active custody allocation per individual asset.
- Valid status transitions.
- Transactional updates.
- Consistent asset custody and location records.
- Currency precision using decimal types.
- Indexed search and reporting fields.

Use database transactions and appropriate locking when executing allocation, return, transfer and disposal operations.

Do not use floating-point values for monetary amounts.

Store timestamps consistently and display them using the configured organizational time zone.

Avoid destructive deletion of operational records.

## 32. User interface and navigation

Create a professional, clean and responsive enterprise interface.

Use a light theme as the default.

Recommended main navigation:

### Overview

- Dashboard.

### Assets

- Asset Register.
- Asset Categories.
- Asset Labels.

### Operations

- Requests.
- Approvals.
- Allocations.
- Issue and Return.
- Transfers.
- Movement History.

### Maintenance

- Fault Reports.
- Repairs.
- Maintenance Schedules.
- Warranties.

### Verification

- Verification Campaigns.
- Physical Verification.
- Discrepancies.

### Governance

- Asset Policies.
- Allocation Rules.
- Policy Exceptions.
- Policy Acknowledgements.
- Retirement and Disposal.

### Reports

- Reporting Center.

### Administration

- Branches.
- Departments.
- Locations.
- Employees.
- Users.
- Roles and Permissions.
- Suppliers.
- Approval Workflows.
- Notifications.
- Import and Export.
- Audit Trail.
- Backup and Recovery.
- System Settings.

Adjust navigation according to user permissions.

Avoid creating a separate navigation item for every minor database entity.

Each asset details page should provide a consolidated view containing:

- Overview.
- Specifications.
- Current Custody.
- Allocation History.
- Movement History.
- Maintenance.
- Warranty.
- Verification.
- Documents.
- Audit History.

Use consistent tables, forms, filters, validation messages, status indicators and action buttons.

Include global asset search by asset ID, serial number, asset name and custodian.

## 33. Mobile responsiveness and low-bandwidth operations

The WHO RFP specifies a web-based solution.

Prioritize a responsive web application that supports desktop computers, tablets and mobile devices.

Mobile users should be able to:

- Search assets.
- Scan QR codes and barcodes.
- View authorized asset details.
- Submit requests.
- Approve requests where authorized.
- Confirm handovers.
- Confirm transfer receipts.
- Report faults.
- Perform physical verification.
- Capture supporting photographs.

Optimize images and network requests.

Provide clear retry and error handling for interrupted connections.

Native Android and iOS applications are not mandatory for the initial implementation.

Offline verification may be proposed as a future enhancement or separately approved requirement.

Do not allow offline approval or custody changes without a properly designed synchronization and conflict-resolution architecture.

## 34. Mandatory acceptance scenarios

Implement automated tests and documented user acceptance tests for all 20 WHO requirements.

At minimum, verify the following scenarios.

### Scenario 1: Multi-branch access

A central ICT officer can view authorized assets across all branches.

A branch user cannot view or export assets belonging to an unauthorized branch.

### Scenario 2: Unique identification

Register an asset and generate its QR code and barcode.

Reject a duplicate asset ID.

Flag a duplicate serial number for review.

### Scenario 3: Category-specific specifications

Register a laptop and a network switch with different required specifications.

### Scenario 4: Procurement and ownership

Register an owned asset and a rented asset with procurement documents and warranty details.

### Scenario 5: Custody

Issue an asset to an employee and assign another asset to shared use with a named custodian.

### Scenario 6: Allocation limit

Configure a maximum of one active laptop per employee.

Allocate the first laptop successfully.

Attempt to allocate a second laptop from another branch.

Verify that the system blocks the allocation.

### Scenario 7: Approved exception

Submit a justified temporary laptop replacement request.

Obtain authorized approval with an expiry date.

Issue the replacement and link it to the original asset.

Verify that an expired exception cannot authorize a new issue.

### Scenario 8: Separation of duties

Submit an asset request.

Attempt self-approval and verify rejection.

Complete approval using an authorized separate account.

### Scenario 9: Issue and return

Generate issue and return handover records.

Verify accessories, conditions and acknowledgements.

Confirm that outstanding returns remain visible.

### Scenario 10: Movement traceability

Move an asset between locations and custodians.

Verify that all required movement details are permanently recorded.

### Scenario 11: Cross-branch transfer

Request and approve a transfer.

Dispatch the asset.

Verify in-transit status.

Confirm receipt at the destination branch.

Verify final custody and location changes.

Test damaged, missing and rejected deliveries.

### Scenario 12: Lifecycle controls

Attempt to allocate an asset that is under repair, in transit, already assigned or disposed.

Verify rejection.

Test simultaneous allocation attempts.

### Scenario 13: Policy acknowledgement

Publish an acceptable-use policy.

Record employee acknowledgement.

Publish a new version and verify that previous acknowledgement history remains available.

### Scenario 14: Maintenance and warranty

Report a fault, initiate repair, record costs and complete maintenance.

Generate a warranty expiry notification.

### Scenario 15: Physical verification

Create a verification campaign.

Scan assets.

Identify missing assets and location discrepancies.

Resolve findings through authorized workflows.

### Scenario 16: Notifications

Verify pending approval, overdue return, warranty, maintenance, transfer and exception notifications.

Verify configured escalation recipients.

### Scenario 17: Data exchange

Import valid and invalid asset records.

Verify duplicate detection and validation.

Export filtered reports to Excel and PDF.

### Scenario 18: Security and auditing

Attempt unauthorized access through direct endpoints.

Verify that previous and new values are captured.

Confirm that audit history cannot be modified through the application.

### Scenario 19: Backup and restoration

Generate a backup containing database records and documents.

Restore it into an isolated environment.

Verify asset records, movement history and attachments.

### Scenario 20: Complete operational acceptance

Demonstrate end-to-end system operation, including configuration, migration, issuance, policy enforcement, transfers, reporting and restoration.

Provide administrator and end-user documentation.

Maintain evidence for each scenario.

## 35. Testing and quality assurance

Implement:

- Unit tests.
- Integration tests.
- Feature tests.
- Authorization tests.
- Branch isolation tests.
- Approval workflow tests.
- Policy enforcement tests.
- Concurrency tests.
- Import validation tests.
- Reporting reconciliation tests.
- Backup restoration tests.
- Browser workflow tests where practical.

Pay particular attention to:

- Duplicate allocations.
- Simultaneous operations.
- Unauthorized requests.
- Invalid lifecycle transitions.
- Expired exceptions.
- Partial transfer receipts.
- Missing transfer items.
- Historical data integrity.
- Inactive employees.
- Failed imports.
- Interrupted network connections.

Run the relevant test suites before claiming completion.

Do not disable failing tests to achieve a successful build.

## 36. Deployment and configuration

Prepare the application for deployment to an approved hosting environment.

Support:

- Development environment.
- Testing or staging environment.
- Production environment.

Provide:

- Environment configuration template.
- Database migrations.
- Production deployment instructions.
- Queue worker configuration.
- Scheduler configuration.
- HTTPS setup instructions.
- Storage configuration.
- Backup configuration.
- Logging and monitoring.
- Secure administrator initialization.
- Upgrade and rollback procedures.

Do not commit credentials or production secrets to source control.

The deployment location, hosting provider, data residency and enterprise authentication requirements must be confirmed with WHO.

## 37. Implementation phases

Follow the WHO indicative implementation schedule of 8–12 weeks after contract award.

### Phase 1 — Foundation and requirements validation

Weeks 1–2.

- Architecture review.
- Requirements traceability matrix.
- Organization and location structure.
- Authentication.
- RBAC.
- Branch access control.
- Database design.
- Initial application configuration.

### Phase 2 — System development and configuration

Weeks 3–4.

- Asset register.
- Employees and custodians.
- QR and barcode management.
- Requests and approvals.
- Allocations and handovers.
- Movement and transfers.
- Policy enforcement.
- Maintenance.
- Verification.
- Reporting.
- Initial data migration.

Assess delivery feasibility before committing to these milestones; reuse existing verified components where appropriate.

### Phase 3 — Testing and acceptance preparation

Weeks 5–6.

- System integration testing.
- User acceptance testing.
- Security validation.
- Data migration reconciliation.
- Defect resolution.
- Backup restoration testing.

### Phase 4 — Training and documentation

Weeks 7–8.

- Administrator training.
- End-user training.
- User manuals.
- Technical documentation.
- Operational procedures.

### Phase 5 — Production deployment

Weeks 9–10.

- Production environment setup.
- Final approved data migration.
- Configuration validation.
- Go-live.
- Operational monitoring.

### Phase 6 — Post-implementation support

Weeks 11–12.

- Incident resolution.
- Performance monitoring.
- Final corrections.
- Knowledge transfer.
- Final acceptance.

Provide weekly written progress reports and technical reports upon delivery of each milestone.

## 38. Documentation deliverables

Create and maintain:

- Software Requirements Specification.
- System Architecture Document.
- Database ERD.
- Requirements Traceability Matrix.
- API Documentation.
- RBAC Permission Matrix.
- Asset Lifecycle Specification.
- Approval Workflow Specification.
- Security Configuration Guide.
- Administrator Manual.
- End-User Manual.
- Installation and Deployment Guide.
- Data Migration Guide.
- Backup and Restoration Guide.
- Test Plan.
- UAT Test Cases.
- Risk Register.
- Release Notes.
- Final Acceptance Checklist.
- Support and Maintenance Guide.

Documentation must reflect actual implemented functionality.

Do not document planned features as completed capabilities.

## 39. Scope restrictions

Do not implement unrelated enterprise modules such as:

- General accounting.
- Payroll.
- Point of sale.
- Human resource management.
- Full procurement management.
- Sales and invoicing.
- Online payments.
- Fleet GPS tracking.
- IoT equipment monitoring.
- Public asset marketplaces.
- SaaS subscription billing.
- AI-powered features without an approved requirement.

The application is an ICT asset accountability system, not a general ERP.

All 20 WHO minimum requirements belong to the contractual implementation scope.

Do not defer a mandatory requirement into a future phase beyond the agreed acceptance deadline.

## 40. Mandatory implementation sequence

Begin by inspecting the repository and RFP.

Before implementing major changes, produce:

1. Current application assessment.
2. Existing reusable functionality.
3. Requirements gap analysis.
4. Proposed system architecture.
5. Database ERD.
6. Module dependency map.
7. Permission matrix.
8. Workflow and lifecycle diagrams.
9. Requirements traceability matrix.
10. Incremental implementation plan.
11. Risk register and unresolved stakeholder decisions.

Save these documents in the project documentation directory.

Then implement the foundation and operational modules incrementally.

After each implementation stage:

- Run relevant tests.
- Verify authorization.
- Verify database migrations.
- Validate business rules.
- Review user experience.
- Document completed functionality.
- Identify remaining issues.

Preserve existing working functionality.

Do not introduce mock production workflows, placeholder buttons or fake success messages.

Do not claim the system is complete until all mandatory requirements are implemented, tested and demonstrated.

The final result must be a secure, maintainable, independently deployable and production-ready Asset Tracer System that meets the WHO South Sudan Terms of Reference.
