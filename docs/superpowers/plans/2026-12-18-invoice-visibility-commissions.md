# Invoice Visibility & Commissions Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Each employee sees only his own invoices, and the GM sets, at approval, one commission rate per invoice on its net profit, split by shares between employees. The result is shown in a commissions report.

**Architecture:**
- An explicit visibility helper (`InvoiceVisibility`, plus `Invoice::scopeVisibleTo`) is applied per screen and checked on every by-id endpoint. There is no global scope.
- Commission data lives on `invoices` (rate, base, total) and in a new `invoice_commissions` table (shares). It is written inside the existing approval transaction by `InvoiceCommissionService`.
- The approval confirm dialog becomes a Vue dialog that posts `commission`.

**Tech Stack:** Laravel 13 / PHP 8.3, SQLite, Inertia + Vue 3, PHPUnit, run in the `nuskjo-test` Docker image.

**Spec:** `docs/superpowers/specs/2026-12-18-invoice-visibility-commissions-design.md`

## Global Constraints

- **Checks:** ownership and visibility checks live in controller or service code (`abort_unless` / `abort(404)`), never only in `perm:` middleware. Prod runs `AUTHZ_MODE=log`.
- **Routes:** every new route declares `->middleware('perm:<slug>')`. `RouteAuthorizationTest` fails otherwise.
- **Permissions:** new ones go in `RolePermissionSeeder` **and** in a migration that uses `Permission::updateOrCreate` + `syncWithoutDetaching`. Never `sync()` on prod.
- **Migrations:** guarded by `Schema::hasTable` / `hasColumn`, and SQLite-compatible.
- **No global scope on `Invoice`.** `remainingFifo`, seat counts, accounting and reconciliation stay unscoped.
- **Precision and money:** money is JOD with 3 decimals; percents have 2 decimals. Commission `total = round(max(profit,0) × rate/100, 3)`, `amount = round(total × share/100, 3)`, and any rounding remainder goes to the largest share (first one on a tie).
- **Copy and style:** UI copy in Arabic. Code comments in Arabic, matching the codebase. Commit messages follow the `feat(scope): <Arabic>` style and end with the `Co-Authored-By` trailer.
- **Running tests:** `bash scripts/dtest.sh <path> [--filter x]`. The local Windows PHP SQLite is too old.

## Review Focus

1. **Index search must not leak past the visibility filter.** Today's `where(number)->orWhereHas(client)` is ungrouped, and a stranger searching a colleague's client name must get nothing. Test in Task 3.
2. **A user with no employee record** must match `created_by` only. It must never match seller-less invoices (`sold_by IS NULL`) or a null commission employee. Test in Task 2.
3. **The travelers report's remaining balance** for a visible invoice must still count the client's invoices sold by colleagues (FIFO stays unscoped). Test in Task 7.
4. **Offer seat counters** (approved / pending / available) shown to a sales user must still include colleagues' invoices. Test in Task 7.
5. **Share employees:** a share for an inactive or non-existent employee is refused at approval, and nothing is approved. Test in Task 4.

---

### Task 1: Schema, permissions, models

**Files:**
- Create: `database/migrations/2026_12_18_000001_invoice_commissions_and_visibility.php`
- Create: `app/Models/InvoiceCommission.php`
- Modify: `app/Models/Invoice.php`, `app/Models/Employee.php`, `database/seeders/RolePermissionSeeder.php`
- Test: `tests/Feature/Invoices/CommissionSchemaTest.php`

**Interfaces:**
- Produces, `invoices` columns (nullable): `commission_percent` decimal(5,2), `commission_base_profit_jod` decimal(12,3), `commission_total_jod` decimal(12,3), `commission_set_by` unsignedBigInteger, `commission_set_at` timestamp.
- Produces, the `invoice_commissions` table: `id`, `invoice_id` (FK cascade), `employee_id` (index), `share_percent` decimal(5,2), `amount_jod` decimal(12,3), timestamps, unique `(invoice_id, employee_id)`.
- Produces, `employees.default_commission_percent` decimal(5,2) nullable.
- Produces, models:
  - `Invoice::commissions(): HasMany` (InvoiceCommission, ordered by id)
  - `InvoiceCommission::employee(): BelongsTo`, `invoice(): BelongsTo`
  - casts on both models; fillable updated (Employee: `default_commission_percent`)
- Produces, permissions:
  - `invoices.view_all` («عرض كل الفواتير»): admin
  - `reports.trip_date_all` («عرض كل المسافرين»): admin
  - `reports.commissions` («تقرير العمولات»): admin, sales

- [ ] **Step 1:** Write `CommissionSchemaTest`:
  - `test_migration_creates_commission_columns_and_table`: assert `Schema::hasColumns('invoices', [...5 columns])`, `Schema::hasTable('invoice_commissions')`, `Schema::hasColumn('employees','default_commission_percent')`.
  - `test_permissions_granted_without_resetting_roles`: create the roles `admin` and `sales`, give sales a custom permission `x.custom`, re-run the migration's `up()`; assert admin holds the 3 slugs, sales holds `reports.commissions` and still holds `x.custom`, and sales lacks `invoices.view_all`.
  - `test_seeder_declares_new_permissions`: seed `RolePermissionSeeder`; assert the 3 slugs exist.
- [ ] **Step 2:** Run `bash scripts/dtest.sh tests/Feature/Invoices/CommissionSchemaTest.php`. Expected: FAIL.
- [ ] **Step 3:** Implement the migration (pattern: `2026_10_14_000040_*`, with `PERMISSIONS` const and role lookup by slug, skipping missing roles), the models, and the seeder additions (modules `invoices` += `view_all`; `reports` += `trip_date_all`, `commissions`; action names `view_all` → «عرض كل», `trip_date_all` → «عرض كل المسافرين في», `commissions` → «العمولات»; `reports.commissions` added to `$salesPerms`).
- [ ] **Step 4:** Run the test plus `tests/Feature/Security/RouteAuthorizationTest.php`. Expected: PASS.
- [ ] **Step 5:** Commit: `feat(invoices): جداول العمولة وصلاحيات الاطلاع`.

### Task 2: Visibility rule

**Files:**
- Create: `app/Support/InvoiceVisibility.php`
- Modify: `app/Models/Invoice.php`
- Test: `tests/Feature/Invoices/InvoiceVisibilityTest.php`

**Interfaces:**
- Consumes: Task 1 schema, `User::employee()`, `User::can()`.
- Produces:
  - `InvoiceVisibility::seesAll(User $u): bool`: `$u->can('invoices.view_all')`.
  - `InvoiceVisibility::constrain(EloquentBuilder|QueryBuilder $q, User $u, string $table = 'invoices'): void`. No-op when `seesAll`. Otherwise it adds one nested `where` group: `{table}.created_by = u.id`, OR (only when the user has an employee) `{table}.sold_by = empId`, OR `EXISTS(select 1 from invoice_commissions where invoice_id = {table}.id and employee_id = empId)`.
  - `InvoiceVisibility::allows(Invoice $i, User $u): bool`
  - `InvoiceVisibility::authorize(Invoice $i, User $u): void`: `abort(404)` when not allowed.
  - `Invoice::scopeVisibleTo(Builder $q, User $u)`: delegates to `constrain`.

- [ ] **Step 1:** Write `InvoiceVisibilityTest`. Fixtures: users with employees, a raw-insert invoice helper like `AtomicApprovalTest::invoice()`. Tests:
  - `test_creator_sees_invoice_they_created_for_another_seller`
  - `test_seller_sees_invoice_created_by_someone_else`
  - `test_commission_share_holder_sees_invoice`
  - `test_stranger_sees_nothing`
  - `test_view_all_sees_everything`
  - `test_user_without_employee_record_does_not_match_sellerless_invoices` (Review Focus 2)
  - `test_constrain_works_on_aliased_query_builder`: `DB::table('invoices as i')`, `constrain($q, $u, 'i')`, then count.
  Each asserts `Invoice::visibleTo($u)->pluck('id')` equals the expected ids, and `allows()` agrees.
- [ ] **Step 2:** Run it. Expected: FAIL (class missing).
- [ ] **Step 3:** Implement as specified.
- [ ] **Step 4:** Run it. Expected: PASS.
- [ ] **Step 5:** Commit: `feat(invoices): قاعدة من يرى الفاتورة`.

### Task 3: Enforce visibility on invoice endpoints

**Files:**
- Modify: `app/Http/Controllers/InvoiceController.php` (`index`, `details`, `print`, `pdf`, `update`), `app/Http/Controllers/InvoiceWhatsAppController.php` (`targets`, `send`)
- Test: `tests/Feature/Invoices/InvoiceEndpointsVisibilityTest.php`

**Interfaces:** Consumes `Invoice::scopeVisibleTo`, `InvoiceVisibility::authorize`.

- [ ] **Step 1:** Write the tests. Use a sales user with `invoices.view`, `invoices.update`, `whatsapp.reply` and an employee, plus a colleague's invoice.
  - `test_index_lists_only_visible_invoices`: Inertia prop `invoices.data` ids.
  - `test_index_search_by_client_name_does_not_leak` (Review Focus 1): `?search=<colleague client name>` returns 0 rows; `?search=...&status=approved` is also filtered.
  - `test_details_print_pdf_return_404_for_foreign_invoice`: `GET /api/invoices/{id}/details`, `/invoices/{id}/print`, `/invoices/{id}/pdf` (set the flag `invoice_whatsapp_send` on, as in `InvoiceSendWhatsAppTest`).
  - `test_update_foreign_pending_invoice_is_refused`: `PUT /invoices/{id}` → 404, invoice unchanged.
  - `test_whatsapp_targets_and_send_refuse_foreign_invoice` → 404.
  - `test_admin_still_opens_everything`.
- [ ] **Step 2:** Run it. Expected: FAIL.
- [ ] **Step 3:** Implement:
  - `index`: wrap the search in `->where(fn ($q) => ...)`, add `->visibleTo(auth()->user())`.
  - The by-id methods call `InvoiceVisibility::authorize($invoice, auth()->user())` first. In the WhatsApp controller, after `authorizeSend`.
- [ ] **Step 4:** Run it, plus `tests/Feature/Invoices` and `tests/Feature/Security/QuoteInvoiceLinkTest.php`. Expected: PASS.
- [ ] **Step 5:** Commit: `fix(invoices): الموظف يرى فواتيره وحده، والفتح بالرقم يُرفض لغيرها`.

### Task 4: Commission service

**Files:**
- Create: `app/Services/InvoiceCommissionService.php`
- Test: `tests/Feature/Invoices/InvoiceCommissionServiceTest.php`

**Interfaces:**
- Produces:
  - `compute(float $profitJod, float $percent, array $shares): array`. `$shares` = `[['employee_id'=>int,'share'=>float], ...]`. Returns `['total'=>float, 'shares'=>[['employee_id','share','amount'], ...]]`.
  - `validate(mixed $input): ?array`. `null` → no commission. Otherwise returns `['percent'=>float,'shares'=>[...]]`. It throws `InvalidArgumentException` with an Arabic message on:
    - percent not in (0,100]
    - no shares
    - a share not in (0,100]
    - shares summing ≠ 100 (±0.01)
    - a duplicate employee
    - an employee missing or inactive (`employees.is_active`)
  - `apply(Invoice $invoice, ?array $commission, User $by): void`. Writes the 5 invoice columns (all null when `$commission` is null), deletes existing rows, inserts the new ones from `compute($invoice->profit_jod, ...)`. Runs inside the caller's transaction.
  - `prefill(Invoice $invoice): array` → `['percent'=>?float,'shares'=>[['employee_id'=>int,'share'=>float]]]`.
    - Existing commission → its values.
    - Else the seller's `default_commission_percent` + `[{seller, 100}]`.
    - Else `['percent'=>null,'shares'=>[]]`.
  - `present(Invoice $invoice, User $viewer): ?array`.
    - With `seesAll`: `['percent','base','total','shares'=>[['employee_id','name','share','amount']]]`.
    - Otherwise only the viewer's own share row (or null), plus `percent`.

- [ ] **Step 1:** Write the tests:
  - `test_compute_splits_total_by_shares`: profit 200, rate 10, shares 60/40 → total 20.000, amounts 12.000 / 8.000.
  - `test_compute_rounding_remainder_goes_to_largest_share`: profit 100, rate 10, shares 33.33/33.33/33.34 → amounts sum exactly to 10.000, and the remainder lands on the 33.34 row.
  - `test_compute_loss_gives_zero`: profit −50 → total 0, amounts 0.
  - `test_validate_rejects` (data provider): rate 0, rate 101, empty shares, sum 90, duplicate employee, inactive employee (Review Focus 5), unknown employee id.
  - `test_validate_null_means_no_commission`.
  - `test_apply_replaces_previous_rows_and_sets_columns`.
  - `test_prefill_existing_then_seller_default_then_empty`.
  - `test_present_hides_other_shares_from_non_view_all`.
- [ ] **Step 2:** Run it. Expected: FAIL.
- [ ] **Step 3:** Implement. Remainder: `diff = total − Σamounts`, added to the row with the max `share` (first on a tie), rounded to 3 decimals.
- [ ] **Step 4:** Run it. Expected: PASS.
- [ ] **Step 5:** Commit: `feat(invoices): حساب العمولة وتوزيعها على الحصص`.

### Task 5: Approval and details carry the commission; employee default rate

**Files:**
- Modify: `app/Http/Controllers/InvoiceController.php` (`approve`, `details`), `app/Http/Controllers/EmployeeController.php` (store/update validation)
- Modify: `tests/Feature/Security/AtomicApprovalTest.php` and any other test that posts `/invoices/{id}/approve` without a body: add `['commission' => null]`
- Test: `tests/Feature/Invoices/ApproveWithCommissionTest.php`

**Interfaces:**
- Consumes: Task 4 `validate`, `apply`, `prefill`, `present`.
- Produces:
  - The `POST /invoices/{id}/approve` body is `{commission: null | {percent:number, shares:[{employee_id, share}]}}`.
  - A missing key → `back()->with('error', 'الصفحة قديمة: حدّثها ثم اعتمد الفاتورة من جديد')`, nothing approved.
  - Validation failure → `back()->with('error', <message>)`.
  - `GET /api/invoices/{id}/details` adds `commission` (= `present`) and, for users with `invoices.approve`, `commission_prefill` (= `prefill`).

- [ ] **Step 1:** Write the tests:
  - `test_approve_saves_commission_inside_transaction`
  - `test_approve_without_commission_key_is_refused`
  - `test_approve_with_null_commission_approves_without_rows`
  - `test_invalid_commission_does_not_approve` (sum 90 → status stays pending, no journal entry)
  - `test_reapproval_after_edit_replaces_rows_with_new_profit`: approve, `startEdit`, update with a new sell price, approve again with the same shares; amounts reflect the new `profit_jod`, and row count is unchanged.
  - `test_details_shows_own_share_only_to_sales_and_prefill_to_approver`
  - `test_employee_default_commission_percent_validated` (`max:100`, nullable)
- [ ] **Step 2:** Run it. Expected: FAIL.
- [ ] **Step 3:** Implement:
  - In `approve()`: check the key and validate **before** the transaction, then call `InvoiceCommissionService::apply($invoice, $commission, auth()->user())` right after `$invoice->approve(...)` inside the transaction.
  - Add `'default_commission_percent' => 'nullable|numeric|min:0|max:100'` to both employee validations.
- [ ] **Step 4:** Run the new test, `tests/Feature/Security/AtomicApprovalTest.php`, and every test that posts approve (`grep -rl "/approve" tests`). Expected: PASS.
- [ ] **Step 5:** Commit: `feat(invoices): الاعتماد يحمل العمولة، والتفاصيل تعرض حصة الموظف`.

### Task 6: Approval dialog, details display, employee form field

**Files:**
- Create: `resources/js/Components/Invoices/ApproveCommissionDialog.vue`
- Modify: `resources/js/Pages/Invoices/Index.vue` (`approveInv` opens the dialog; the view modal shows `viewDetails.commission`), `resources/js/Pages/HR/Employees/Create.vue`, `resources/js/Pages/HR/Employees/Edit.vue`

**Interfaces:**
- Consumes: the Task 5 details JSON and approve body; `employees` prop (`[{id,name}]`) already on `Invoices/Index`.
- Produces: `<ApproveCommissionDialog :invoice="inv" :employees="employees" @approve="(commission) => ..." @close>`.
  - On open it fetches details for `profit_jod` + `commission_prefill`.
  - Rate input, share rows (employee select + share), add/remove row; adding re-splits equally (2 decimals, remainder on the first row).
  - A «بلا عمولة» toggle.
  - Live total and amounts using the Global Constraints formulas.
  - The approve button is disabled until valid (same rules as `validate`).
  - Copy: title «اعتماد الفاتورة {number}», «صافي الربح», «نسبة العمولة من صافي الربح», «الحصص (المجموع 100%)», «بلا عمولة», «✅ اعتماد».

- [ ] **Step 1:** Build the component and wire it: `post('/invoices/'+inv.id+'/approve', {commission}, inv.id)`.
- [ ] **Step 2:** View modal:
  - With `percent` and `shares`: a «العمولة» block listing the shares.
  - Own share only: «عمولتك: {share}% من عمولة {percent}% = {amount} د.أ».
- [ ] **Step 3:** Employee forms: a «نسبة العمولة الافتراضية %» number input (`step 0.01`, `min 0`, `max 100`, optional) in the salary section of both forms.
- [ ] **Step 4:** Run `npm run build`. Expected: exit 0, no Vue compile errors. Then run a headless check against a local copy: `php artisan serve` on a scratch DB, approve one invoice through the dialog as admin, and confirm the row in `invoice_commissions`.
- [ ] **Step 5:** Commit: `feat(invoices): نافذة الاعتماد بالعمولة وحصصها`.

### Task 7: Scope the other screens

**Files:**
- Modify:
  - `app/Http/Controllers/ReportController.php` (`dailySummary`, `builder`, `tripDate`, `travelersToday`)
  - `app/Services/ReportBuilderService.php` (`dataset(?User $viewer = null)`)
  - `app/Services/TravelersReport.php` (`rowsForDate(string $date, ?User $viewer = null)`)
  - `app/Http/Controllers/OfferController.php` (`salesData(Offer $o, bool $canCost, User $viewer)`)
  - `resources/js/Pages/Reports/TripDate.vue` (hide the employee filter when the list is empty)
- Test: `tests/Feature/Invoices/ScopedScreensTest.php`

**Interfaces:**
- `viewer = null` means unscoped. `OwnerReports` keeps calling without a viewer.
- Rules:
  - The travelers report sees all when `can('reports.trip_date_all') || InvoiceVisibility::seesAll`. Otherwise its invoice query is `visibleTo`, the `employees` prop is `[]`, and `employee_id` is ignored.
  - In the daily summary, the invoices part becomes `visibleTo($user)` for everyone. Disbursements and receipts are unchanged.

- [ ] **Step 1:** Write the tests:
  - `test_daily_summary_lists_invoices_sold_by_me_but_created_by_colleague`
  - `test_builder_dataset_excludes_foreign_invoices`
  - `test_trip_date_shows_only_visible_unless_trip_date_all`
  - `test_trip_date_remaining_counts_colleague_invoices_of_same_client` (Review Focus 3): client with a colleague's approved invoice of 100 and mine of 50, receipt 100 → my row's remaining = 50.
  - `test_travelers_today_scoped_and_owner_reports_unscoped`
  - `test_offer_sales_tab_lists_only_visible_invoices_but_seat_counts_are_global` (Review Focus 4)
- [ ] **Step 2:** Run it. Expected: FAIL.
- [ ] **Step 3:** Implement per the Interfaces.
- [ ] **Step 4:** Run it, plus `tests/Feature/Reports` and `tests/Feature/Offers`. Expected: PASS.
- [ ] **Step 5:** Commit: `fix(reports): التقارير وتبويب العرض تعرض فواتير الموظف وحده`.

### Task 8: Commissions report

**Files:**
- Modify: `app/Http/Controllers/ReportController.php` (add `commissions(Request $request)`), `routes/web.php`, `resources/js/Components/Layout/AppLayout.vue`, `resources/js/Pages/EmployeeDashboard.vue`
- Create: `resources/js/Pages/Reports/Commissions.vue`
- Test: `tests/Feature/Reports/CommissionsReportTest.php`

**Interfaces:**
- Route: `GET reports/commissions` → `reports.commissions`, `->middleware('perm:reports.commissions')`. The controller also does `abort_unless(can('reports.commissions'))`.
- Query: `invoice_commissions` ⋈ `invoices` (`status='approved'`, `deleted_at IS NULL`, `invoice_date` between `from` and `to 23:59:59`; default this month) ⋈ `clients` ⋈ `employees` ⋈ `users`.
  - Without `seesAll`: `ic.employee_id = own employee id` (no employee → empty), and `employee_id` is ignored.
- Props:
  - `rows` `[{invoice_id, invoice_number, invoice_date, client, employee, profit, percent, share, amount}]`
  - `summary` `[{employee_id, employee, invoices, profit, amount}]` (only with seesAll, else `null`)
  - `employees` (only with seesAll)
  - `filters {from,to,employee_id}`, `seesAll`, `total`
- Links:
  - sidebar `{ icon:'💵', label:'العمولات', route:'/reports/commissions', permission:'reports.commissions' }` after «أرباح الموظفين»
  - dashboard card `{ icon:'💵', label:'عمولاتي', route:'/reports/commissions', module:'reports', permission:'reports.commissions' }`

- [ ] **Step 1:** Write the tests:
  - `test_sales_sees_only_own_shares`
  - `test_admin_sees_summary_per_employee_and_can_filter`
  - `test_excludes_unapproved_and_deleted_invoices`
  - `test_period_uses_invoice_date`
  - `test_without_permission_forbidden`
- [ ] **Step 2:** Run it. Expected: FAIL.
- [ ] **Step 3:** Implement the controller, route, page (model on `Reports/EmployeeProfit.vue`), and links.
- [ ] **Step 4:** Run it, `RouteAuthorizationTest`, and `npm run build`. Expected: PASS / exit 0.
- [ ] **Step 5:** Commit: `feat(reports): تقرير العمولات وعمولاتي`.

### Task 9: Whole-branch verification

- [ ] **Step 1:** Run the full suite `bash scripts/dtest.sh` (no path). Expected: OK with no failures; compare against `origin/main` if anything was already failing.
- [ ] **Step 2:** Run `npm run build`. Expected: exit 0.
- [ ] **Step 3:** Fresh-reviewer code review of `origin/main...HEAD` against the spec.
- [ ] **Step 4:** Fix the findings, re-run the suite, and commit.
- [ ] **Step 5:** Deploy only with the owner's go-ahead: back up the prod DB, run `scripts/deploy.sh`, then confirm the 3 permissions and the new columns exist on prod.
