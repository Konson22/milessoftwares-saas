# Asset Tracer — Refine Organizational Structure, Asset Classification and Assignment Management

## 1. Objective

Act as a senior full-stack software engineer, system architect, database engineer and UI/UX designer.

Refine the existing Asset Tracer application to support a centralized organizational account managed by the main branch, with multiple branches, offices, staff members, asset categories, subcategories and controlled asset assignments.

The application must provide a centralized view of all organizational assets while allowing authorized branch users to manage their respective branches.

Preserve all existing functionality and the original 20 WHO Asset Tracer requirements.

Do not rebuild the application or introduce duplicate functionality.

## 2. Mandatory application inspection

Before implementation:

- Inspect the existing application architecture and database schema.
- Review organization, branch, department, location, staff and user management.
- Review asset registration, categories and technical specifications.
- Review existing asset allocation and custody management.
- Review requests, approvals, transfers and movement history.
- Review authentication, roles, permissions and branch-level access.
- Review existing dashboards and reports.
- Identify reusable functionality.
- Identify missing requirements and necessary database migrations.
- Prepare an incremental implementation plan.

Extend existing modules instead of creating competing implementations.

## 3. Organizational hierarchy

Implement the following organizational structure:

```text
Main Account / Headquarters
│
├── Main Branch
│   ├── Offices
│   │   ├── Office Assets
│   │   └── Staff
│   │       └── Staff Assigned Assets
│   └── Stores
│       └── Unallocated Assets
│
├── Branch A
│   ├── Offices
│   │   ├── Office Assets
│   │   └── Staff
│   │       └── Staff Assigned Assets
│   └── Stores
│
└── Branch B
    ├── Offices
    │   ├── Office Assets
    │   └── Staff
    │       └── Staff Assigned Assets
    └── Stores
```

The main account represents headquarters and controls the entire organization.

Maintain one centralized database and one asset register.

Although the main account represents the main branch operationally, maintain separate organization and branch entities in the database.

Each organization must have exactly one designated main branch.

## 4. Main account management

The main account administrator must be able to:

- Manage organization information.
- Create and manage branches.
- Create and manage offices.
- Create and manage departments.
- Create and manage stores.
- Register staff members.
- Create and invite users.
- Assign roles and permissions.
- Manage asset categories and subcategories.
- Register and manage assets.
- Configure asset assignment policies.
- Configure approval workflows.
- Manage asset transfers between branches.
- Monitor maintenance and warranties.
- Conduct organization-wide physical verification.
- View consolidated reports.
- Access authorized audit records.
- Configure system settings.

The main branch must also support its own offices, staff, stores and assets.

## 5. Branch management

Allow the main account to create multiple branches.

Each branch should contain:

- Branch name.
- Branch code.
- Branch type: Main Branch or Regular Branch.
- Branch manager.
- Country.
- State or region.
- City.
- Physical address.
- Telephone number.
- Email address.
- Opening date.
- Description.
- Operational status.

Each branch can have multiple:

- Offices.
- Departments.
- Staff members.
- Stores.
- Assets.
- Authorized users.

Provide a branch profile containing the following tabs:

- Overview.
- Offices.
- Departments.
- Staff.
- Stores.
- Assets.
- Assignments.
- Transfers.
- Maintenance.
- Physical Verification.
- Reports.
- Activity History.

Authorized branch administrators should manage their branch according to their assigned permissions.

Branch users must not access unauthorized branches.

## 6. Department management

Allow administrators to create organizational departments.

Examples:

- Administration.
- Finance.
- ICT.
- Human Resources.
- Procurement.
- Logistics.
- Operations.
- Security.
- Management.

Departments may operate across multiple branches.

Offices and staff members can be associated with departments.

Maintain a distinction between a department as an organizational unit and an office as a physical or operational location.

## 7. Office management

Each branch must support multiple offices.

Office information should include:

- Office name.
- Office code.
- Branch.
- Department, where applicable.
- Office type.
- Building.
- Floor.
- Room number.
- Responsible officer.
- Description.
- Operational status.
- Photographs, where applicable.

Example office types:

- Administrative Office.
- Management Office.
- Finance Office.
- ICT Office.
- Shared Office.
- Meeting Room.
- Conference Room.
- Training Room.
- Server Room.
- Reception.
- Technical Room.
- Other.

Each office must have its own profile displaying:

- Office information.
- Responsible officer.
- Assigned staff.
- Assets directly assigned to the office.
- Staff-assigned assets located in the office.
- Asset condition summary.
- Maintenance history.
- Incoming and outgoing assets.
- Physical verification history.
- Documents.
- Activity history.

Clearly distinguish assets assigned to the office from assets personally assigned to staff members.

Do not double-count assets in office inventory totals.

## 8. Staff management

Implement centralized staff management.

Each staff member should have:

- Employee ID.
- Full name.
- Profile photograph.
- Job title.
- Department.
- Branch.
- Office.
- Supervisor.
- Email address.
- Telephone number.
- Employment start date.
- Employment end date, where applicable.
- Employment status.
- Associated application user account, where applicable.
- Notes.

Support employment statuses such as:

- Active.
- Inactive.
- Suspended.
- On Leave.
- Resigned.
- Terminated.
- Retired.

Staff records must be separate from application user accounts.

A staff member can receive assets without having a login account.

Authorized administrators may invite staff members to access the system.

Each staff profile should display:

- Staff information.
- Current branch and office.
- Currently assigned assets.
- Previously assigned assets.
- Temporary replacement assets.
- Outstanding returns.
- Asset requests.
- Handover records.
- Asset-related incidents.
- Policy acknowledgements.
- Approved allocation exceptions.
- Assignment history.
- Branch and office transfer history.

When staff leave the organization, identify all outstanding assets requiring return.

Prevent new allocations to inactive staff members.

When a staff member changes branch or office, do not automatically change the registered location of assigned assets. Require an authorized movement or reassignment process.

## 9. Asset categories and subcategories

Implement configurable two-level asset classification.

```text
Category
└── Subcategory
    └── Individual Assets
```

Categories and subcategories must be managed centrally by authorized administrators.

Provide initial configurable categories such as:

| Category | Subcategories |
|---|---|
| ICT Equipment | Laptops, Desktops, Servers, Tablets, Monitors |
| Network Equipment | Routers, Switches, Access Points, Firewalls |
| Printing Equipment | Printers, Scanners, Photocopiers |
| Office Furniture | Chairs, Tables, Desks, Cabinets, Shelves |
| Cooling Equipment | Air Conditioners, Refrigerators, Fans |
| Electrical Equipment | UPS, Inverters, Stabilizers |
| Communication Equipment | Mobile Phones, Radios, Satellite Phones |
| Power Equipment | Generators, Solar Panels, Batteries |
| Security Equipment | CCTV Cameras, Access Control Devices |
| Vehicles | Cars, Motorcycles, Trucks |
| Other Equipment | Configurable Subcategories |

These are example categories, not hard-coded restrictions.

Administrators must be able to create, edit and deactivate categories and subcategories.

Each category should include:

- Category name.
- Category code.
- Description.
- Icon.
- Active status.
- Default specification fields.

Each subcategory should include:

- Parent category.
- Subcategory name.
- Subcategory code.
- Description.
- Technical specification fields.
- Applicable allocation policies.
- Applicable maintenance settings.
- Active status.

Do not allow deletion of categories or subcategories referenced by existing asset records.

## 10. Dynamic asset specifications

Allow administrators to define custom specification fields for categories and subcategories.

Subcategories should inherit applicable category-level fields.

Support:

- Text.
- Multiline text.
- Number.
- Decimal.
- Date.
- Boolean.
- Dropdown.
- Multiple selection.
- Measurement units.

Allow administrators to configure required fields, validation rules, default values, options and display order.

Examples:

### Laptop

- Processor.
- RAM.
- Storage capacity.
- Storage type.
- Operating system.
- Screen size.
- MAC address.

### Air conditioner

- Cooling capacity in BTU.
- Power rating.
- Refrigerant type.
- Installation date.
- Maintenance interval.

### Network switch

- Number of ports.
- Port speed.
- MAC address.
- Management IP address.
- PoE capability.
- Firmware version.

### Generator

- Power capacity in KVA.
- Fuel type.
- Engine model.
- Running hours.
- Installation date.
- Maintenance interval.

### Office furniture

- Material.
- Dimensions.
- Color.
- Manufacturer.
- Model.

Use a unified configurable asset specification engine.

Do not create independent asset registration modules for every category.

Preserve historical specification data when field definitions change.

## 11. Asset register

Maintain one centralized asset register for all branches.

Each asset should include:

### Identification

- Unique asset ID.
- Asset name.
- Asset tag.
- Category.
- Subcategory.
- Manufacturer.
- Model.
- Serial number.
- QR code.
- Barcode.
- Description.

### Organizational information

- Organization.
- Accountable branch.
- Department, where applicable.
- Registered physical location.
- Assignment type.
- Assigned office, where applicable.
- Assigned staff member, where applicable.
- Responsible custodian.

### Procurement information

- Supplier.
- Purchase date.
- Purchase cost.
- Currency.
- Invoice reference.
- Purchase order reference.
- Ownership type.
- Warranty start date.
- Warranty expiry date.
- Procurement documents.

### Operational information

- Lifecycle status.
- Physical condition.
- Technical specifications.
- Photographs.
- Supporting documents.
- Registration date.
- Registered by.
- Last verification date.
- Notes.

Maintain unique asset IDs across the entire organization.

Flag duplicate serial numbers for authorized review.

## 12. Asset assignment types

Support three primary assignment types.

### A. Office-assigned assets

Assets assigned directly to an office for shared or operational use.

Examples:

- Office printers.
- Air conditioners.
- Office furniture.
- Meeting room projectors.
- Network equipment.
- Shared computers.
- Refrigerators.
- Televisions.

The office is the assignment target.

A responsible staff member must be identified as the accountable custodian.

The asset must not be counted as personally allocated to that employee.

### B. Staff-assigned assets

Assets assigned directly to individual staff members.

Examples:

- Laptops.
- Mobile phones.
- Tablets.
- Desktop computers.
- Personal work equipment.

The staff member becomes the accountable custodian.

Preserve all existing staff allocation limits, approval requirements and policy exceptions.

### C. Unallocated assets

Assets not currently assigned to an office or staff member.

These may include:

- Newly purchased equipment.
- Returned equipment.
- Spare equipment.
- Replacement equipment.
- Equipment awaiting allocation.

Unallocated assets must have an accountable branch and registered storage location.

## 13. Asset assignment architecture

Separate the following concepts:

- **Ownership:** Who legally owns the asset.
- **Accountable branch:** Which branch is responsible for the asset.
- **Physical location:** Where the asset is currently located.
- **Assignment:** Whether the asset is assigned to an office, staff member or remains unallocated.
- **Custodian:** Who is responsible for safeguarding the asset.
- **Lifecycle status:** The operational state of the asset.
- **Condition:** The physical condition of the asset.

For example:

```text
Asset: HP EliteBook Laptop
Owner: Organization
Branch: Juba Main Branch
Physical Location: Finance Office
Assignment Type: Staff
Assigned Staff: Finance Officer
Status: Assigned
Condition: Good
```

Another example:

```text
Asset: Canon Printer
Owner: Organization
Branch: Juba Main Branch
Physical Location: Finance Office
Assignment Type: Office
Assigned Office: Finance Office
Responsible Custodian: Finance Manager
Status: Shared Use
Condition: Good
```

Implement one unified asset assignment engine.

An asset must not have multiple conflicting active assignments.

Use database transactions, constraints and concurrency controls to prevent double allocation.

## 14. Store management

Allow each branch to have one or multiple stores.

Store information should include:

- Store name.
- Store code.
- Branch.
- Physical location.
- Responsible storekeeper.
- Description.
- Operational status.

Each store profile should display:

- Current assets.
- Available assets.
- Reserved assets.
- Returned assets.
- Damaged assets.
- Spare assets.
- Incoming assets.
- Outgoing assets.
- Movement history.
- Physical verification history.

Support:

- Asset receipt.
- Asset issuance.
- Asset return.
- Store-to-store transfers.
- Store-to-office assignments.
- Store-to-staff assignments.
- Inter-branch transfers.

Stores must use the centralized asset register rather than maintaining a separate inventory system.

## 15. Asset issuance and handover

Extend existing issuance workflows to support office and staff assignments.

Every assignment must capture:

- Asset.
- Assignment type.
- Destination branch.
- Destination office or staff member.
- Responsible custodian.
- Issuing officer.
- Assignment date.
- Expected return date, where applicable.
- Asset condition.
- Accessories.
- Related approved request.
- Issuing party acknowledgement.
- Receiving party acknowledgement.
- Supporting documents.
- Remarks.

Generate printable asset handover forms.

For office assignments, the authorized office custodian acknowledges receipt.

For staff assignments, the assigned employee acknowledges receipt.

Preserve existing approval requirements and separation of duties.

## 16. Asset movement and transfers

Extend the existing asset movement engine to support:

- Store to office.
- Store to staff.
- Store to store.
- Office to office.
- Office to staff.
- Office to store.
- Staff to staff.
- Staff to office.
- Staff to store.
- Branch to branch.
- Asset dispatch for repair.
- Asset return from repair.
- Asset retirement.
- Asset disposal.

Every movement must capture:

- Asset ID.
- Previous branch.
- Destination branch.
- Previous physical location.
- New physical location.
- Previous assignment type.
- New assignment type.
- Previous office.
- New office.
- Previous staff assignee.
- New staff assignee.
- Previous custodian.
- New custodian.
- Asset condition.
- Movement reason.
- Movement date and time.
- Requested by.
- Approved by.
- Executed by.
- Received by.
- Supporting documents.
- Remarks.

Maintain permanent and searchable movement history.

Do not allow direct editing of current location or custody to bypass movement controls.

Distinguish physical relocation from custody reassignment because one may occur without the other.

## 17. Inter-branch transfer workflow

Preserve and refine the existing transfer workflow:

```text
Requested
    ↓
Approved
    ↓
Dispatched
    ↓
In Transit
    ↓
Received
    ↓
Completed
```

Support transfers involving individual or multiple assets.

Transfers may originate from and terminate at authorized stores, offices or staff assignments.

The receiving branch must confirm:

- Actual receipt.
- Asset identity.
- Physical condition.
- Accessories.
- Missing items.
- Damaged items.
- Rejected items.

Do not finalize destination branch custody before confirmed receipt.

Support partial receipts and discrepancy resolution.

Preserve the complete transfer and approval history.

## 18. Asset registration interface

Refine the asset registration form into organized sections:

### Basic information

Asset ID, asset name, category, subcategory, manufacturer, model and serial number.

### Location and assignment

Branch, physical location, assignment type, office, staff member and responsible custodian.

### Technical specifications

Dynamic fields determined by the selected category and subcategory.

### Procurement and warranty

Supplier, purchase date, purchase cost, currency, ownership type, invoice and warranty information.

### Condition and documents

Physical condition, photographs, supporting documents and notes.

Implement dependent dropdowns.

- Selecting a branch filters available offices, stores and staff.
- Selecting an office filters staff associated with that office, where appropriate.
- Selecting a category filters its subcategories.
- Selecting a subcategory loads relevant specification fields.
- Selecting an assignment type displays only applicable assignment fields.

Initial asset assignment must not bypass approval, policy enforcement or handover requirements.

## 19. Asset details page

Create a consolidated asset profile with the following tabs:

- Overview.
- Technical Specifications.
- Location and Assignment.
- Assignment History.
- Movement History.
- Transfers.
- Handover Records.
- Procurement and Ownership.
- Warranty.
- Maintenance.
- Physical Verification.
- Documents.
- Audit History.

The overview should clearly display:

- Asset photograph.
- Asset name.
- Asset ID.
- QR code.
- Category and subcategory.
- Current branch.
- Physical location.
- Assignment type.
- Assigned office or staff member.
- Responsible custodian.
- Lifecycle status.
- Physical condition.
- Warranty status.

Provide authorized actions for:

- Assign Asset.
- Request Transfer.
- Return Asset.
- Report Fault.
- Request Maintenance.
- Verify Asset.
- Print Asset Label.
- Request Retirement.
- Request Disposal.

Display actions according to permissions and lifecycle status.

## 20. Dashboard refinement

### Main account dashboard

Provide consolidated organization-wide statistics:

- Total branches.
- Total offices.
- Total departments.
- Total staff.
- Total assets.
- Assets assigned to offices.
- Assets assigned to staff.
- Unallocated assets.
- Assets in stores.
- Assets in transit.
- Assets under repair.
- Damaged assets.
- Missing assets.
- Retired assets.
- Disposed assets.
- Pending requests.
- Pending approvals.
- Outstanding returns.
- Active policy exceptions.
- Expiring warranties.
- Upcoming maintenance.

Provide analytical breakdowns by:

- Branch.
- Office.
- Department.
- Category.
- Subcategory.
- Assignment type.
- Lifecycle status.
- Physical condition.
- Ownership type.

### Branch dashboard

Display equivalent statistics restricted to the authorized branch.

Dashboard cards should link to relevant filtered records.

Clearly distinguish assignment statistics from lifecycle statistics because an assigned asset may also be under repair.

Do not double-count assets.

## 21. Reporting center

Extend the existing reporting module.

### Organization reports

- Branch Summary.
- Office Summary.
- Department Summary.
- Staff Summary.

### Asset reports

- Complete Asset Register.
- Asset Register by Branch.
- Asset Register by Office.
- Asset Register by Department.
- Assets by Category.
- Assets by Subcategory.
- Asset Condition Report.
- Asset Status Report.
- Asset Ownership Report.
- Asset Acquisition Report.
- Asset Value Report.

### Assignment reports

- Assets Assigned to Offices.
- Assets Assigned to Staff.
- Staff Asset Statement.
- Office Asset Statement.
- Unallocated Assets.
- Store Inventory.
- Custodian Accountability Report.
- Temporary Replacement Assets.
- Outstanding Returns.
- Overdue Returns.

### Movement reports

- Asset Movement History.
- Office-to-Office Movements.
- Staff-to-Staff Reassignments.
- Inter-Branch Transfers.
- Assets in Transit.
- Unconfirmed Transfers.
- Transfer Discrepancies.

### Maintenance reports

- Maintenance History.
- Assets Under Repair.
- Maintenance Cost Report.
- Upcoming Maintenance.
- Expiring Warranties.

### Verification and governance reports

- Physical Verification Summary.
- Missing Assets.
- Location Discrepancies.
- Custodian Discrepancies.
- Allocation Exceptions.
- Policy Acknowledgements.
- Retirement and Disposal.
- Audit Trail.

Support relevant filters, search, sorting, pagination, Excel export, PDF export and printing.

Asset value reports must distinguish currencies and must not add amounts in different currencies without an explicitly configured conversion basis.

## 22. Physical verification

Extend physical verification campaigns to support:

- Entire organization.
- Individual branches.
- Selected offices.
- Selected departments.
- Selected stores.
- Selected staff.
- Asset categories.
- Asset subcategories.

During physical verification, capture and compare:

- Expected branch.
- Actual branch.
- Expected physical location.
- Actual physical location.
- Expected assignment.
- Actual assignment.
- Expected custodian.
- Actual custodian.
- Registered condition.
- Observed condition.
- Verification officer.
- Verification date and time.
- Photographic evidence.
- Remarks.

Verification must support QR codes, barcodes and manual asset ID entry.

Flag discrepancies for authorized resolution.

Physical verification must not silently overwrite official assignment, custody or location records.

## 23. Users, roles and permissions

Support configurable roles such as:

- Main Account Administrator.
- Central Asset Manager.
- Central ICT Officer.
- Branch Administrator.
- Branch Asset Officer.
- Office Manager.
- Storekeeper.
- Approver.
- Maintenance Officer.
- Verification Officer.
- Staff Member.
- Auditor.
- Read-only User.

These are initial role templates, not hard-coded authorization rules.

Administrators must be able to configure granular permissions and organizational access scopes.

Main account users may receive organization-wide access.

Branch users should receive access to authorized branches.

Office-level users should receive access to permitted offices.

Staff members should be able to view their own assigned assets and perform authorized requests and acknowledgements.

Auditors should have appropriate read-only access.

Enforce authorization at the backend for pages, API endpoints, reports, exports and documents.

Preserve separation of duties. Requesters must not approve their own requests.

## 24. Updated application navigation

Restructure the navigation into organized functional modules.

### Overview

- Dashboard.

### Organization

- Branches.
- Departments.
- Offices.
- Staff.
- Stores.

### Assets

- Asset Register.
- Categories and Subcategories.
- Asset Assignments.
- Asset Labels.

### Operations

- Requests.
- Approvals.
- Issue and Return.
- Asset Transfers.
- Movement History.

### Maintenance

- Fault Reports.
- Repairs.
- Maintenance Schedules.
- Warranties.

### Physical Verification

- Verification Campaigns.
- Discrepancies.
- Missing Assets.

### Governance

- Asset Policies.
- Allocation Rules.
- Policy Exceptions.
- Policy Acknowledgements.
- Retirement and Disposal.

### Reports

- Reporting Center.

### Administration

- Users.
- Roles and Permissions.
- Approval Workflows.
- Suppliers.
- Notifications.
- Import and Export.
- Audit Trail.
- Backup and Recovery.
- System Settings.

Avoid duplicating existing navigation pages.

Adjust the navigation according to user permissions.

## 25. Database architecture and migrations

Inspect the existing database and extend equivalent entities where possible.

Review entities representing:

- Organizations.
- Branches.
- Departments.
- Locations.
- Offices.
- Stores.
- Staff.
- Staff organizational assignments.
- Users.
- Roles.
- Permissions.
- User branch access.
- Asset categories.
- Asset subcategories.
- Asset specification definitions.
- Asset specification values.
- Assets.
- Asset assignments.
- Asset handovers.
- Asset movements.
- Asset transfers.
- Transfer items.
- Requests.
- Approval decisions.
- Maintenance records.
- Verification records.
- Attachments.
- Audit logs.

These are logical entities, not mandatory separate tables.

Consider a unified hierarchical location model for offices, stores, buildings and rooms.

Avoid conflicting duplicate representations of asset locations.

Ensure:

- Exactly one designated main branch per organization.
- Unique asset IDs within the organization.
- Valid category and subcategory relationships.
- Valid branch, office and staff relationships.
- One authoritative active assignment per asset.
- One authoritative registered physical location.
- Historical assignment and movement preservation.
- Appropriate indexes and foreign keys.
- Transactional assignment and transfer operations.
- Organization-level and branch-level data isolation.

Implement safe, backward-compatible migrations.

Do not reset the database, delete existing operational data or destroy historical records.

## 26. Preserve existing WHO requirements

The updated organizational structure must preserve all existing WHO Asset Tracer requirements, including:

1. Multiple branch management.
2. Unique asset identification.
3. Asset details and specifications.
4. Procurement and ownership records.
5. User and custodian records.
6. Asset allocation limits.
7. Policy exceptions.
8. Requests and approvals.
9. Issue and return confirmation.
10. Asset movement logs.
11. Branch transfer tracking.
12. Asset lifecycle management.
13. Acceptable use policies.
14. Maintenance and warranty management.
15. Physical verification.
16. Alerts and notifications.
17. Reports and data exchange.
18. Security and audit trail.
19. Data protection and continuity.
20. Implementation and acceptance.

The organizational changes must extend these requirements rather than replace them.

## 27. Testing and acceptance criteria

Implement automated tests and verify that:

- The main account can create and manage branches.
- Only one branch is designated as the main branch.
- Each branch can contain multiple offices and stores.
- Staff can be assigned to branches, departments and offices.
- Categories can contain multiple subcategories.
- Subcategories support configurable technical specifications.
- Assets can be assigned directly to offices.
- Assets can be assigned directly to staff.
- Office-assigned assets have accountable custodians.
- Office custody does not incorrectly count toward personal allocation limits.
- Unallocated assets can be held in stores.
- Assets cannot have conflicting active assignments.
- Simultaneous allocation attempts cannot double-assign an asset.
- Allocation limits remain effective across branches.
- Staff relocation does not automatically relocate assets.
- Asset movements preserve complete historical information.
- Inter-branch transfers require destination receipt confirmation.
- Unauthorized branch access is blocked.
- Physical verification identifies assignment and location discrepancies.
- Dashboard and report totals reconcile with the asset register.
- Historical records remain accessible.
- Existing WHO acceptance tests continue to pass.

Run all relevant test suites and resolve regressions.

## 28. Scope restrictions

Do not expand this application into a general ERP.

Do not introduce unrelated modules such as:

- Payroll.
- Recruitment.
- Full HR management.
- Accounting and general ledger.
- Procurement tender management.
- Sales and invoicing.
- Rental payments.
- Fleet GPS tracking.
- Fuel management.
- Subscription billing.

Staff management exists primarily to support organizational structure, custody and asset accountability.

The system may register assets of different categories without implementing specialized operational systems for each category.

## 29. Implementation sequence

Implement incrementally in the following order:

### Phase 1 — Organizational foundation

- Main account.
- Main branch.
- Branches.
- Departments.
- Offices.
- Stores.
- Staff.
- Organizational access permissions.

### Phase 2 — Asset classification

- Categories.
- Subcategories.
- Dynamic specifications.
- Asset registration improvements.
- Asset profile improvements.

### Phase 3 — Asset assignments and custody

- Office assignments.
- Staff assignments.
- Unallocated assets.
- Responsible custodians.
- Allocation policy integration.
- Handovers.
- Returns.

### Phase 4 — Movement and operational workflows

- Office movements.
- Staff reassignments.
- Store transfers.
- Branch transfers.
- Approval integration.
- Movement history.

### Phase 5 — Reporting and verification

- Main account dashboard.
- Branch dashboard.
- Office profiles.
- Staff asset statements.
- Reporting center.
- Physical verification.
- Discrepancy management.

### Phase 6 — Quality assurance

- Data migration validation.
- Security testing.
- Authorization testing.
- Business rule testing.
- Reporting reconciliation.
- Regression testing.
- Documentation updates.
- WHO requirements compliance verification.

## 30. Final implementation instructions

Inspect the existing application before making changes.

Reuse working components and preserve established architectural conventions.

Do not create duplicate modules, duplicate asset registers, independent branch databases or competing assignment engines.

Implement all required database migrations, backend services, validation, authorization, frontend interfaces and automated tests.

Update the database ERD, technical documentation, user documentation and WHO requirements traceability matrix.

Do not stop after producing an implementation plan. Proceed with implementation incrementally and verify the results.

The final application must provide:

- One centralized main account.
- One designated main branch.
- Multiple branches.
- Multiple offices per branch.
- Staff associated with branches and offices.
- Configurable asset categories and subcategories.
- Office-assigned assets.
- Staff-assigned assets.
- Unallocated assets.
- Centralized asset custody and accountability.
- Complete asset movement history.
- Controlled branch transfers.
- Centralized reporting and administration.

Maintain one centralized asset register, one unified assignment engine, one movement history and one approval engine throughout the application.
