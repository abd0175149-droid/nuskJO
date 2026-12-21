# Own Receipts, Disbursements and Clients — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Each employee sees only the receipts and disbursements they created, and only "their" clients. Holders of the new `*.view_all` permissions (the admin by default) see everything.

**Architecture:**
- An explicit `visibleTo(User)` scope on `Receipt`, `Disbursement` and `Client`. The rule lives in `App\Support\RecordVisibility`, modelled on `InvoiceVisibility`.
- Each screen and each by-id route applies it in controller code, because prod runs `AUTHZ_MODE=log`.
- There is no global scope: accounting, balances and FIFO keep reading every record.

**Tech Stack:** Laravel 13 / PHP 8.3 / SQLite, Inertia + Vue 3, PHPUnit via `bash scripts/dtest.sh`.

**Spec:** docs/superpowers/specs/2026-12-21-own-records-visibility-design.md

## Global Constraints

- **New permissions**, added by migration only (`updateOrInsert` and `insertOrIgnore`; never `sync`; never run `RolePermissionSeeder` on prod), all granted to `admin`:
  - `receipts.view_all` «عرض كل سندات القبض»
  - `disbursements.view_all` «عرض كل سندات الصرف»
  - `clients.view_all` «عرض كل العملاء»
- **An invisible record is not found:** `abort(404)`.
- **A client is visible** when any of these holds:
  - `created_by` = the user;
  - `employee_id` = the user's employee;
  - an invoice on the client is visible to the user (`InvoiceVisibility::constrain`);
  - a receipt on the client was created by the user.

  A user without an employee record never matches `employee_id`.
- **Searches** with `orWhere`/`orWhereHas` are grouped inside one `where(fn ...)`.

## Review Focus

1. **Grouped searches.** Searching a colleague's client name in the receipts, disbursements and clients lists must return nothing. Tests in Tasks 2 and 3.
2. **No employee record, or a client with no employee.** A user without an employee record must not match clients whose `employee_id` is NULL. Test in Task 1.
3. **Receipts for a client the user can't see.** Saving a receipt for a client the user does not see must be refused; nothing is created. Test in Task 2.
4. **The exact-phone path.** An employee who saves an invoice with a colleague's client's full phone number reuses that client, not a duplicate, and then sees the client. Test in Task 3.
5. **Self-assignment through client edit.** In log mode, a sales user cannot edit a client to make themselves its employee. Test in Task 3.

---

### Task 1: Permissions, visibility rule, scopes

**Files:**
- Create: `database/migrations/2026_12_21_000001_own_records_view_all_permissions.php`, `app/Support/RecordVisibility.php`
- Modify: `app/Models/Receipt.php`, `app/Models/Disbursement.php`, `app/Models/Client.php`, `database/seeders/RolePermissionSeeder.php`, `docs/README.md`
- Test: `tests/Feature/Visibility/RecordVisibilityTest.php`

**Interfaces:**
- Produces:
  - `RecordVisibility::seesAll(User $u, string $module): bool` (`$module` ∈ `receipts`, `disbursements`, `clients`)
  - `RecordVisibility::constrainOwned(Builder $q, User $u, string $module, string $table)`, which filters on `created_by`
  - `RecordVisibility::constrainClients(Builder $q, User $u, string $table = 'clients')`
  - `RecordVisibility::allows(Model $m, User $u): bool` and `authorize(Model $m, User $u): void` (404)
  - Model scopes `visibleTo(User)` on all three models

- [ ] **Step 1:** Write tests:
  - the migration grants the three slugs to admin only and keeps an existing custom grant;
  - receipts and disbursements are visible to their creator, and to admin;
  - client matrix: creator, assigned employee, visible-invoice holder, own-receipt holder, stranger;
  - a no-employee user does not match a NULL-`employee_id` client.

  Run and see them FAIL.
- [ ] **Step 2:** Implement. Add the seeder actions: `view_all` already has the label «عرض كل», so add `view_all` to the `clients`, `receipts` and `disbursements` modules. Add the spec and plan lines to `docs/README.md`.
- [ ] **Step 3:** `bash scripts/dtest.sh tests/Feature/Visibility/RecordVisibilityTest.php` → OK. Commit `feat(visibility): قاعدة من يرى السند والعميل`.

### Task 2: Receipts and disbursements screens

**Files:**
- Modify: `app/Http/Controllers/ReceiptController.php`, `app/Http/Controllers/DisbursementController.php`, `app/Http/Controllers/ReportController.php` (`dailySummary`)
- Test: `tests/Feature/Visibility/OwnVouchersTest.php`

- [ ] **Step 1:** Write tests:
  - the index lists only own vouchers, with grouped search;
  - `print` of a colleague's voucher → 404;
  - the receipt index `clients` prop holds only visible clients;
  - `POST /receipts` with an invisible `client_id` is refused (error, no row);
  - the daily summary scopes vouchers by `*.view_all`, not by `isAdmin()`.

  Run and see them FAIL.
- [ ] **Step 2:** Implement.
- [ ] **Step 3:** Run the test file → OK. Commit `fix(vouchers): الموظف يرى سنداته وحده`.

### Task 3: Clients screens

**Files:**
- Modify: `app/Http/Controllers/ClientController.php`, `app/Http/Controllers/InvoiceController.php` (index `clients` prop), `app/Http/Controllers/ReportController.php` (`clientsBalances`)
- Test: `tests/Feature/Visibility/OwnClientsTest.php`

- [ ] **Step 1:** Write tests:
  - the clients index lists only visible clients, with grouped search;
  - show, edit, update, destroy and print-statement of an invisible client → 404;
  - in log mode, `edit`/`update` without `clients.update` → 403;
  - the invoices page `clients` prop holds visible clients only;
  - `clientsBalances` holds visible clients only;
  - an invoice saved with a colleague's client's full phone reuses that client, and the client then becomes visible.

  Run and see them FAIL.
- [ ] **Step 2:** Implement.
- [ ] **Step 3:** Run the test file → OK. Commit `fix(clients): الموظف يرى عملاءه وحده`.

### Task 4: Whole-branch verification

- [ ] **Step 1:** Full suite `bash scripts/dtest.sh` → OK. Then `npm run build` → exit 0.
- [ ] **Step 2:** Add a CHANGELOG entry under [غير منشور] (أُضيف, تغيّر, أمن, upgrade note 43). Commit.
- [ ] **Step 3:** Fresh-reviewer review of `main...HEAD`. Fix Critical and Important findings with TDD.
- [ ] **Step 4:** Merge and deploy only with the owner's go-ahead (backup first).
