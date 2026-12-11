# UBMS Panel Recommendations — Phase 0 Audit and Phase 1 Verification

**Audit date:** 2026-12-11
**Scope:** Phase 0 audit, approved Phase 1 dashboard/forecast reliability work, and the approved non-policy POS idempotency safeguard. VAT and discount behavior remain unchanged pending business rules. No production database was changed; hosted deployment was not verified.
**Approval gate:** Phase 1 is complete; Phase 2 has started with duplicate-checkout protection only. Financial-policy work and later phases remain pending.

## Status and evidence rules

Recommendation statuses use the requested vocabulary: **Pending**, **In Progress**, **Implemented**, **Tested**, and **Blocked**. “Tested” means the current repository baseline has relevant passing automated coverage; it does not mean every panel recommendation is complete. “In Progress” means the repository contains part of the capability but important panel requirements remain.

The audit is based on the checked-out source, migrations, routes, tests, deployment files, and README. No live Render or Supabase connection was made. Philippine tax and payroll rules were not independently verified against current official publications during this phase.

## Phase 0 safety baseline

- **Git:** Verification was performed from branch `panel-revisions`, HEAD `d05fedf` (`Improve UBMS performance and optimize system features`). `origin` points to `https://github.com/xxdjohncarl/ubms-system.git`. The user subsequently approved publishing these changes to the Render-configured branch; that approval is not evidence that a hosted deployment succeeded.
- **Stack:** Laravel 13.45.0, PHP 8.3.37, PHPUnit 12.5.48, Laravel Boost 2.11.1, Composer 2.11.3. The frontend is Blade with Vite 8 and Tailwind 4; the business UI also uses the existing `public/css/ubms.css`.
- **Phase 0 baseline tests:** `vendor/bin/phpunit` passed **93 tests / 592 assertions** on isolated in-memory SQLite.
- **Phase 1 verification:** **98 tests / 619 assertions** passed; focused dashboard tests passed **8/8** and settings/cache tests passed **5/5**. `phpunit.xml` keeps the suite on in-memory SQLite. A separate disposable SQLite file under the Windows temp directory was migrated and seeded for local HTTP/browser smoke checks; it is not the local business database or production Supabase.
- **Phase 2 safe subset:** POS checkout now uses a server-generated UUID idempotency token with a nullable unique database constraint. Replaying a completed checkout by the same cashier returns the original receipt without a second payment or stock movement; a different cashier cannot reuse that token. The focused POS suite passed **9 tests / 74 assertions**; the current full suite passed **102 tests / 652 assertions**. All 18 migrations ran on isolated SQLite.
- **Local POS browser transaction:** On the disposable verification database, created a verification product with 3 units opening stock, sold 1 unit as cashier for ₱100 cash, and verified the receipt values (₱89.29 VATable, ₱10.71 VAT, ₱0 change), stock balance 2, sales report total/payment ₱100, and dashboard sales ₱100. A cashier's sales-report request was denied with expected HTTP 403; administrator report access returned 200. Verification records exist only in the isolated temp database.
- **Local startup/browser check:** A local Laravel server was started on `http://127.0.0.1:8080` using the disposable SQLite database. Login and dashboard loaded; 19 authenticated module index/create pages returned HTTP 200. Expected role-denied checks returned HTTP 403. The browser reported no failed requests or JavaScript errors on the administrator route pass. A settings-test cache leak was fixed and rechecked.
- **Build/config checks:** Composer manifest validation passed with OpenSSL loaded. `npm.cmd run build` completed with Vite 8.4.2 and emitted the production manifest/assets. All 18 migrations ran on the disposable SQLite database. Docker was unavailable; PostgreSQL/Supabase and Render were not contacted.
- **PHP runtime caveat:** The default XAMPP CLI does not load OpenSSL, Fileinfo, GD, or EXIF. The tests and local web server required temporary process-level extension configuration; no PHP configuration or dependency manifest was changed for this.
- **Local data and recovery:** The existing `database/database.sqlite` was left untouched. Backup content and restoreability were not verified; create and test a current backup before any migration. No Supabase backup/restore point was verified.
- **Secrets and local files:** A local `.env` exists but was not opened. `.gitignore` and `.dockerignore` exclude `.env`, SQLite files, backups, `vendor`, and `node_modules`; `.env.example` contains placeholders. Do not copy secrets into this report or Git.
- **Deployment caution:** `render.yaml` currently specifies the `upgrade/render-supabase` branch and `autoDeployTrigger: commit`, while this checkout is `panel-revisions`. Confirm the intended Render branch and auto-deploy policy before any later deployment-related action.
- **Recovery requirement:** Before any database-related implementation, create a fresh protected backup of the actual source database and uploaded files, verify the target Supabase backup/recovery point, and test restore procedures in an isolated environment. No database operation is authorized by this audit.

## Recommendation register

### 1. System performance — **Tested (baseline), further work Pending**

- **Current implementation:** The last committed increment consolidates dashboard sales/count queries, filters stockout candidates in SQL, caches company settings, loads permission relations once per user instance, adds workload indexes, and optimizes product images. Existing modules commonly paginate and eager-load relations.
- **Required improvement:** Measure representative production-like page/query latency, distinguish Render Free cold starts from application/database time, and validate database connection latency in the selected Render/Supabase regions. Do not claim a wall-clock improvement without before/after measurements.
- **Affected files:** [DashboardController](./app/Http/Controllers/DashboardController.php), [User](./app/Models/User.php), [SystemSetting](./app/Models/SystemSetting.php), [SalesReportController](./app/Http/Controllers/Reports/SalesReportController.php), [performance-index migration](./database/migrations/2026_12_11_142703_add_dashboard_and_navigation_performance_indexes.php), [ProductImageOptimizer](./app/Services/Images/ProductImageOptimizer.php).
- **Database changes:** The additive dashboard/report index migration is present. No new database change is proposed in Phase 0.
- **Test evidence:** The full current suite passes, including the constant dashboard query-count test in [DashboardForecastTest](./tests/Feature/DashboardForecastTest.php) and repeated permission checks in [AuthenticationTest](./tests/Feature/AuthenticationTest.php). Local route timings were only smoke observations, not a comparable production performance benchmark.
- **Remaining:** No production timing, query plan, or Supabase-region measurement is available.

### 2. POS and cashier workflow — **In Progress**

- **Current implementation:** The interface already says “Add item.” Checkout validates quantities and payment, locks products, writes the sale/payment/ledger/audit rows in a transaction, and prevents insufficient stock. A server-generated UUID token and unique nullable `sales.checkout_token` now make repeated submissions return the existing receipt without repeating stock/payment effects. A token belonging to another cashier is rejected.
- **Required improvement:** Review cashier workflow and item lookup, determine whether barcode entry is required, and confirm the current role’s permitted void/return/service actions with the business.
- **Affected files:** [SaleController](./app/Http/Controllers/Sales/SaleController.php), [POS view](./resources/views/sales/create.blade.php), [RolePermissionSeeder](./database/seeders/RolePermissionSeeder.php), [PointOfSaleCheckoutTest](./tests/Feature/PointOfSaleCheckoutTest.php).
- **Database changes:** Additive migration [checkout token migration](./database/migrations/2026_12_11_200656_add_checkout_token_to_sales_table.php) adds a nullable UUID and unique index; old sales remain valid with `NULL`.
- **Test evidence:** Feature tests cover successful/repeated checkout, no second inventory/payment effect, cross-cashier token rejection, missing/malformed tokens, existing stock/payment validations, and authorization. The current POS suite passes 9 tests / 74 assertions; full suite passes 102 tests / 652 assertions.
- **Remaining:** Discount behavior and tax policy remain blocked on business decisions. Barcode/search acceptance criteria and concurrent behavior on PostgreSQL have not been verified.

### 3. VAT, tax, and discounts — **In Progress / Blocked on business and tax policy**

- **Current implementation:** `VatCalculator` uses a fixed 12% rate and splits VAT-inclusive amounts. POS and service billing store VAT values on completed sales. Discount columns exist but current checkout writes zero; no discount input or configurable exemption/rate is present.
- **Required improvement:** Confirm VAT registration, item/service taxability, VAT-inclusive/exclusive policy, discount authority, and rounding policy with the business and an appropriate Philippine tax adviser. Verify current treatment against official sources before implementation. Preserve historical transaction values and do not assume one rule applies to every item.
- **Affected files:** [VatCalculator](./app/Services/VatCalculator.php), [SaleController](./app/Http/Controllers/Sales/SaleController.php), [ServiceJobBillingService](./app/Services/ServiceJobBillingService.php), [sales schema migration](./database/migrations/2026_12_08_000003_create_sales_and_service_tables.php), [POS view](./resources/views/sales/create.blade.php).
- **Database changes:** Potentially additive settings/snapshots only after requirements are approved; no schema change is authorized yet.
- **Test evidence:** Existing POS and service billing tests pass, but do not cover the full tax-policy matrix or discounts.
- **Remaining:** Tax registration, exceptions, discount policy, and official-current-source verification are unresolved blockers. Existing source URLs in code/README are references, not proof of current compliance.

### 4. Product management and units — **In Progress**

- **Current implementation:** Product records support SKU, barcode, category, brand, unit, prices, reorder level, photo, specifications, description, stock tracking, and availability. Availability is used by sales and history-preserving deletion safeguards. Seeded units currently include Piece, Box, and Meter; units are stored in a configurable table.
- **Required improvement:** Confirm which visible fields/categories/status controls are genuinely unnecessary. Keep availability and historical records intact; add units only when the business uses them. Do not remove columns or records to simplify a form.
- **Affected files:** [ProductController](./app/Http/Controllers/Inventory/ProductController.php), [product form](./resources/views/inventory/products/form.blade.php), [ReferenceDataSeeder](./database/seeders/ReferenceDataSeeder.php), [inventory schema migration](./database/migrations/2026_12_08_000002_create_inventory_and_purchasing_tables.php).
- **Database changes:** No removal is recommended. Additional units are reference data, subject to approval.
- **Test evidence:** Product CRUD, stock safeguards, units, and image flows have baseline coverage in [InventoryManagementTest](./tests/Feature/InventoryManagementTest.php).
- **Remaining:** Panel’s preferred fields and actual unit list need business confirmation.

### 5. Warehouse/store stock — **Blocked**

- **Current implementation:** Inventory is a single `products.stock_on_hand` balance with an `inventory_movements` ledger. The migration/model/route scan found no warehouse, store-location, or per-location stock architecture.
- **Required improvement:** Agree on location definitions, which existing balances represent store/warehouse stock, transfer/receiving rules, and how historical balances should be attributed before designing a location model.
- **Affected files:** [inventory schema migration](./database/migrations/2026_12_08_000002_create_inventory_and_purchasing_tables.php), [Product](./app/Models/Product.php), [InventoryMovement](./app/Models/InventoryMovement.php), [ProductController](./app/Http/Controllers/Inventory/ProductController.php), [PurchaseOrderController](./app/Http/Controllers/Purchasing/PurchaseOrderController.php).
- **Database changes:** A location/stock-ledger migration and safe balance mapping would be required. Do not infer the destination of existing stock.
- **Test evidence:** Current single-balance inventory tests pass; no multi-location tests exist.
- **Remaining:** Mapping current stock to locations is a data/business decision and is a blocker.

### 6. Stock movement, transfers, and approvals — **Pending**

- **Current implementation:** Opening stock, adjustments, sales, service parts, and purchase receipts write inventory movements. Adjustments and stock-consuming operations are transactional. No warehouse-to-warehouse or warehouse-to-store transfer workflow or approval process was found.
- **Required improvement:** After location design is approved, implement source/destination selectors, quantity validation, row locking, balanced ledger entries, approval/idempotency rules, and audit history.
- **Affected files:** [ProductController](./app/Http/Controllers/Inventory/ProductController.php), [SaleController](./app/Http/Controllers/Sales/SaleController.php), [PurchaseOrderController](./app/Http/Controllers/Purchasing/PurchaseOrderController.php), [ServiceJobBillingService](./app/Services/ServiceJobBillingService.php), [inventory routes](./routes/web.php).
- **Database changes:** Location-aware transfer records/ledger references are expected; exact shape depends on recommendation 5.
- **Test evidence:** Existing stock adjustment, sale, receiving, and parts-usage tests pass. No transfer or approval tests exist.
- **Remaining:** Depends on location and role/approval policy decisions.

### 7. Procurement and receiving — **Tested (existing workflow)**

- **Current implementation:** Supplier and purchase-order management supports line costs, partial receipt, over-receipt rejection, and transactional stock increases. Receipt items preserve historical unit cost; a receipt also updates the product’s current purchase price. Destination stock is the single product balance.
- **Required improvement:** Retain the safe “stock only on receipt” behavior. Integrate destination location only after the inventory model is decided; review whether purchase costs should be editable at receipt versus fixed to the order.
- **Affected files:** [PurchaseOrderController](./app/Http/Controllers/Purchasing/PurchaseOrderController.php), [purchasing schema migration](./database/migrations/2026_12_08_000002_create_inventory_and_purchasing_tables.php), [PurchaseOrderReceivingTest](./tests/Feature/PurchaseOrderReceivingTest.php).
- **Database changes:** Location reference may be needed after approval; no current change proposed.
- **Test evidence:** Partial/final receipt and over-receipt tests pass.
- **Remaining:** No receiving-location selection until store/warehouse rules are confirmed.

### 8. Finance and sales reporting — **In Progress**

- **Current implementation:** The report shows date-filtered completed sales, daily totals, average sale, payment methods, and top products. Sale lines preserve historical `unit_cost`, and expense/payroll-rule tables exist in migrations.
- **Required improvement:** Add carefully reconciled gross sales, discounts/VAT, COGS and gross profit from historical sale-line costs, expenses/net income only where source data is complete, cashier/product performance, and suitable print/export. Distinguish recorded sales from received payments and refunds.
- **Affected files:** [SalesReportController](./app/Http/Controllers/Reports/SalesReportController.php), [sales report view](./resources/views/reports/sales/index.blade.php), [sales schema migration](./database/migrations/2026_12_08_000003_create_sales_and_service_tables.php), [settings/analytics migration](./database/migrations/2026_12_08_000005_create_settings_analytics_and_audit_tables.php).
- **Database changes:** Existing historical line costs are available; expense workflow/reporting is not present in the routes. Potential additions require validated definitions.
- **Test evidence:** Date filters and current sales summaries are tested; no profit, tax-summary, or expense-report tests exist.
- **Remaining:** Returns/refunds are not implemented in the inspected routes; historical expense coverage must be verified before net-profit claims.

### 9. Customer management — **In Progress**

- **Current implementation:** Customers have generated IDs and name/contact fields; the list is paginated. POS supports a walk-in customer. The schema also has address/notes and sales/service relationships; the current customer form shows name, email, phone, and address.
- **Required improvement:** Confirm which fields are needed for receipts/service requests. Preserve notes and historical relationships unless their purpose is resolved; do not delete customer records.
- **Affected files:** [CustomerController](./app/Http/Controllers/Sales/CustomerController.php), [customer view](./resources/views/customers/index.blade.php), [Customer](./app/Models/Customer.php), [sales/service schema migration](./database/migrations/2026_12_08_000003_create_sales_and_service_tables.php).
- **Database changes:** No destructive change recommended.
- **Test evidence:** Customer intake is covered in POS/service workflow tests.
- **Remaining:** The panel’s unclear handwritten field requires confirmation.

### 10. Service requests — **Tested (existing workflow), simplification Pending**

- **Current implementation:** Service jobs capture customer/device/problem/requested service/quote, have status history and assignments, track parts, and bill through the sales/payment tables with VAT. Closed/repeated billing and unauthorized job access are guarded.
- **Required improvement:** Review which fields are redundant with repair staff, preserve useful history, clarify valid job categories/status transitions, and ensure any added payment/report view reads the existing sales ledger rather than double-counting revenue.
- **Affected files:** [ServiceJobController](./app/Http/Controllers/Services/ServiceJobController.php), [ServiceJobBillingService](./app/Services/ServiceJobBillingService.php), [service create view](./resources/views/services/create.blade.php), [service schema migration](./database/migrations/2026_12_08_000003_create_sales_and_service_tables.php).
- **Database changes:** None identified for the requested form simplification.
- **Test evidence:** Assignment, status, parts, billing, and duplicate-billing tests pass in [ServiceJobWorkflowTest](./tests/Feature/ServiceJobWorkflowTest.php).
- **Remaining:** Confirm panel-approved service fields and categories before editing UI.

### 11. Technician history and payments — **In Progress**

- **Current implementation:** Technician role/position, job assignments, updates, parts usage, and service history are represented. Employee records have an optional per-repair service-fee field.
- **Required improvement:** Verify technician history access and provide authorized performance/payment records if required. The per-repair fee field is not currently used in a payout calculation or technician payment ledger; keep technician compensation distinct from customer sales.
- **Affected files:** [ServiceJobController](./app/Http/Controllers/Services/ServiceJobController.php), [Employee](./app/Models/Employee.php), [EmployeeController](./app/Http/Controllers/Hr/EmployeeController.php), [employee form](./resources/views/employees/form.blade.php), [ServiceJobWorkflowTest](./tests/Feature/ServiceJobWorkflowTest.php).
- **Database changes:** A separate technician earning/payment record may be required if approved; do not reinterpret service revenue as technician compensation.
- **Test evidence:** Assigned-job boundaries and service billing are tested; technician payout/history reporting is not.
- **Remaining:** Define whether and how the optional repair fee is earned, approved, and paid.

### 12. HR attendance — **In Progress**

- **Current implementation:** Employee work schedules and holidays exist. Attendance is entered/updated manually with time-in/out, late/overtime minutes, status, and a unique employee/date constraint. Tests cover recording/updating, future-date rejection, and read-only authorization.
- **Required improvement:** Derive lateness from the effective schedule where appropriate; handle overnight shifts, holidays, approved leave, weekends, and non-working days correctly. Do not infer absence from a missing row without a scheduled workday rule. Define verified attendance-to-payroll effects.
- **Affected files:** [AttendanceController](./app/Http/Controllers/Hr/AttendanceController.php), [EmployeeController](./app/Http/Controllers/Hr/EmployeeController.php), [attendance schema migration](./database/migrations/2026_12_08_000004_create_hr_and_payroll_tables.php), [AttendanceManagementTest](./tests/Feature/AttendanceManagementTest.php).
- **Database changes:** Existing schedule/attendance structures may be sufficient; any generated attendance/absence state needs explicit review.
- **Test evidence:** Existing manual attendance cases pass; schedule-derived lateness/absence and payroll integration are not tested.
- **Remaining:** Business rules for grace periods, holidays, and absence determination are needed.

### 13. Payroll and statutory calculations — **In Progress / Blocked on verification**

- **Current implementation:** Semi-monthly payroll, manual overtime/holiday/allowances/deductions, advance installments, employer contribution storage, payslip data, and statutory calculation snapshots exist. SSS, PhilHealth, Pag-IBIG, and BIR logic is hard-coded in [PayrollCalculationService](./app/Services/Hr/PayrollCalculationService.php), with source URLs and some effective-date metadata.
- **Required improvement:** Independently verify current official schedules, caps, effective dates, employee/employer split, eligibility, and annual tax treatment; move rates into effective-dated tables/configuration only after sign-off. Verify actual payroll examples with a qualified payroll professional. Integrate verified attendance only after recommendation 12 rules are approved.
- **Affected files:** [PayrollCalculationService](./app/Services/Hr/PayrollCalculationService.php), [PayrollController](./app/Http/Controllers/Hr/PayrollController.php), [payroll migration](./database/migrations/2026_12_08_000004_create_hr_and_payroll_tables.php), [employer contributions migration](./database/migrations/2026_12_09_135644_add_employer_contributions_to_payroll_table.php), [PayrollManagementTest](./tests/Feature/PayrollManagementTest.php).
- **Database changes:** Effective-dated contribution tables may be appropriate, but must be additive and preserve payroll calculation snapshots.
- **Test evidence:** Current hard-coded calculation tests pass; this is not legal/compliance certification.
- **Remaining:** Current rates and business policies need official-source/accountant verification before representing payroll as compliant.

### 14. Predictive analytics — **Tested (bounded Phase 1 behavior); representative accuracy Pending**

- **Current implementation:** The dashboard requires seven active completed-sale days in the last 28 full days. It evaluates a 28-day average, previous-week baseline, and weighted four-week average against chronological, non-overlapping 7-day holdouts; it selects the lowest-MAE method only after at least four valid windows. Missing calendar dates are represented as zero sales. Stockout estimates require three distinct usage days per product and distinguish insufficient history from sufficient history with no near-term candidate.
- **Affected files:** [DashboardController](./app/Http/Controllers/DashboardController.php), [SalesForecastService](./app/Services/Analytics/SalesForecastService.php), [dashboard view](./resources/views/dashboard.blade.php), [DashboardForecastTest](./tests/Feature/DashboardForecastTest.php).
- **Database changes:** None necessarily required; preserve actual sales and movement records.
- **Test evidence:** Focused feature tests verify no-history and one-day suppression, the seven-day threshold, an 84-day chronological fixture with eight valid windows and selection of the lowest-MAE baseline, insufficient product usage, and the sufficient-history/no-risk state. At Phase 1 completion, the suite passed 98 tests / 619 assertions; the current full suite passes 102 tests / 652 assertions.
- **Remaining:** Forecast accuracy is not established on representative business history; local zero-data dashboard was checked, but a realistic production dataset, gap-heavy series, and longer history were not benchmarked. Do not treat backtest metrics as a guarantee.

### 15. Advanced analytics — **Pending**

- **Current implementation:** Current report covers sales/payment/product counts; attendance and payroll have their own basic summaries. An analytics permission exists, but no dedicated analytics route/module was found. Expense schema exists without an inspected expense workflow.
- **Required improvement:** Prioritize useful sales/profit/inventory/employee insights backed by complete records; define consistent fast/slow-moving thresholds and date ranges. Clearly explain methods and insufficient-data limitations.
- **Affected files:** [routes](./routes/web.php), [SalesReportController](./app/Http/Controllers/Reports/SalesReportController.php), [sales report view](./resources/views/reports/sales/index.blade.php), attendance/payroll controllers and views.
- **Database changes:** Depends on agreed data definitions; avoid duplicating existing transaction records.
- **Test evidence:** Existing module-specific tests pass; requested cross-domain analytics are not tested.
- **Remaining:** Agree priorities and definitions; do not present incomplete expense/attendance data as complete.

### 16. Dashboard corrections — **Tested (Phase 1 scope)**

- **Current implementation:** Sales Today filters completed sales; the active employee count and supporting copy now both describe employees. Dashboard shows an explicit minimum sales-history state and distinguishes insufficient stockout history from no near-term prediction when history is sufficient.
- **Remaining improvement:** Confirm the business timezone because `.env.example` defaults to UTC.
- **Affected files:** [dashboard view](./resources/views/dashboard.blade.php), [DashboardController](./app/Http/Controllers/DashboardController.php), [DashboardForecastTest](./tests/Feature/DashboardForecastTest.php), [.env.example](./.env.example).
- **Database changes:** None identified.
- **Test evidence:** Feature tests cover the corrected employee copy and empty/insufficient/sufficient states. Browser smoke checks rendered the dashboard successfully using isolated SQLite data.
- **Remaining:** Business timezone decision is still open.

### 17. Demonstration data — **Pending**

- **Current implementation:** `DatabaseSeeder` installs role/permission and reference data only. It does not create realistic sample business transactions. README states no default administrator credentials are seeded.
- **Required improvement:** If desired, create a separate idempotent demo seeder and explicit isolated-demo instructions; never invoke it on live Supabase.
- **Affected files:** [DatabaseSeeder](./database/seeders/DatabaseSeeder.php), [ReferenceDataSeeder](./database/seeders/ReferenceDataSeeder.php), factories and tests.
- **Database changes:** Demo-only rows in a separate test/demo database; no production seeding.
- **Test evidence:** No demo-data seeder tests exist.
- **Remaining:** Confirm whether a demo dataset is desired and its scope.

### 18. Roles, permissions, and security — **Tested (baseline), review Pending**

- **Current implementation:** Routes use backend permission middleware; seeded roles include administrator, cashier, technician, and HR staff. Tests cover authorization boundaries, account controls, and sensitive employee salary access.
- **Required improvement:** Map each real job responsibility to least-privilege permissions. Review cashier `sales.void`/`sales.return` grants (no corresponding routes were found), technician payment access, and any new warehouse/finance roles. Preserve audit logging and current accounts.
- **Affected files:** [RolePermissionSeeder](./database/seeders/RolePermissionSeeder.php), [EnsurePermission](./app/Http/Middleware/EnsurePermission.php), [routes](./routes/web.php), [AuthenticationTest](./tests/Feature/AuthenticationTest.php), [UserAdministrationTest](./tests/Feature/UserAdministrationTest.php).
- **Database changes:** Role/permission updates should use the existing seeder/update path; no data deletion.
- **Test evidence:** Permission, authentication, and user-management tests pass.
- **Remaining:** Confirm organizational role matrix before changing grants.

### 19. UI and usability — **Pending**

- **Current implementation:** Existing Blade templates and custom CSS provide the current branded interface; no frontend framework replacement is indicated. “Add item” terminology is already present in POS.
- **Required improvement:** Limit changes to agreed form simplification, search/scan usability, validation/empty states, and accessibility while preserving layout, colors, navigation, and branding. Review on actual rendered pages before accepting UI changes.
- **Affected files:** Existing `resources/views/**`, `public/css/ubms.css`, and existing JS entry.
- **Database changes:** None by default.
- **Test evidence:** Current feature tests cover rendered content in some modules; no browser-based visual regression suite is installed.
- **Remaining:** Panel-approved wording and a visual review are needed.

### 20. Testing and PostgreSQL verification — **In Progress**

- **Current implementation:** The full PHPUnit baseline passes on in-memory SQLite and includes representative authentication, sales/POS, inventory, receiving, service, HR, payroll, reporting, and importer tests.
- **Required improvement:** Add focused tests with each approved feature; validate PostgreSQL-specific behavior against an isolated disposable PostgreSQL database before release. Never point automated tests or destructive test migrations at production Supabase.
- **Affected files:** `tests/Feature/**`, `phpunit.xml`, relevant migration/query files.
- **Database changes:** Tests must use isolated databases; no production data.
- **Test evidence:** 102 tests / 652 assertions passed on isolated SQLite; all 18 migrations ran on a disposable SQLite file. Login, dashboard, and 19 administrator module pages rendered locally.
- **Remaining:** PostgreSQL/Supabase, Docker image/runtime, Render, S3 storage, browser replay of a duplicate POS submission, broader cross-module workflows, and production-like data have not been verified.

### 21. Render/Supabase deployment — **In Progress**

- **Current implementation:** A Render Dockerfile/Blueprint targets Supabase PostgreSQL and S3-compatible private storage; startup validates environment settings and may run pending migrations. Production secrets are configured outside source control.
- **Required improvement:** Keep deployment unchanged until approved features/tests are ready; confirm Render branch/auto-deploy configuration, database pooler/network settings, persistent recovery, storage policies, and production health checks.
- **Affected files:** [render.yaml](./render.yaml), [Dockerfile.render](./Dockerfile.render), [Render entrypoint](./docker/render-entrypoint.sh), [database config](./config/database.php), [filesystem config](./config/filesystems.php), [deployment guide](./RENDER_SUPABASE_DEPLOYMENT.md).
- **Database changes:** No production migration during Phase 0.
- **Test evidence:** Local build/startup completed with isolated SQLite; Docker CLI and hosted credentials were unavailable, so deployment was not attempted.
- **Remaining:** `render.yaml` configures automatic deployment from `upgrade/render-supabase` on each commit. The user approved pushing the verified changes to that branch; the hosted build and runtime still require verification.

### 22. Research alignment and evaluation — **Pending**

- **Current implementation:** Existing operational modules provide a foundation for finance, HR, inventory, procurement, and predictive planning.
- **Required improvement:** Map each approved feature to the stated research questions and gather reproducible evidence for usability, reliability, forecast accuracy, and performance. Do not fabricate survey results, evaluation scores, or forecast accuracy.
- **Affected files:** Relevant feature modules/tests plus this register.
- **Database changes:** None by default.
- **Test evidence:** Baseline automated tests are evidence of tested code paths, not a usability study or system-wide accuracy score.
- **Remaining:** Define evaluation instruments, test population, dataset, and acceptance criteria with the capstone team.

## Proposed implementation plan (approval required)

1. **Phase 1 — Performance and dashboard: COMPLETE for approved scope.** Fixed employee supporting copy; added forecast and stockout-history sufficiency states; added chronological baseline comparison/backtesting; verified with focused/full tests and local browser smoke tests. Real-dataset accuracy and production performance measurement remain pending.
2. **Phase 2 — POS and financial rules: IN PROGRESS (safe subset).** Duplicate checkout submission is protected by idempotency. Confirm business and tax policy before adding discounts or changing VAT; barcode/search behavior and role policy also need agreement.
3. **Phase 3 — Products and inventory:** Confirm approved product fields/units and location model; design safe, reversible migration/backfill plans before coding.
4. **Phase 4 — Procurement and reporting:** Preserve partial receiving; add location-aware receiving only after Phase 3; improve historical-cost profit and expense reporting.
5. **Phase 5 — Customers and services:** Simplify only confirmed redundant fields; complete technician history/compensation requirements without double-counting sale income.
6. **Phase 6 — HR and payroll:** Agree attendance policy; verify official statutory schedules and payroll examples before changing calculations.
7. **Phase 7 — Analytics and demo:** Add only useful, measurable analytics; optionally create an isolated, idempotent demo-data path.
8. **Phase 8 — Quality assurance:** Run isolated SQLite and PostgreSQL tests, visual regression/manual checks, security review, Docker/Render validation, and deployment/recovery rehearsal.

### Approval and blocking decisions

Phase 1 was explicitly approved and completed within its bounded scope. Phase 2 has started only with the non-policy idempotency safeguard. Phases 3–8 have not started. Before financial-policy or other database-related work, provide/confirm:

1. A current protected backup and a verified restore path for the source database and uploaded files.
2. The store/warehouse locations and how existing on-hand stock maps to them.
3. Business VAT registration/taxability and discount policy, reviewed against current official requirements.
4. Payroll policy and approved current statutory tables/examples from a qualified source.
5. Attendance grace-period, scheduled-day, holiday, and absence rules.
6. Whether Render auto-deploy should remain enabled and which branch is authoritative.

Once these decisions are available, approve the specific phase to begin. Until then, preserve the current application, records, deployment, and UI.
