# UBMS Final System Verification

**Verification updated:** 2026-12-12
**Branch:** `panel-revisions`
**Overall status:** **NOT READY for complete capstone sign-off or deployment approval.** The current implemented application starts locally and its existing automated suite passes, but several requested workflows are not implemented and PostgreSQL, Docker, Render, and production data were not tested.

## Safety and verification scope

- PHPUnit was run with the repository's `phpunit.xml`, which configures SQLite `:memory:` for tests.
- A separate disposable SQLite database at `%TEMP%\ubms-system-verification-20261211.sqlite` was migrated, seeded with reference/role data, and used by a local web server. The local business database was not migrated or reset.
- No production Supabase connection, migration, write, or reset was performed. This report documents local verification only; a Git push or Render auto-deploy does not establish a successful hosted deployment.
- The temporary test database contains only generated verification users and the normal seeded role/reference data. It is not production data.
- The local app server remains available at [http://127.0.0.1:8080](http://127.0.0.1:8080) for manual testing. It uses the disposable SQLite database and `APP_ENV=testing`.

## Startup and build

| Check | Status | Evidence |
|---|---|---|
| PHP, Composer, Node | PASS | PHP 8.3.37, Composer 2.11.3, Node 24.19.0, npm 11.17.0 detected. |
| Composer manifest | PASS | `composer validate --no-check-publish` passed when OpenSSL was enabled. |
| Laravel boot | PASS | Laravel 13.45.0; local server started and served requests on `127.0.0.1:8080`. |
| Isolated SQLite connectivity | PASS | Server connected to the separate temp SQLite database; `database.default` resolved to `sqlite`. |
| Migrations | PASS | All 18 repository migrations applied to the isolated SQLite file; `migrate:status` showed all 18 as ran. |
| Seeders | PASS (isolated only) | `DatabaseSeeder` seeded role/permission and reference data in the disposable database. |
| Production Vite build | PASS | `npm.cmd run build` completed with Vite 8.4.2 and wrote `public/build/manifest.json` and compiled assets. |
| Docker image/startup | NOT TESTED | Docker CLI is not installed in this environment. |
| Supabase/PostgreSQL and Render | NOT TESTED | No hosted credentials or live connection was used. |

The default XAMPP PHP CLI lacks OpenSSL, Fileinfo, GD, and EXIF. The first HTTP request failed with an OpenSSL PHP runtime error. A temporary per-process PHP INI scan directory under `%TEMP%` enabled the installed extension DLLs; the server and tests then ran. This required no source, dependency, or permanent PHP configuration change.

## Automated test results

- Full PHPUnit suite: **102 tests passed, 652 assertions**.
- Focused dashboard forecast suite: **8 tests passed, 40 assertions**.
- Focused system settings/cache suite: **5 tests passed, 20 assertions**.
- Focused POS checkout suite: **9 tests passed, 74 assertions**.
- Coverage areas include authentication/permissions, inventory movements, purchasing receipts, POS checkout, service jobs/billing, attendance, leave, payroll, sales reports, system settings, and user administration.
- The dashboard query-count test passed with both the baseline and expanded catalog, confirming query count remained constant in that test scenario.

The suite tests Laravel request behavior using isolated SQLite; it is not proof of PostgreSQL locking behavior, production concurrency, or every browser form interaction.

## Local browser smoke tests

**Login:** PASS — `GET /login` returned HTTP 200 and rendered the sign-in form.
**Dashboard:** PASS — administrator login succeeded and `GET /dashboard` returned HTTP 200, showing empty-data forecast and stockout states.
**Module pages:** PASS — 19 authenticated administrator index/create pages returned HTTP 200:

- Dashboard
- Inventory list and product creation
- Purchase orders, order creation, suppliers
- Sales list and POS creation
- Service list and job creation
- Customers
- Employees list and employee creation
- Attendance, payroll, leave
- Sales report
- User administration and system settings

Expected role checks also behaved correctly:

| Local role | Allowed page result | Denied page result |
|---|---|---|
| Cashier | POS creation: 200 | Payroll and system settings: 403 |
| Technician | Service jobs: 200 | POS and payroll: 403 |
| HR staff | Employees, attendance, payroll: 200 | POS: 403 |

The normal administrator smoke pass had no browser JavaScript errors or failed network requests. The browser reported 403 responses during role checks; these were the expected permission-denial responses. The existing `public/css/ubms.css` loaded, and the sidebar's computed background remained the existing dark-blue gradient. No visual redesign was made.

**Additional local POS browser transaction:** PASS on the isolated verification SQLite database. An administrator created a temporary verification product with 3 units of opening stock; a cashier completed a one-unit cash sale for ₱100. The receipt showed ₱89.29 VATable sales, ₱10.71 included VAT, ₱100.00 tendered, and ₱0.00 change. The inventory page showed 2.000 units remaining, the sales report showed one completed ₱100.00 sale/payment, and the dashboard showed ₱100.00 sales today. The cashier's attempted sales-report access returned the expected 403; the administrator report access returned 200. This is controlled test data only and is not production or local business data.

Single-pass local browser navigation observations were approximately 0.61–1.46 seconds per page after startup. These figures include local development-server and browser automation overhead; they are not a production benchmark and do not separate PHP, database, network, or Render cold-start time.

## Module and integration verification

| Area | Status | Evidence and limits |
|---|---|---|
| Dashboard | PASS (bounded) | Browser render and tests cover totals, empty history, thresholds, backtesting, stockout states, and stable query count. |
| Inventory | PASS (current workflow) | Feature tests cover product pages, stock adjustments, movement entries, no-negative-stock handling, filters, photos, and authorization. |
| Purchasing | PARTIAL | Tests cover supplier/order pages, partial and final receiving, stock/cost updates, and rejection of over-receiving. No purchase-approval workflow or warehouse destination exists. |
| Sales & POS | PARTIAL | Tests cover checkout, cash change, stock deduction, failed-checkout atomicity, payment validation, permissions, and replay protection. No discount input is present. |
| Service jobs and customers | PASS (current workflow) | Tests cover intake, assignment, parts, completion, billing, payment, insufficient stock/tender, and duplicate service billing prevention. |
| Employees and HR | PARTIAL | Employee management, authorization, service-fee field, schedules, and sensitive salary access have feature coverage. Full end-to-end HR business acceptance was not performed. |
| Attendance | PARTIAL | Manual record/update, future-date validation, and authorization are tested. Automatic absence/schedule-derived rules and payroll effects are not verified. |
| Leave | PASS (current workflow) | Feature tests cover balances, scheduled-day accounting, manager then HR review, authorization, rejection reasons, and holidays. Payroll linkage is not verified. |
| Payroll | PARTIAL / BLOCKED on policy verification | Payroll calculations, advances, caps/floors, snapshots, and authorization have tests. Current SSS, PhilHealth, Pag-IBIG, and BIR rules were not checked against current official sources or certified by a payroll professional. |
| Sales reporting | PASS (current report) | Report period, completed-sale summaries, invalid date range, and authorization are covered. Profit/expenses and full financial reconciliation are not. |
| User administration | PASS (current workflow) | Account creation/role assignment, disablement, password strength, self-disable protection, and authorization are tested. |
| System settings | PASS (current workflow) | Settings rendering/update, audit trail, validation, and output escaping are tested. A test-cache isolation defect found during verification was fixed (see below). |
| Predictive analytics | PASS (bounded Phase 1 behavior) | Feature tests verify insufficient history, one-day suppression, seven active days, an 84-day chronological fixture with eight valid windows, lowest-MAE method selection, and stockout-history states. Accuracy on representative business data is NOT TESTED. |
| Advanced analytics | NOT IMPLEMENTED | `route:list --path=analytics` found no dedicated analytics route. Profit, expenses, fast/slow movers, lateness, and absence analytics are not available as a dedicated module. |

### Requested transaction chains

- **Supplier → purchase order → receiving → inventory movement:** Partial pass through existing receiving feature tests. Purchase approval and warehouse inventory are not implemented.
- **Warehouse ↔ store/warehouse transfers:** BLOCKED — no warehouse/location or transfer model, route, or approval workflow was found.
- **Inventory → POS → payment/receipt → stock movement → report/dashboard:** PASS for one controlled local browser transaction: created product/opening stock, sold one unit, confirmed receipt/tender/VAT, saw stock reduce from 3 to 2, and reconciled ₱100.00 in sales report and dashboard. Automated feature tests separately verify duplicate submission protection. Discount handling is absent, and this is not a production-data or PostgreSQL concurrency test.
- **Customer → service → technician → completion → billing:** PASS for the implemented workflow according to `ServiceJobWorkflowTest`; duplicate service billing is rejected. Technician payout and full profit reporting are not implemented.
- **Employee → attendance/leave → payroll:** PARTIAL — the modules are individually tested, but approved leave/attendance deductions flowing into payroll were not demonstrated end to end.
- **Government contributions and income tax:** BLOCKED on current-rule verification; passing formula tests establish application behavior, not legal correctness.
- **Concurrent transactions and database interruption recovery:** NOT TESTED against PostgreSQL. SQLite feature tests do not establish hosted row-locking/concurrency behavior.

## Predictive analytics and performance

- The dashboard suppresses the sales estimate until at least seven distinct completed-sale days exist in the last 28 full days.
- It compares the 28-day average, previous-week baseline, and weighted four-week average against chronological 7-day holdouts. It requires at least four valid windows before selecting the lowest-MAE method; zero-sales calendar dates are filled as zero.
- Stockout estimates require three distinct product usage dates in the last 28 full days. The dashboard distinguishes insufficient usage history from a sufficient-history set with no predicted near-term stockout.
- Automated tests prove these branches on controlled fixtures. No production-history accuracy score, PostgreSQL query plan, Supabase latency, Render cold-start measurement, or production performance comparison was produced.

## POS duplicate-submission protection

- The POS form receives a fresh UUID on each new checkout. Validation requires a UUID token.
- An additive migration adds `sales.checkout_token` as a nullable unique UUID. Existing sales remain valid and are not rewritten.
- Repeated requests from the same cashier return the existing receipt. The unique constraint provides a database-level race guard; the transaction rechecks the token after product locks and uses Eloquent's unique-conflict handling.
- Requests from another cashier using that token are rejected. Tests verify a replay creates only one sale, one payment, one sale movement, and a single stock deduction; missing/malformed tokens leave sale and stock data unchanged.
- Verification used SQLite only. Concurrent unique-conflict behavior has not been tested against PostgreSQL/Supabase.

## Errors found and addressed

1. **Local OpenSSL runtime failure:** The XAMPP PHP process did not load OpenSSL, causing a local HTTP 500 and preventing Composer/test subprocesses from using encryption. The existing extension DLLs were enabled only for the test/server processes; source dependencies were not altered.
2. **Test cache leakage:** The settings test could leave its XSS test fixture in Laravel's shared file cache, changing the local test server's company label after the suite. `SystemSettingsTest` now clears only `system-settings.company-profile` during teardown and primes the cache before testing invalidation. The targeted suite and full suite passed afterward; the local dashboard returned to its normal default company name.
3. **Route command option:** `route:list --compact` is unsupported by this installed Laravel version. Running `route:list --except-vendor` succeeded and listed 67 routes.
4. **POS duplicate submissions:** Repeated checkout requests previously had no request-level idempotency key. A nullable unique UUID, token validation, cashier ownership check, and replay behavior were added and covered by focused feature tests.

No application-level 500 was observed after the PHP extension configuration was corrected. No production database operation was made.

## Panel recommendation completion status

| Recommendation | Status |
|---|---|
| 1. System performance | PARTIAL — query-count regression passes; no production timing/region benchmark. |
| 2. POS and cashier workflow | PARTIAL — checkout replay protection tested; barcode/search and role policy remain unresolved. |
| 3. VAT, tax, and discounts | BLOCKED — business tax policy/current official verification required; discount workflow absent. |
| 4. Product management and units | PARTIAL — current CRUD and units tested; panel field/unit requirements need confirmation. |
| 5. Warehouse/store stock | BLOCKED — no location architecture or safe stock mapping. |
| 6. Stock movement, transfers, approvals | PARTIAL — current movements tested; transfers and approvals absent. |
| 7. Procurement and receiving | PARTIAL — receipts tested; approval and destination warehouse absent. |
| 8. Finance and sales reporting | PARTIAL — sales summary exists; profit/expenses/full reconciliation absent. |
| 9. Customer management | PARTIAL — customer workflow tested; panel field requirements unresolved. |
| 10. Service requests | PASS for existing workflow tests; panel simplification remains pending. |
| 11. Technician history and payments | PARTIAL — assignments/history tested; payout model absent. |
| 12. HR attendance | PARTIAL — manual attendance tested; business rules and payroll integration unresolved. |
| 13. Payroll/statutory calculations | BLOCKED on official-current rules/professional review. |
| 14. Predictive analytics | PASS for bounded behavior and tests; real-world forecast accuracy NOT TESTED. |
| 15. Advanced analytics | NOT IMPLEMENTED as a dedicated module. |
| 16. Dashboard corrections | PASS for approved Phase 1 scope; business timezone remains unresolved. |
| 17. Demonstration data | NOT IMPLEMENTED; no safe demo transaction seeder. |
| 18. Roles, permissions, and security | PARTIAL — existing permission tests pass; full business role matrix review remains. |
| 19. UI and usability | PARTIAL — existing design preserved and rendered; full panel/browser usability review not performed. |
| 20. Testing and PostgreSQL verification | PARTIAL — 102-test SQLite suite and 18 migrations pass; PostgreSQL not tested. |
| 21. Render/Supabase deployment | NOT TESTED — Docker unavailable; hosted resources untouched. |
| 22. Research alignment and evaluation | NOT TESTED — acceptance/evaluation criteria and study evidence not supplied. |

See [PANEL_RECOMMENDATIONS.md](./PANEL_RECOMMENDATIONS.md) for the audit details and remaining decisions.

## Manual access for local inspection

Open [http://127.0.0.1:8080/login](http://127.0.0.1:8080/login). These generated accounts exist **only in the disposable local verification database**:

| Role | Email |
|---|---|
| Administrator | `verification-admin@ubms.local` |
| Cashier | `verification-cashier@ubms.local` |
| Technician | `verification-technician@ubms.local` |
| HR staff | `verification-hr@ubms.local` |

These generated accounts exist only in the disposable verification database; their credentials are not included in this repository. Sign out between roles to inspect each permission set. Existing business accounts and secrets were not read or changed.

## Final readiness decision

**NOT READY for complete capstone approval or deployment.** The application can be inspected locally, and implemented workflows have broad SQLite feature coverage. The complete requested business system cannot be certified because warehouse and transfer workflows, purchase approvals, discounts, dedicated advanced analytics, and verified statutory calculations are absent or unresolved. PostgreSQL/Supabase, Docker, Render, S3, production-scale performance, concurrent checkout behavior, and complete browser write-form workflows remain unverified.

This report records local verification only; the Render build and hosted runtime remain unverified. Keep the disposable local server running for inspection at port 8080; stop it with Ctrl+C in its PowerShell server session when finished.
