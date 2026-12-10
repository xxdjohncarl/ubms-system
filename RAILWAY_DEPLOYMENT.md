# Railway deployment: UBMS with PostgreSQL

This guide covers deploying the existing Laravel 13 application with PHP 8.3, Vite, and Railway PostgreSQL. The local SQLite database is retained as the source for a one-time, verified data import. The Railway app uses PostgreSQL for application data and a Railway volume only for uploaded public files and the temporary import backup.

## What changed

- `Dockerfile` uses Node 24 to build Vite assets and PHP 8.3 to serve Laravel, installs `pdo_pgsql` for production, and retains `pdo_sqlite` solely to read the SQLite backup during import.
- `docker/railway-entrypoint.sh` now requires PostgreSQL, validates Railway environment settings, keeps `/data/public` persistent for uploaded files, runs Laravel migrations, and starts Apache on Railway's dynamic `PORT`. It no longer creates or expects a SQLite database file.
- `app/Console/Commands/ImportSqliteToPostgres.php` and `app/Services/Database/SqliteToPostgresImporter.php` provide a one-time, explicit import command. It validates source integrity, matching migration/table/column/foreign-key structure, locks the target tables, refuses a non-empty target, copies original IDs/data, verifies row counts, and resets PostgreSQL sequences. The command is never run during application startup.
- `bootstrap/app.php` discovers the new Artisan command.
- `.env.example`, `.gitignore`, `README.md`, and this guide describe the PostgreSQL deployment and protect the local database backup from Git and Docker build contexts.

No UI, business modules, migrations, or seeders were removed. The existing PostgreSQL connection was already present in `config/database.php`; the Railway image and safe import workflow were the missing pieces.

## Before you begin

The local database at `database/database.sqlite` was backed up before code changes. The original pre-change backup is:

```text
database/database.sqlite.pre-postgres-20261210.bak
```

A later, integrity-checked import snapshot is:

```text
database/database.sqlite.pre-postgres-import-20261210.bak
```

Both backups passed `PRAGMA integrity_check`, contain 56 tables, and have no SQLite foreign-key violations. The later snapshot contains 261 rows. The live file changed while this work was in progress; the only table-count difference observed at comparison was one additional `cache` row, but I cannot prove what process wrote it. Both backups are intentionally excluded from Git and Docker. Before the final cutover, stop the local app, make a final consistent backup if there have been further business-data changes, and use that verified file. Keep an independent copy until Railway data is verified.

The codebase uses 16 Laravel migrations. The current SQLite database has users, roles/permissions, inventory, sales, employees/payroll, sessions, cache, queue, and migration tables. Its migration history is compatible with running the existing migrations on a new PostgreSQL database. The importer will stop rather than overwrite any existing business data.

## 1. Create a PostgreSQL service in Railway

1. Open your Railway project.
2. Select **New** (or the project canvas `+`) → **Database** → **Add PostgreSQL**.
3. Wait until the PostgreSQL service is healthy. Do not expose it publicly; the Laravel service can connect over Railway's private network.
4. Note the exact PostgreSQL service name. Railway provides `PGHOST`, `PGPORT`, `PGUSER`, `PGPASSWORD`, `PGDATABASE`, and `DATABASE_URL` on that service.

Official Railway references: [PostgreSQL](https://docs.railway.com/databases/postgresql) and [Railway variables](https://docs.railway.com/variables).

## 2. Connect the Laravel service

1. Add/connect the verified GitHub repository to a Railway service. Select the repository root and use its root `Dockerfile` (not Nixpacks and not `Dockerfile.vercel`).
2. On the Laravel service's **Variables** page, add the reference variable below. Change `Postgres` to the exact name of the Railway PostgreSQL service if you named it differently:

   ```text
   DB_CONNECTION=pgsql
   DB_URL=${{Postgres.DATABASE_URL}}
   ```

   Railway references the database service's private `DATABASE_URL`; do not paste a password or public connection URL into Git.
3. Attach one persistent volume to the Laravel service and set its mount path to `/data`. Laravel uses `/data/public` for product image uploads, and the same volume temporarily holds the SQLite backup during import. Do not use the volume as the PostgreSQL data directory.
4. Keep one replica while using local volume storage for uploads. A mounted volume is attached to one service instance; if you later need multiple app replicas, move uploads to shared object storage first.
5. Leave the service's **Start Command** and **Pre-deploy Command** empty. The Docker entrypoint applies pending Laravel migrations after service startup and then launches Apache. Do not add `migrate:fresh`, seeding, or a pre-deploy migration.
6. Do not create a public domain yet. The safe import should be completed and verified before users can write new records.

### Exact Laravel service variables

Set these on the **Laravel app service**, not the PostgreSQL service:

| Variable | Value |
| --- | --- |
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` |
| `APP_KEY` | Keep the current installation's key if continuing that installation. Store it as a Railway secret; never commit it or regenerate it during deploy. |
| `APP_URL` | The final public HTTPS URL, for example `https://your-service.up.railway.app`; set after enabling the Railway domain. |
| `DB_CONNECTION` | `pgsql` |
| `DB_URL` | `${{Postgres.DATABASE_URL}}` (use the actual PostgreSQL service name) |
| `LOG_CHANNEL` | `stderr` |
| `LOG_LEVEL` | `info` |
| `SESSION_DRIVER` | `database` |
| `SESSION_SECURE_COOKIE` | `true` |
| `SESSION_HTTP_ONLY` | `true` |
| `SESSION_SAME_SITE` | `lax` |
| `CACHE_STORE` | `database` |
| `QUEUE_CONNECTION` | `database` |
| `FILESYSTEM_DISK` | `local` |
| `PUBLIC_STORAGE_PATH` | `/data/public` |

Railway supplies `PORT` and `RAILWAY_VOLUME_MOUNT_PATH`; do not hardcode them. The entrypoint requires a volume at `/data` for persistent uploads and checks that the active database connection is PostgreSQL. Do not define SQLite `DB_DATABASE` for Railway.

If you prefer individual connection values instead of `DB_URL`, Railway's private service references can be mapped to Laravel's variables:

```text
DB_CONNECTION=pgsql
DB_HOST=${{Postgres.PGHOST}}
DB_PORT=${{Postgres.PGPORT}}
DB_DATABASE=${{Postgres.PGDATABASE}}
DB_USERNAME=${{Postgres.PGUSER}}
DB_PASSWORD=${{Postgres.PGPASSWORD}}
```

Use either `DB_URL` or the individual variables, not two conflicting sets. Railway variables are secret/configuration values; add them in the Railway UI or CLI, not to `.env.example`.

## 3. Deploy the application schema

After setting the database reference and `/data` volume, deploy the Laravel service. On startup, the container runs:

```sh
php artisan migrate --force
```

This runs the existing pending migrations on PostgreSQL. It does not reset tables, remove data, or run seeders. Wait until the deployment is healthy. Keep the public domain disabled and don't create new application records before importing the SQLite records.

The container includes `pdo_pgsql` for the live database and `pdo_sqlite` only for the explicit one-time import command. Local development remains SQLite through the local `.env`.

## 4. Import the verified SQLite backup

The import command is designed to fail closed. It checks the source backup, requires the PostgreSQL schema to match the migrations and SQLite source, and refuses if any PostgreSQL application table already contains rows. It copies IDs and records in foreign-key order, verifies counts, and updates generated ID sequences. PostgreSQL constraints remain enforced during inserts. It never imports/overwrites the `migrations` table and never runs seeders.

### Upload the backup to the `/data` volume

Install and authenticate with the [Railway CLI](https://docs.railway.com/cli), then from the repository root:

```powershell
railway link
railway volume files list /
railway volume files upload .\database\database.sqlite.pre-postgres-import-20261210.bak /import/database.sqlite
```

Check that the volume belongs to the Laravel service and is mounted at `/data`. The upload destination `/import/database.sqlite` is relative to that volume and becomes `/data/import/database.sqlite` inside the container.

### Dry-run before importing

Register an SSH key with Railway if prompted, then run:

```powershell
railway ssh -- php artisan ubms:import-sqlite-to-postgres /data/import/database.sqlite --dry-run
```

The dry run must report that the migration history/schema match and all non-migration PostgreSQL tables are empty. It prints row counts by table and writes no records. If it reports a mismatch or a non-empty table, stop. Do not try to work around the check by truncating or resetting the target.

### Run the import

Only after reviewing the dry-run results and confirming the Railway PostgreSQL service is new and empty:

```powershell
railway ssh -- php artisan ubms:import-sqlite-to-postgres /data/import/database.sqlite --force
```

The importer holds PostgreSQL table locks during the transaction so the web application cannot race the empty-target check. A failure rolls back inserted rows. Successful completion reports table row counts and resets PostgreSQL ID sequences.

After import, use the app shell/CLI to check `php artisan migrate:status`, then validate representative login, user roles, products/images, inventory movements, sales/payments, employees, and payroll. Keep the local SQLite database and backup unchanged as rollback copies. Remove the uploaded backup from the Railway volume only after keeping another verified backup; it contains private business records.

### Existing product images

Product image files are not inside SQLite. If the existing local installation has images under `storage/app/public`, copy them separately to `/data/public` while preserving their relative paths (for example `products/photo.jpg`). Do not upload private files to GitHub. Future images saved to Laravel's `public` disk persist on the Railway volume automatically.

## 5. Finish public deployment

After the import and verification:

1. Enable public networking for the Laravel app and generate a Railway domain.
2. Set `APP_URL` to the exact `https://` domain and ensure `SESSION_SECURE_COOKIE=true`.
3. If configuring a Railway health check, use `/up`.
4. Deploy the variable changes and verify login, CSS/JS assets, image URLs, and the main dashboard.
5. Enable Railway PostgreSQL backups for production. The SQLite backup is a cutover copy, not a long-term PostgreSQL backup strategy.

This project currently does not dispatch queued jobs, so it does not need a separate queue worker now. If background jobs are added later, provision a worker using `php artisan queue:work`.

## 6. GitHub upload and redeploy

The configured remote and verified repository are:

```text
origin  https://github.com/Johnc4rl/unified-business-management-system.git
branch  main
```

The GitHub repository currently has no branches or commits, and the local working copy has no commits yet. Review all files and stage only source/configuration files; the SQLite database and backups, `.env`, local MCP/agent configuration, dependency folders, and built assets are ignored:

```powershell
git status --short --branch
git check-ignore -v database\database.sqlite database\database.sqlite.pre-postgres-20261210.bak database\database.sqlite.pre-postgres-import-20261210.bak .env .mcp.json
git add .
git diff --cached --name-only
git diff --cached
```

If the staged list contains secrets, local databases, `vendor`, `node_modules`, or generated build files, unstage those files before committing. Then commit and push to the verified repository:

```powershell
git commit -m "Prepare PostgreSQL Railway deployment"
git fetch origin
git push -u origin main
```

If Git reports unrelated histories or a non-fast-forward update, stop and inspect the remote before continuing; do not force-push. Railway can then deploy the selected `main` branch on each push.

## Troubleshooting

- **`could not find driver` / PDO PostgreSQL missing:** confirm Railway built the root `Dockerfile` and the deployment logs show the `pdo_pgsql` extension build.
- **Database connection refused:** check that the PostgreSQL service is healthy, both services are in the same Railway project/environment, and `DB_URL` references the PostgreSQL service's private `DATABASE_URL`.
- **Entrypoint says PostgreSQL is required:** set `DB_CONNECTION=pgsql`; remove the SQLite `DB_DATABASE=/data/database.sqlite` variable.
- **Entrypoint says a volume is required:** attach a Railway volume to the Laravel service at `/data`. The PostgreSQL service uses Railway-managed database storage and should not use this app volume.
- **Importer says target isn't empty:** stop. Verify this really is a new PostgreSQL service. Do not drop or truncate target tables; preserve the target and ask for review.
- **Importer says schema/migration/foreign-key mismatch:** do not force the import. Confirm Railway deployed the same repository commit and all current Laravel migrations completed.
- **Importer fails during row insertion:** its PostgreSQL transaction rolls back the imported rows. Keep both backups and inspect the explicit error before another attempt.
- **HTTP 500/502:** inspect Railway deployment and runtime logs; confirm the public domain, dynamic `PORT`, production APP settings, and PostgreSQL connectivity.
- **Login or CSRF 419 errors:** use the HTTPS Railway URL in `APP_URL`, set `SESSION_SECURE_COOKIE=true`, keep the trusted proxy configuration, and clear stale browser cookies.
- **Images return 404:** confirm `/data` is still mounted, `PUBLIC_STORAGE_PATH=/data/public`, and any existing local images were copied with matching relative paths.

## Verification performed locally

The app's current schema contains 56 SQLite tables and 16 applied Laravel migrations. The pre-change SQLite backup integrity check passed with zero foreign-key violations. PostgreSQL is not installed locally and Docker is unavailable, so the complete migrations/import/container must still be exercised against the new Railway PostgreSQL service before public cutover.

Local checks to run after code changes:

```powershell
composer validate --no-check-publish
npm.cmd run build
php artisan test --compact
```
