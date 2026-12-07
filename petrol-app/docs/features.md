# Petrol Station features

Fuel operations for one Miles workspace, served at `{workspace}/petrol`. Sign-in, companies, branches, roles and billing stay on the platform. This app keeps the station's own database: tanks, pumps, shifts, sales, purchases and cash.

Code `petrol`. Catalog version `1.5.0`. Dev port **8900**. The phone, tablet, and POS app (`petrol-mobile-app`) reads the same pages at `{workspace}/petrol/api/v1/app/<path>`. What it can do on its own is in [Mobile app](#mobile-app).

Company-wide pages (Home is per station; Stations, Staff, Inventory, and the operations dashboard) do not require a station to be selected. Everything else is the station currently open.

## Dashboard

**Home** shows the open shift, today's posted sales, tanks at or below the station's low-stock threshold, shifts waiting for approval, and credit still owed. A branch that is not a station yet can be set up from here.

**Operations dashboard** is company-wide, for the branches the member may report on. Totals are in the workspace currency. It covers sales against the previous period, litres, profit, stock quantity and value, cash and credit, approved shortages and overages, tank variance, open shifts, and shifts waiting for approval. It also lists each station, product mix, payment mix, who is on duty, and alerts. A loss-control section shows, for the period, litres metered against litres accounted for and their value at the price in force, drawer shortages and overages per currency, open tank and delivery differences, pending cancellations and drawer expenses, critical and warning exceptions, refused phone sales, phones holding unsent items, and approved shifts not yet reconciled. Cash taken to the office is not added to sales. An open shift that has not been approved is not a shortage.

## Management

**Stations** lists every station the member can see, with the same company figures as the dashboard.

**Staff** lists attendants across stations. A manager can add and change them. The plan caps attendants only when it includes `petrol.attendants`.

**Inventory** is the company view of fuel in tanks and non-fuel stock in stores.

## Operations

**Sales** record litres (or an amount) against a nozzle on the open shift. Payments must add up to the price. Methods are cash, mobile money, bank transfer, and credit. The same idempotency key never posts twice. A sale cannot take the tank below zero. A sale is priced at the moment it happened, using the price and exchange rate in force then.

**Cancelling a sale** is a request with a type, decided by a second person who is neither the requester nor the seller. *Not dispensed*, *recorded twice* and *fuel put back in the tank* return the litres to stock. *Refund* and *recorded wrongly* do not: the fuel left through the meter, so stock stays down and Finance receives a stock write-off for its cost. Either way the cash or credit is reversed. A sale on an approved shift cannot be cancelled, a shift cannot be approved while a cancellation waits, and more cancellations on one shift than the station's tolerance raise an exception. A sale paid with more than one non-credit method cannot be cancelled here, because Finance refunds one method. Cash plus credit can be; the refund is the cash portion.

**Shifts** open with a cash float, take nozzle assignments, and close through submit, review, approve, reject, or reopen. Statuses are open, closing submitted, under review, approved, and rejected. The person who submitted the closing cannot approve it. A shift's opening meter is the nozzle's last closing (or an approved meter replacement). A different opening is accepted but raises a critical *meter gap*. Meter readings can be corrected before approval. The original reading, who corrected it and when are kept, and the person who corrected a reading on a shift cannot approve that shift.

Approving a shift is **operational closure**: the drawer is counted and the shift is locked. A shift is **reconciled** only when every exception on it is resolved or its difference accepted; until then it shows as *closed, not yet reconciled*. Approval waits while a sale cancellation on the shift is still undecided. A waiting expense no longer holds it up: approving an expense moves no cash, paying it does.

**Assignments** put an attendant on a nozzle for a span of time. Closing an assignment does not close the station shift and does not move that attendant's cash. An attendant can be sent on a break and brought back, reassigned, or marked as departed.

**Readings** are the opening and closing meter readings for the shift.

**The attendant's bag.** An attendant sells at the pump and keeps the cash in their bag. Each shift has a **cashier on duty**: whoever opened it, until another cashier takes the desk. Taking the desk is a count: the incoming cashier counts every currency in the drawer, and any difference from what it should hold is charged to the outgoing cashier (posted to their session and raised as a *cashier handover difference* exception), so the incoming cashier starts from what they counted. Each person's time at the desk is a **cashier session**; the cash desk lists them with opening, money in and out, should hold, counted and difference per currency. When the bag is full, or whenever they choose, the attendant hands the cash to the cashier on duty from *My cash* (phone or web). The cashier counts it on the **cash desk**, and what they count is what enters the drawer. A count lower than declared is kept as a disputed hand-in with a *cash dispute* exception, and the difference stays with the attendant. The attendant goes back to the pump and repeats this until the end of the shift. At closing, what is left in each bag is counted per pump assignment, as before.

Per attendant and per currency the system shows cash sold, handed in, waiting to be counted, counted short, and still in the bag. The station's bag limit (Settings → Tolerances, per currency, blank = no limit) marks a bag as full, warns the attendant on the sell screen, and flags them on the cash desk. A shift cannot be submitted while a hand-in waits to be counted. Cash still not accounted for after closing raises a critical *attendant cash held* exception per attendant and currency. Hand-ins need the connection: the phone never queues them. For an attendant without a phone, the cashier on duty records the hand-in on the cash desk and counts it in the same step; it is marked *recorded by the cashier*, a slip can be printed for both to sign, and the attendant may confirm it later from My cash. Dollars handed in for fuel priced in shillings can be marked as settling: they stay dollars in the drawer, but count toward what the attendant owes in shillings at the station rate in force when counted (nobody types a rate).

**Hand-in records** (Finance → Hand-in records, for cashiers and anyone with the cash report) keep the cashier's record of any business day after its shifts close: per attendant the cash taken at the pump, number of hand-ins, handed in, counted at closing, short and still held, with totals per currency; then every hand-in with its time, shift, who received it, brought and counted amounts and status. Day before/after, a date picker, and Print.

**Staff.** Station staff are the people placed at the station (attendants, cashiers, supervisors, guards and so on), each with a position and optional pay terms: monthly or daily, a rate and a currency.

- **Attendance** is a register per day: present, late, absent, leave or off, with a note. One mark per person per day; marking again changes it, and every change is audited. Days that have not come cannot be marked. Each person's month shows the count of each status and the days they worked a pump according to the shift records.
- **Advances** are recorded (amount, currency, reason, from the drawer or by bank) and paid only when a second person approves. Neither the person who recorded it nor the person receiving it may approve. From the drawer, the cash leaves the open shift's drawer in that currency, and only if the drawer holds it. Finance receives a cash movement.
- **Pay** is prepared for a period. Gross defaults to the pay terms: the monthly rate, or the daily rate times the days marked present or late. Advances still owed in that currency are taken off, oldest first, and other deductions can be entered. Net is paid on approval, with the same rules as advances. The same days cannot be paid twice.

**Reconciliation** compares metered litres with what was sold, tested and cancelled with fuel returned, nozzle by nozzle, and the cash the shift should hold with the cash it has, currency by currency (SSP and USD are never added together). On submit and again on approval, a nozzle outside the station's tolerance raises a critical *metered vs sold* exception, a drawer difference raises a *cash count* exception, and a phone that still holds unsent sales raises *phone items unsent*. The figures are derived from the rows, then copied onto the shift when it is approved.

**Source of truth.** Book stock is the stock movement ledger: sales, deliveries, tests, transfers and posted dip adjustments each move it exactly once. Meters and dips are evidence, reconciled against the ledger; they never post stock themselves. (Earlier versions stored a per-station "inventory mode" setting that was never used; it has been removed.)

**Handovers** pass a nozzle from one attendant to the next: requested, verified by the incoming attendant, then approved or rejected.

**Exceptions** are the one register of differences: metered vs sold, meter gaps, tank dips, deliveries, cash counts, disputed handovers, bank shortfalls, sale cancellations, phone sales refused, and phone clocks. Each records what was expected, what was found, the difference, the shift or the station (when no shift was open), the attendant, nozzle or tank where known, and when it was detected. The system raises one exception per difference and updates it rather than raising it again. An exception describes a difference to explain, not a finding about a person. They move through open, under review, resolved, *difference accepted*, and closed, and a settled one can be reopened. Accepting a difference needs a person other than the one who recorded it, submitted the shift, or the attendant concerned. Severity is warning or critical.

**Tolerances** (Settings → Tolerances) set how large a difference is accepted before it becomes an exception: litres and a percentage for fuel, dips and deliveries, the meter gap, the drawer difference per currency, and the number of sale cancellations per shift. Only the owner or an organisation-wide manager can change them, and every change is audited.

**Service bay** is non-fuel work. A supervisor sets up bays and priced services. A technician records the vehicle, opens a work order, adds labour and parts, issues a part from the store (once), advances the job, and takes payment. A part on an estimate does not leave the store until it is issued. Job statuses are open, in progress, completed, invoiced, closed, and cancelled.

## Fuel

**Products** are the fuel grades, with the selling price for the station. A new price does not rewrite sales already recorded.

**Tanks** hold one grade. A tank is underground or aboveground, and active, out of service, or in maintenance. Opening stock is posted once, under a row lock, with the movement ledger. A dip (volume, dipstick, or gauge) stores the book quantity beside the physical quantity and does not itself change stock. A second person verifies it. An approved difference can then be posted as an adjustment, with a reason. The adjustment is the difference found at the dip, not a recount against today's book, so sales or deliveries since the dip do not change it. Posting is idempotent, a dip older than a posted one is refused as stale, and a dip outside tolerance raises a *tank dip* exception. Water found in a tank can be cleared after verification. Depth-to-volume charts convert a dip to litres, piecewise between the points the station supplied. A new chart version leaves older measurements unchanged.

**Deliveries** are the only way fuel is received, on the web, against a purchase order, or from the phone. Receiving starts with a dip before unloading (the book at that moment is kept). Completing it records the dip after; the accepted quantity defaults to what the dips show, adjusted for sales during unloading. Accepting a different quantity beyond tolerance needs a reason and raises a critical exception, and a delivery that could not be dipped needs a reason and is flagged *not measured*. A shortfall against the supplier's declared quantity raises *delivery shortage*. Stock and the supplier bill are posted only when a second person, who neither received nor measured it, approves. A note is required when the delivery is flagged. A delivery can also be rejected, and then nothing is posted. Tank capacity is checked at start and again at approval.

**Drawer expenses** follow the spending limits (Expenses → Spending limits, per currency, for every station or one; set by the owner or an organisation-wide manager). Within the cashier's own limit per expense, and while their self-authorised total for the day stays within the daily limit, the expense is self-authorised and paid from the drawer at once. Above it, someone else with *approve expenses* decides it: a branch manager up to the manager limit, the owner or an organisation-wide approver above that. Nobody approves their own expense. The approver may approve less, refuse, or ask a question the requester answers. Approval moves no cash; the cashier then pays it from the open shift's drawer, once, and only if the drawer holds that amount in that currency (dollar expenses are paid from the dollar drawer). A paid expense is never refused afterwards: someone other than the payer reverses it, the cash goes back into the drawer, and the original stays on record. Categories marked *always needs approval* skip the cashier limit. Self-authorised expenses by one person on the same category or payee within a day, together above the limit for one expense, raise an *expense split* warning. With no limits set, every drawer expense needs a second person. The policy can require a receipt (photo or PDF) or a reason for having none.

**Calibration** is pump proving. A test draw is recorded, approved, and returned to the tank. Test fuel is a stock movement, never a customer sale. Returning it posts one addition. Equipment events cover meter replacement, reset, rollover, and calibration.

**Pumps** group nozzles. Each nozzle draws from one tank and can be active or out of service. A pump can be active, in maintenance, or out of service.

**Transfers** move fuel or store stock between stations of the same company. The path is requested, approved, dispatched, received, and completed. Stock moves on dispatch and on receipt, each exactly once. Litres still on the road are the dispatched quantity that has not been received.

## Business

**Attendants** belong to a station. The same person can be listed from the company Staff page.

**Customers** are individual, corporate, NGO, government, or fleet. Credit sales increase what they owe; a payment reduces it. The balance is the sum of the ledger. Collecting a payment needs an open shift and a payment method Finance recognises.

**Suppliers, purchases, and receipts.** An order is ordered, partial, received, or cancelled. Receiving posts the measured litres into the tank and tells Finance a bill arrived. A payment recorded here is operational: Finance still shows the payable until someone pays it there.

**Store** is non-fuel stock (parts, lubricants, shop goods). Balances change only through a movement, and a movement key cannot post twice. Movements are receive, issue, adjust, count, and transfer in or out.

## Finance

**Expenses** are paid from the drawer or the bank. The petty box is closed (2026-12-07): small expenses are the cashier's own, within the spending limit; old petty records stay. Categories are recurring or one-off, and creating a category is an organisation permission. A schedule (daily, weekly, monthly, quarterly, yearly) is not itself an expense. Generating it posts one unpaid bank expense per due date. A missed run catches up one date at a time. A schedule can be paused, resumed, or ended. An expense paid from the drawer is sent to Finance. 

**Cash** is physical custody: attendant, shift drawer, safe, and bank.

- The drawer records the float, sales, voids, expenses, customer payments, supplier payments, and (before 2026-12-07) petty movements.
- **Cash between shifts.** What the closing count finds in the drawer is carried to the next opening, per currency. The next opener counts it in as the float; a difference raises a *carry difference* exception (critical when short). Reopening a refused shift cancels its carry; submitting it again carries the new count. Carried cash counts as cashier custody on the dashboard.
- A shift cannot be submitted while cash sent from the drawer (to the safe, or a payout) waits for confirmation, and a closed shift's drawer is never changed afterwards.
- **Reversals.** A confirmed hand-in, drawer-to-safe, safe-to-safe transfer or payout can be reversed by someone other than the sender and the receiver, with a reason, while its shift is open; the cash moves back once and the original stays on record. A bank confirmation entered by mistake can be undone (the deposit is in transit again).
- **Refused deposits.** A deposit refused after it left the safe stays in transit until the safe custodian counts the cash back in; less than left raises a critical *deposit not returned* exception.
- An attendant submits a remittance. Someone else confirms or rejects it. Pending cash stays with the sender. A confirmed handover is not a sale.
- Safes can be opened, received into, and moved between. Payouts and approved adjustments are separate.
- A bank deposit is drafted, prepared, submitted, then confirmed or rejected.
- A cash count reconciles what is in hand. An approved shift closing tells Finance the cash that was counted.

**Finance overview** is the station's own period view: sales, cost, expenses, profit, receipts, and approved shifts. It is not the Finance application. The note on the page is the supplier-payment limit above.

## Reports and audit

**Cashier report** (Cash desk → Cashier report): for one business date, each cashier session per currency (opening, hand-ins, sales at the desk, expenses, to safe, payouts, adjustments, should hold, counted, difference) and the expenses paid from the drawer, on screen, as PDF or as CSV for Excel.

**Reports** cover a date range at one station: posted sales and litres, fuel cost, expenses, staff pay, profit, sales by nozzle and by attendant, receipts, cash differences on approved shifts, and tanks with the low-stock flag.

- **Expenses and staff costs**, per currency: expenses spent (approved, or recorded before approvals existed), the part paid from the drawer, staff pay by the period it covers, advances given, claims still waiting, and refused claims. Expenses are also listed by category. Profit counts only expenses spent and staff pay in the workspace currency; claims waiting or refused, advances, and other currencies are left out of it. (Before 1.7.0 the expense total also counted refused claims and added other currencies to SSP.)
- **Attendants' cash**, per attendant and currency: cash sold, handed in, counted at closing, counted short, and not accounted for. The same table is on each shift's page.

**Audit** is an append-only history of stock and money in the station database. The platform keeps its own audit log.

## Settings

**Station** covers the station code, hours, whether it is active, the low-stock percent, and how cash is collected (attendant, cashier, or both). Shift schedules and payment methods are set here. The plan caps stations only when it includes `petrol.stations`.

Exactly one station in a company is the Main Branch. The branch row stays in Miles Central. The flag does not grant access, and it does not move tanks, shifts, or sales off the branch that recorded them.

**Currencies.** SSP and USD are created when the company catalog is first read. Further currencies are managed at organisation level. A station that has not chosen yet accepts every active company currency. Enabling a currency at a station is a separate permission.

**Exchange rates** are per station. A new rate closes the previous one. It does not rewrite sales or expenses that already copied a rate. Amounts sent to Finance are converted into the home currency with that rate.

## Who can do what

Four roles (catalog 1.9.1). All are delegable.

| Role | Scope | What they do |
| --- | --- | --- |
| Admin | Organisation only | Every permission at every station. |
| Branch manager | Branch only | Everything at their station: sales and voids, shifts and approvals, pumps, tanks and stock, receiving, prices, cash and safes, purchases and supplier payments, staff (attendance, pay, advances and approving them), settings and reports. Not the company-wide currency list or expense categories. |
| Branch cashier | Branch only | Runs the cash desk: sells, opens and closes shifts, records meter readings, counts and confirms or refuses hand-ins, moves cash to the safe, banks it and reconciles, records and pays expenses (within their spending limit alone, above it once approved), marks attendance, and records staff pay and advances. Takes fuel orders and receives the cash paid on delivery. Cannot put attendants on pumps (assign, reassign, hand over), approve pay, advances or a shift, or dispatch orders and manage delivery vehicles. |
| Attendant | Organisation or branch | Added by an admin or branch manager from Staff (not offered on the workspace's Invitations page: `"invitable": false`). Mobile app only. Bills fuel to customers (or sells, at a station that records every sale), views the shift and hands cash in to the cashier. No meter readings, dips or handovers: the cashier or manager does those. A member whose only role is Attendant gets a "use the mobile app" page on the web (`RequireWebRole`). |

**Moving to 1.10.0.** 1.10.0 adds `petrol.expenses.approve` (approve, refuse, ask about and reverse expenses) to Admin and Branch manager; Branch cashier keeps `expenses.manage` (record and pay) without it. Publish the catalog, then `php artisan platform:catalog-reassign petrol`. Until then, approving needs the new permission, so nobody at a station can approve expenses: publish before deploying.

**Moving to 1.9.1.** 1.9.1 adds fuel orders and delivery vehicles: `orders.view`, `orders.create`, `orders.dispatch`, `orders.collect` and `fleet.manage`. Admin and Branch manager get all five; Branch cashier gets view, create and collect. Publish the catalog, then `php artisan platform:catalog-reassign petrol`. Putting attendants on pumps now needs `assignments.create` (it used to accept `shifts.open` too), so a cashier who opens the shift no longer assigns the pumps. Attendant is marked `"invitable": false`, so Central's Invitations page no longer offers it (needs Central's `is_invitable` migration first).

**Moving to 1.8.0.** 1.8.0 takes meter readings, dips and handovers away from Attendant. Publish the catalog, then `php artisan platform:catalog-reassign petrol --dry-run` and without `--dry-run`, so people holding Attendant lose them.

## Pump readings at handovers and breaks

On the Handovers page the meter reading is optional (hand over, reassign, end dispensing, break, return). Left blank, the app takes the last known meter: the assignment's opening plus the litres recorded on it since (posted sales and approved test draws), or the break's reading plus what any cover recorded (`App\Petrol\MeterEstimate`). At a bills-only station that puts no unbilled cash on anyone. Each estimate raises a `reading_estimated` warning on the shift's exceptions, for a manager to check against the meter and correct.

## Cash desk

The cashier's place to receive the attendants' cash. It is first under Operations in the menu, the home page shows how many hand-ins wait to be counted (and what came in today), and on the phone it is the Cash desk tab for anyone who confirms cash (attendants keep My cash).

## Fuel orders and delivery vehicles

A station that delivers fuel keeps its tankers and trucks under Delivery vehicles (name, plate, how many litres it carries, the usual driver; a staff member with the Driver position is listed first). A customer's order (Fuel orders) goes:

1. **New**: the customer (from Customers), the fuel, the litres, where to deliver, a phone on site, when it is wanted, and how they pay: on their account, or cash on delivery.
2. **Scheduled**: a vehicle and a driver, and when it leaves. An order larger than the vehicle carries is refused. Can be changed until loading.
3. **On the road**: the vehicle is filled at a pump. That loading is the sale: recorded on the nozzle, under the attendant on it, billed to the customer's account with the order number as reference, so meters, tank stock and the customer's balance stay right (at a bills-only station it is one of the bills, not the attendant's cash). On account the credit limit applies; cash on delivery may go past it.
4. **Delivered**: who received it.
5. Cash on delivery: the cashier records what the driver brings back (Receive cash). It is a customer payment into the open shift's drawer and comes off the customer's account.

An order is cancelled only before loading; after loading, the sale is voided the usual way. The phone shows the orders with a Call button, Delivered and Receive cash; taking, scheduling and loading are on the web (`App\Petrol\FuelOrders`).

## Sales recorded: bills only

Stations are bills-only by default (Settings, "Sales recorded"). Attendants enter only fuel billed to a customer; fuel paid in cash is not entered. At a closing reading (handover or shift close) each assignment's metered litres, less its bills, test draws and dispensed reversals, at the price in force, are cash the attendant owes (App\Petrol\MeteredCash). That figure feeds the reconciliation, the attendant's bag and the closing count. Litres beyond the bills raise no fuel-variance exception; bills above the meter do. Those litres are sold for cash, so when the interval closes they are posted as **metered sales** (number MTR-…, shown as *Meter · cash at pump*): they leave book stock, count as revenue and cost of sales, and go to Finance, one per price period. If the price changed during the shift, the meter reading at the change (typed, or estimated with a critical *reading estimated* exception) splits the litres between the two prices. A corrected reading voids and reposts them; they cannot be cancelled by hand. Shifts approved before this existed: `php artisan petrol:metered-backfill --since=YYYY-MM-DD` lists what is missing, `--apply` posts it. Hand-ins are taken mid-shift without checking against the bag, which the station cannot know before a reading. A station that records every sale on a till switches back to "Every sale".

Attendants may type a customer name instead of picking one. A name that matches an existing customer bills them, under their credit limit. A new name creates a customer marked "added at the pump": their bills go through, each raising an `unreviewed_credit` warning on the shift, until a manager sets a credit limit on the customer page.

**Moving to 1.7.0.** 1.7.0 removes the Accountant and Service bay attendant roles and adds Branch cashier. Run each step with `--dry-run` first:

```
php artisan platform:catalog-reassign petrol
php artisan platform:catalog-retire-role petrol accountant --scope=branch --map=cashier
php artisan platform:catalog-retire-role petrol accountant --scope=organization
php artisan platform:catalog-retire-role petrol service_attendant
```

Branch cashier holds less than Accountant did: no stock adjustments, receiving, supplier payments, finance or audit. Those are now done by the Branch manager. An organisation-wide accountant has no branch-only equivalent and is only revoked. Give them a role by hand, for example Branch cashier at each station. Service bay work is done by managers.

**Moving to 1.6.0 on a live platform.** Publishing the catalog changes nothing for people who already hold a role. Run each step with `--dry-run` first:

```
php artisan platform:catalog-reassign petrol
php artisan platform:catalog-retire-role petrol manager --scope=organization --map=admin
php artisan platform:catalog-retire-role petrol cashier --map=accountant
php artisan platform:catalog-retire-role petrol inventory_officer --map=accountant
php artisan platform:catalog-retire-role petrol storekeeper --map=accountant
php artisan platform:catalog-retire-role petrol service_supervisor --map=service_attendant
php artisan platform:catalog-retire-role petrol technician --map=service_attendant
php artisan platform:catalog-retire-role petrol supervisor --map=manager
php artisan platform:catalog-retire-role petrol auditor
```

`catalog-reassign` moves branch managers, accountants and attendants to the new definitions. Organisation-wide station managers become Global admins. A supervisor at organisation scope cannot become a Branch manager and is only revoked; an auditor gets nothing in place. Give those people a role by hand.

These pairs are warned, not blocked, when one person holds both:

- Recording a sale and voiding a sale.
- Selling and adjusting stock.
- Ordering fuel and paying the supplier.
- Submitting a shift closing and approving it. The shift service still refuses self-approval.
- Submitting a cash remittance and confirming it.
- Recording staff pay and approving it. The staff service still refuses approval by the recorder or by the person paid.

## Plan limits

| Feature | What it caps |
| --- | --- |
| `petrol.stations` | How many stations the plan includes. Applied only when the plan lists the feature. |
| `petrol.attendants` | How many attendants the plan includes. Applied only when the plan lists the feature. |

User limits and billing stay in the platform.

## Mobile app

`petrol-mobile-app` is the station on a phone, tablet, or POS terminal (Expo). It uses the same controllers and the same permissions as the web. A tab or drawer item appears only when the signed-in person holds the permission for it. An owner sees every section.

### Sign-in and the business

Sign-in is online. Email and password stay in the app, including a two-step code or a recovery code when the account has one. Google uses the device account picker when the build has Google's client IDs. Accounts that still need something done on the platform open the platform's page in the browser.

One business opens straight away. More than one asks which to open. None yet leads to creating one in the app: a Miles Softwares account, then the station. The person becomes its owner, on the station's free trial, with a first branch named Main branch, and the app opens in that branch.

The station worked in is chosen from the branches where the person has a petrol role. Account can switch branch when there is more than one. Signing out while sales are still waiting asks first. Those sales stay on the phone and are sent the next time that person signs in at that branch.

### Everyday screens

Five tabs sit at the bottom. A tab the person may not use is hidden.

| Tab | What it does |
| --- | --- |
| Home | Greeting, online or not, the open shift, today's sales and litres, low tanks, shifts waiting for approval, and credit still owed. Each figure opens the section it comes from. Shortcuts, for whoever may use them: sell, shifts, tanks, deliveries, and cash. A branch with no station yet says an owner sets it up on the web. |
| Sell | The pump sale. Pick the nozzle (only nozzles on the open shift), enter an amount or litres, pick who served, and how it was paid. When the station collects either way, say whether the attendant or the cashier took the money. One payment, or a split that must add up to the total. Credit needs a customer, searched by name. Mobile money and bank transfer can carry a reference. Litres and the total are worked out on the phone the same way the station does, so the payments match to the last minor unit. With no open shift, the screen points at Shifts. |
| Sales | Latest sales at this branch, newest first, with voided ones marked. Sales still on this phone sit above the list. The list reloads every 30 seconds while it is open. |
| Shifts | The branch's shifts. Someone who may open one does it here: cash float, an optional schedule, and an optional handover note. Opening readings start from the last closing. Changing them is on the shift's page, which is the web page's data. |
| Tanks | Each tank's grade, litres against capacity, fill bar, average cost per litre, and a low or out-of-service mark. A tank opens its page as data. Tanks themselves are added on the web. |

One sale shows the pump, litres, price, attendant, time, total, and each payment. **Print receipt** prints it. **Void sale** asks for a reason, returns the fuel to the tank, and reverses the payment. Voiding needs the connection and the void permission.

Pull to refresh on these screens. The header shows the business, the branch, and whether the station answers. A bar under it appears when the phone is offline, when something is waiting to send, or when the station refused something. Tapping it opens the outbox.

### Cash

**My cash** (attendants) shows the bag per currency: what is in it, how full it is against the station's limit, what was sold for cash, handed in and waiting, and the hand-ins of this shift. *Hand in to …* sends the amount to the cashier on duty; it needs the connection. The sell screen shows a *bag full* warning with a *Hand in cash* button once the limit is reached.

**Cash desk** (cashiers) shows the cashier on duty, the drawer per currency, hand-ins waiting to be counted, each attendant's bag, and what was counted this shift. Tap a hand-in to enter the counted amount, or refuse it with a reason. *I am the cashier now* takes over the desk after counting each currency in the drawer. Attendance and staff pay are done on the web.

### The rest of the station

The drawer, from the right, lists the same groups as the web menu, limited to what this person may open: operations dashboard, stations, staff, inventory, assignments, readings, reconciliation, service bay, products, deliveries, calibration, handovers, exceptions, pumps, transfers, attendants, customers, suppliers, purchases, store, expenses, cash, finance, reports, audit, and station settings.

Those pages are the web page's data, read-only, with a link that opens the same page on the web in the browser. Changing them (a delivery, a cash count, a price, a handover) is done on the web. Currencies and exchange rates are not in the phone's menu.

### Working without a connection

Pages already loaded are kept on the phone, one copy per workspace, branch, and person, and shown when the station cannot be reached. While online, the phone refreshes home, the sell form, and the sales list every five minutes, and also keeps the sell kit: currency, payment methods, and customers (`GET /petrol/api/v1/outbox/kit`).

The sell form keeps working offline. The sale is stored on the phone and sent to `POST /petrol/api/v1/outbox` as `{id, kind: 'sale.record', payload}` when the connection is back. The phone makes the submission id, and that id is the sale's idempotency key, so a sale that reached the station before the connection dropped is never posted twice.

Sending runs on opening the app, when the connection returns, and every 20 seconds while something waits. With no connection the phone asks the station every 15 seconds whether it answers again. **Send now** on the outbox screen sends immediately.

Each queued sale carries the time it happened on the phone, and every call carries the phone's id, its clock, how many items it holds, and the app version. The station prices the sale at that time. A sale whose time falls before the shift that is open now, or more than seven days back, is refused rather than posted into today's shift, and recorded with a critical *phone sale refused* exception. A phone clock more than ten minutes ahead is flagged, and the station's time is used.

The outbox lists what is waiting, what the station refused (try again, or let it go), and the last things sent. Letting go is recorded at the station first; without a connection nothing is let go. The queue is kept in the app's storage and is protected only by the phone's own lock, so a phone that holds sales should have a PIN. Signing out does not delete the queue. A refused sale (the shift closed, a price missing) stays until a person retries or drops it. The station also accepts `cash.collect`, `expense.record`, `fuel.receive`, `shift.open`, and `cash.remit` on that same outbox. The phone itself only queues sales.

Two phones can both sync. The tank lock and the shift reconciliation catch the result. There is no separate stock database per device.

### Printing

Print receipt uses the system print dialog: a Wi-Fi or Bluetooth printer the phone knows, or a PDF. On an Android POS terminal with the SUNMI printer module, Account can print on the terminal instead: turn it on or off, see the printer state, print a test page, and set characters per line. That printer needs an Android build, not Expo Go.

## What this version does not do

- A sale paid with more than one non-credit method cannot be cancelled here.
- Tolerances are per station; there is no per-grade or per-nozzle tolerance.
- The phone's offline queue is not encrypted beyond the phone's own storage protection.
- Supplier payments recorded here do not settle the bill in Finance.
- The offline outbox does not merge two devices editing the same shift. A second open shift is refused.
- On the phone, only a fuel sale is queued offline. Opening a shift, voiding, and every other change need the connection. Pages other than home, sell, sales, shifts, and tanks are read-only, with the change made on the web.
- The phone does not set up a station, add a tank, or manage currencies and exchange rates.
