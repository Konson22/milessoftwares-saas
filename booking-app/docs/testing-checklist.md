# Testing checklist

Automated: `php artisan test` (PostgreSQL). Manual demonstration script below, in a
workspace filled by `php artisan booking:demo-data <workspace>`. The demo people cannot sign
in: give real accounts roles on the workspace's access page. Below, admin@ is an account with
the Administrator role, manager@ a Resource Manager who manages both rooms (People page), staff@
and peter.wani@ two Staff accounts (staff@ authorized for automatic approval in the Executive
Meeting Room), guest@ a Guest.

| # | Scenario | Steps | Expected |
|---|---|---|---|
| 1 | Staff checks availability | staff@ → Resources; Calendar → Schedule | live status per resource; free slots visible |
| 2 | Manual approval | staff@ books Main Conference Hall → manager@ Approvals → Approve | staff notified; booking Approved; history and audit show both steps |
| 3 | Automatic approval | staff@ books Executive Meeting Room (≤ 4 h) | approved at once ("Automatic") |
| 4 | Double booking refused | peter.wani@ requests the same EMR time | refused with alternatives; nothing saved |
| 5 | Adjacent booking allowed | book 10:00–11:00 right after a 09:00–10:00 meeting | accepted |
| 6 | Capacity and hours | 60 people in MCH; 19:00 start | refused with the reason |
| 7 | Maintenance block | manager@ → MCH → Block period over an approved meeting | listed; only cancelled if ticked; organizer notified |
| 8 | Recurring with conflict | weekly series over a booked date | series refused, the date shown; Exclude → series booked |
| 9 | Modify approved booking | change time of an approved MCH booking | back to Pending, managers notified |
| 10 | Cancel | organizer cancels; manager cancels someone else's (reason required) | room free again; notifications |
| 11 | Reports | admin@ → Reports → each type → PDF and Excel | figures match the lists; export in audit trail |
| 12 | Permissions | staff@ opens /booking/people, /booking/audit, /booking/settings | 403 |
| 13 | Audit trail | admin@ → Audit Trail, filter by booking | every change with old/new values and IP |
| 14 | Settings | change buffer to 15 min | next adjacent booking refused until 15 min after |
| 15 | Remove access | owner removes peter.wani@'s Booking access in Central | refused within a minute; bookings kept |
| 16 | Guest | guest@ opens Booking | calendar only, occupancy only |
| 17 | Responsive | open calendar and booking form on a phone width | usable; tables scroll sideways |
| 18 | Stock of units | book 3 of the 4 projectors, then 2 more for the same time | second refused: not enough free |
| 19 | Several resources | staff@ books a room and a vehicle with different managers | pending until both approve; one refusal refuses it all |
| 20 | Multi-day loan | book a vehicle from one day to a later one | accepted if its longest duration allows; unavailable in between |
| 21 | Calendar link | Profile → make the link → Google Calendar → From URL | bookings appear; after "make a new link" the old one answers 404 |
