# Testing checklist

Automated: `php artisan test` (73 tests, PostgreSQL). Manual demonstration script below, in a
workspace filled by `php artisan booking:demo-data <workspace>`. The demo people cannot sign
in: give real accounts roles on the workspace's access page. Below, admin@ is an account with
the Administrator role, manager@ a Hall Manager who manages both halls (People page), staff@
and peter.wani@ two Staff accounts (staff@ authorized for automatic approval in the Executive
Meeting Room), guest@ a Guest.

| # | Scenario | Steps | Expected |
|---|---|---|---|
| 1 | Staff checks availability | staff@ → Meeting Halls; Calendar → All halls | live status per hall; free slots visible |
| 2 | Manual approval | staff@ books Main Conference Hall → manager@ Approvals → Approve | staff notified; booking Approved; history and audit show both steps |
| 3 | Automatic approval | staff@ books Executive Meeting Room (≤ 4 h) | approved at once ("Automatic") |
| 4 | Double booking refused | peter.wani@ requests the same EMR time | refused with alternatives; nothing saved |
| 5 | Adjacent booking allowed | book 10:00–11:00 right after a 09:00–10:00 meeting | accepted |
| 6 | Capacity and hours | 60 people in MCH; 19:00 start | refused with the reason |
| 7 | Maintenance block | manager@ → MCH → Block period over an approved meeting | listed; only cancelled if ticked; organizer notified |
| 8 | Recurring with conflict | weekly series over a booked date | series refused, the date shown; Exclude → series booked |
| 9 | Modify approved booking | change time of an approved MCH booking | back to Pending, managers notified |
| 10 | Cancel | organizer cancels; manager cancels someone else's (reason required) | hall free again; notifications |
| 11 | Reports | admin@ → Reports → each type → PDF and Excel | figures match the lists; export in audit trail |
| 12 | Permissions | staff@ opens /booking/people, /booking/audit, /booking/settings | 403 |
| 13 | Audit trail | admin@ → Audit Trail, filter by booking | every change with old/new values and IP |
| 14 | Settings | change buffer to 15 min | next adjacent booking refused until 15 min after |
| 15 | Remove access | owner removes peter.wani@'s Booking access in Central | refused within a minute; bookings kept |
| 16 | Guest | guest@ opens Booking | calendar only, occupancy only |
| 17 | Responsive | open calendar and booking form on a phone width | usable; tables scroll sideways |
