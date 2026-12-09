<?php

/*
|--------------------------------------------------------------------------
| Miles Booking: permissions
|--------------------------------------------------------------------------
|
| Permissions are fixed by the code (each one guards real routes and
| policies). The platform catalog (platform/catalog.json) publishes each as
| booking.<key>, with the roles that bundle them; the workspace gives the
| roles. Keep both lists in step (tests/Feature/CatalogTest.php).
|
*/

return [

    'permissions' => [
        'Overview' => [
            'dashboard.view' => 'View the dashboard',
            'calendar.view' => 'View the booking calendar (booking details follow booking visibility)',
        ],
        'Bookings' => [
            'bookings.create' => 'Create booking requests',
            'bookings.view_all' => 'See every booking in full, including confidential details',
            'bookings.manage_all' => 'Modify, cancel and complete any booking',
            'bookings.auto_approve' => 'Bookings are approved automatically where resources allow authorized people',
        ],
        'Approvals' => [
            'approvals.manage' => 'Approve and reject requests for the resources they manage',
            'approvals.manage_all' => 'Approve and reject requests for every resource',
        ],
        'Resources' => [
            'resources.manage' => 'Create and configure every resource and resource type',
            'resources.manage_assigned' => 'Configure the resources they manage (details, hours, rules, photos)',
            'blocks.manage' => 'Block resources they manage (or every resource with "Create and configure every resource")',
            'departments.manage' => 'Manage departments and units',
        ],
        'Management' => [
            'people.manage' => "Set people's department, phone and job title in Booking",
            'reports.view_own' => 'Reports on their own bookings',
            'reports.view' => 'Reports for the resources they manage',
            'reports.view_all' => 'Reports for every resource, department and user',
            'audit.view' => 'Review the audit trail',
        ],
        'System' => [
            'settings.manage' => 'Configure system settings',
        ],
    ],

    /*
     | Upper bounds the Settings page cannot exceed, so a mistyped value never
     | expands a series into thousands of rows.
     */
    'hard_limits' => [
        'recurrence_occurrences' => 365,
        'report_rows' => 5000,
    ],

];
