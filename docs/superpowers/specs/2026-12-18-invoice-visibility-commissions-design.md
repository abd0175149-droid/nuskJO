# Invoice visibility & per-invoice commissions — design

Date: 2026-12-18 · Status: owner questions answered; awaiting approval of the design

## Intent

The owner (المدير العام) asked for two changes:

1. Each sales employee sees only **his own invoices and sales**.
2. When the GM approves an invoice, he sets a **commission percentage of the invoice's net profit** (not of the sale price), given to one employee or split across several.

Why (our reading, not contradicted by the owner): pay staff a fair commission per sale, based on what the sale actually earned, and stop staff from seeing colleagues' sales and profits.

## Owner decisions

- **Option A:** the commission is a figure the system computes and shows in reports. **No journal entry, no payroll link, no paid/unpaid tracking.** Payout happens outside the system.
- **One rate per invoice, split:** the GM sets a single commission rate on the invoice (a % of net profit), then divides that amount between one or more employees by shares that total 100%. Adding a second employee splits the commission; it does not increase it.
- **Period = `invoice_date`:** the commissions report counts an invoice's commission in the month of the invoice date, like the existing «أرباح الموظفين» report. The owner accepted the trade-off: a late approval (7% of invoices) or an edit after approval changes a month he may already have paid, and nothing flags it.

## Goals

- A commission set in the approval step: one rate per invoice on its net profit, split by shares between one or more employees.
- A strict, server-enforced rule for who can see an invoice, applied to every screen that lists invoices of other staff.
- A commissions report: the GM sees everyone; an employee sees only his own.

## Non-goals

- Accounting entries for commissions, payroll «مكافأة» integration, payout tracking (option A).
- Back-filling commissions for invoices approved before launch.
- Restricting receipts, disbursements, the clients list, or client statements.

## Anti-goals (failure even if it "works")

- A hidden global query scope on `Invoice`. It would break code that must see every invoice: offer seat availability (`Offer::availableSeats`), accounting, reconciliation, client statements, the WhatsApp panel.
- Hiding only in the UI. Every by-id endpoint must refuse server-side.
- A commission figure that changes after the fact without an edit + re-approval of the invoice.

## Current state (verified 2026-12-18, code on `main` = this branch for these files; prod read-only queries)

- `InvoiceController::index` lists **all** invoices (with cost and profit) to anyone with `invoices.view`. `details`, `print`, `pdf`, `InvoiceWhatsAppController::targets/send`, and `update` have **no ownership check**.
- Other leaks of colleagues' invoices: `ReportController::builder` (`ReportBuilderService::dataset`, includes costs; sales has `reports.view`), `ReportController::tripDate` + `travelersToday` (all travelers, an owner decision from 2026-09-19), `OfferController::salesData` («الفواتير والمقاعد» tab).
- Only `ReportController::dailySummary` is scoped for non-admins, and only by `created_by`.
- Prod since 2026-09-03: of 1,042 invoices, **167 have creator ≠ seller** (142 created by a sales user for another seller, 25 by the admin). Admin created 313 invoices, mostly as seller himself. So "my invoice" cannot mean `created_by` alone.
- Each invoice has one seller (`invoices.sold_by`, employee id). `ReportController::employeeProfit` attributes **100% of invoice profit** to `COALESCE(sold_by, clients.employee_id)`. No commission concept exists anywhere.
- Net profit today: `profit_jod = sell − cost − discount` (manual invoices) or the OfferPricing result (offer invoices). Shared trip costs posted at offer closing are not deducted (owner decision 2026-10-12).
- Approval: ✅ with a confirm dialog (`Invoices/Index.vue::approveInv`) → `InvoiceController::approve`, only the admin role holds `invoices.approve`. The only approval path for invoices. ~10 approvals/day (892 in the last 90 days, total profit 34,409 JOD, 5 with a loss).
- Edit after approval: admin `startEdit` (approved → editing, reverses balances + journal) → `update` (→ pending) → approve again.
- Roles on prod: 1 admin, 5 sales users, all with employee records.
- Last 90 days (audit log): 1,077 approvals, **220 post-approval edits** (`start_edit`). Sales users edited a colleague's invoice only twice; the admin did the rest. 61 of 892 approved invoices were approved in a later month than their `invoice_date` (average lag 3.5 days).
- 602 invoices have no seller (`sold_by` NULL). All date from 2026-06-01 to 2026-09-03, before the feature, and 601 of them were created by the admin. Their clients' responsible employee is the admin (308), Dana (1), or nobody (293).
- `OwnerReports` (unscoped) backs the WhatsApp admin-number tools and the MCP tools. On prod, the only admin number is linked to the admin user, and there are no live MCP tokens.
- **Prod runs `AUTHZ_MODE=log`** (since 2026-10-17): `perm:` route middleware only logs, except `always_enforce` slugs. The new visibility checks must therefore live in controller/service code.

## Approaches (owner handed the how; these are our calls)

| Question | Considered | Picked | Why |
|---|---|---|---|
| Where commissions live | (a) the rate on `invoices` + an `invoice_commissions` table of shares, (b) fixed share columns on `invoices` | (a) | Any number of employees; easy per-employee reporting |
| How visibility is enforced | (a) explicit `Invoice::scopeVisibleTo($user)` + `isVisibleTo($user)` applied per screen, (b) global scope | (a) | (b) breaks seat counts, accounting, reconciliation (see anti-goals) |
| Commission amount | (a) stored snapshot at approval, (b) computed live from current profit | (a) | Reports stay stable after a month is closed; recomputed only on re-approval |

## Design

### Definitions

- **Visible to user U** if any of the following holds:
  - U has `invoices.view_all`
  - `invoices.created_by = U.id`
  - `invoices.sold_by = U.employee.id`
  - a commission row exists for `(invoice, U.employee.id)`
  No fallback to `clients.employee_id` for invoices without a seller (our call): those 602 legacy invoices were created by the admin, and the fallback would expose one invoice to one sales user.
- **Net profit** = `invoices.profit_jod` as computed today.

### Data

- New columns on `invoices`, all nullable (NULL = no commission set):
  - `commission_percent` decimal(5,2): the invoice's rate
  - `commission_base_profit_jod` decimal(12,3): `profit_jod` at approval
  - `commission_total_jod` decimal(12,3)
  - `commission_set_by` (user id)
  - `commission_set_at`
- New table `invoice_commissions` (the split):
  - `id`, `invoice_id` (FK), `employee_id`, `share_percent` decimal(5,2), `amount_jod` decimal(12,3), timestamps
  - unique `(invoice_id, employee_id)`, index `(employee_id)`
- `employees.default_commission_percent` decimal(5,2), nullable: the rate prefilled when this employee is the seller (our call: per employee, not one company-wide rate). Editable in the HR employee create and edit forms.
- New permissions, added to `RolePermissionSeeder` **and** granted on prod by a migration using `Permission::updateOrCreate` + `syncWithoutDetaching`. Never re-seed: `sync()` would reset role customisations.
  - `invoices.view_all`: admin. All invoices with cost, profit and every commission row.
  - `reports.trip_date_all`: admin. All travelers in «المسافرون بتاريخ» and «مسافرو اليوم». Kept separate from `view_all` so a trip organiser can be given the traveler list without colleagues' profits and commissions.
  - `reports.commissions`: admin, sales

### Approval

- ✅ opens a modal in place of the confirm dialog. It shows the invoice number, its net profit, a **rate** field, and the **shares** rows, prefilled:
  - if the invoice already has a commission (re-approval after an edit): its rate and shares;
  - otherwise: rate = the seller's `default_commission_percent` (blank if none), and one row with the seller (`sold_by`) at 100%. No seller → blank rate, no rows.
- The GM can change the rate, add active employees, remove rows, and edit shares. Adding an employee re-splits the shares equally; the GM can then adjust them.
- A «بلا عمولة» choice approves with no commission (rate and rows cleared), and the modal says so plainly.
- Validation, client and server:
  - with a commission: `0 < rate ≤ 100`, at least one row, each `0 < share ≤ 100`, shares sum to exactly 100 (±0.01), no duplicate employee
  - without: no rate, no rows
- Live preview:
  - `total = round(max(profit, 0) × rate / 100, 3)`
  - per row: `amount = round(total × share / 100, 3)`
  - any rounding remainder goes to the largest share, so the rows always add up to the total
- `POST /invoices/{id}/approve` carries `commission: {percent, shares: [{employee_id, share}]}`, or `commission: null` for none.
  - Inside the existing approval `DB::transaction`: write the invoice's commission columns, delete its existing share rows, and insert the new ones. Amounts are recomputed on the server from `profit_jod`; client-sent amounts are ignored.
  - A request **without** the `commission` key (stale page) is refused with «حدّث الصفحة», so nothing is silently approved without commission.
- Loss invoice: total and amounts are 0. The rate and shares are kept for the next prefill.

### Edit after approval

- `startEdit` leaves the commission columns and share rows in place. They are inert: the commissions report only counts `approved` invoices.
- On re-approval the modal prefills the rate and shares, and saving replaces them with amounts computed on the new profit. Because the period is `invoice_date`, the new amount replaces the old one in the invoice's original month.
- Rejected or soft-deleted invoices are excluded from every commission figure (join on `invoices.status = 'approved' AND invoices.deleted_at IS NULL`).

### Visibility enforcement (server-side, hard)

Apply `visibleTo` / `isVisibleTo` for users without `invoices.view_all`.

| Screen | Rule |
|---|---|
| Invoices list (search, status and offer filters) | only visible invoices |
| By id: `details`, `print`, `pdf`, WhatsApp `targets` and `send`, `update` | refuse when not visible (`approve`, `reject`, `startEdit` and `destroy` are admin-only already) |
| Daily summary | invoices part uses `visibleTo` (today: `created_by` only); receipts and disbursements unchanged |
| Report builder | dataset limited to visible invoices |
| «المسافرون بتاريخ» + «مسافرو اليوم» card | all travelers with `reports.trip_date_all` or `invoices.view_all`; otherwise only visible invoices, and the employee filter is hidden. This **reverses the 2026-09-19 decision**: whoever organises trips gets `reports.trip_date_all`. |
| Offer «الفواتير والمقاعد» tab | invoice list = visible only; seat counters (approved / pending / available) stay global |

Unchanged on purpose (client-facing context, no cost, profit or seller shown):

- the client statement
- the WhatsApp conversation side panel and facts
- the invoice number on a quote request
- the admin dashboard
- the existing «أرباح الموظفين» report (admin permission)
- `OwnerReports`, behind the WhatsApp admin-number and MCP tools: only the admin uses them today. If an admin number or MCP token is ever linked to a non-admin user, that user sees every invoice. Documented, not scoped.

### Showing commissions

- **Invoice details modal:** a user with `invoices.view_all` sees the rate, the total, and every share. Anyone else sees only his own line («عمولتك: 60% من عمولة 10% = 12.000 د.أ»).
- **New report «العمولات»** (`/reports/commissions`), gated by `reports.commissions`:
  - Period filter on `invoice_date`, default the current month. Same basis as the existing profit report, and stable across re-approvals.
  - With `invoices.view_all`: a summary per employee (invoice count, Σ net profit of those invoices, Σ commission), an employee filter, and a per-invoice list.
  - Without it: the user's own per-invoice list (number, date, client, net profit, invoice rate, his share, his amount) and a total.
  - Entry points: a «عمولاتي» card on `EmployeeDashboard.vue` (permission `reports.commissions`) and a sidebar link for the admin.

### Legacy

Invoices approved before launch have no rows and do not appear in the commissions report. No back-fill.

## Left to the builder

- Modal layout, route and component names, precision display.
- 403 vs 404 for a non-visible invoice. 404 avoids revealing that it exists; the app uses 403 elsewhere.
- Index for `invoice_commissions(employee_id)`.

## Testing

Feature tests:

- **visibleTo** matrix: creator, seller, commission recipient, stranger, `view_all`.
- **By-id endpoints:** refuse when the invoice is not visible.
- **Approval rules:**
  - approve with a rate and shares
  - shares ≠ 100 rejected
  - rate without shares, or shares without a rate, rejected
  - duplicate employee rejected
  - missing `commission` key rejected
  - `commission: null` allowed
  - loss → amounts 0
  - rounding remainder → the largest share, and the rows add up to the total
- **Re-approval:** rate and shares are prefilled and replaced on save.
- **Report scoping:** own vs all.

Run in WSL; the local Windows PHP has an old SQLite. Verify on the PHP 8.3 `nuskjo-test` image before deploy.

## Delivery notes

- Branch from `main`. The current `feat/openwa-gateway` holds undeployed WhatsApp work.
- Prod backup before deploy; migrations run from the image.
- Separate finding, out of scope: prod has stayed on `AUTHZ_MODE=log` since 2026-10-17, so non-critical `perm:` route checks only log. Flag it to the owner.
