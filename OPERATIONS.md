# Production preparation and release operations

This repository is prepared for a future O3Host VPS/cPanel review. Nothing has been deployed, and no production database, credentials, DNS, or traffic has been changed. O3Host's exact PHP/MySQL versions and cPanel document-root capabilities have not been independently confirmed; verify them with the host before scheduling a cutover.

## Host requirements and release contents

- PHP **8.4.x** is required by `composer.json`. Confirm the CLI and web PHP versions match and that Composer platform requirements pass, especially `pdo_mysql`.
- Use MySQL or MariaDB and confirm the exact server version with O3Host. The converted schema was rehearsed on local MariaDB 10.4.32 only; this does not certify the hosting server.
- SSH/Composer access is needed to install production dependencies and run Artisan. Node.js is only needed to build assets before packaging; the release contains compiled Vite assets.
- Build and create a private release archive locally using `npm ci`, `npm run build`, then `node tools/package-release.mjs C:\private\new-release.tar.gz`. The output directory must already exist and be outside every public web directory. Packaging does not upload, install, migrate, or deploy.
- The release includes the application, migrations, seeders, MySQL schema/reference files, public assets, and operator instructions. It excludes test suites, PostgreSQL development tools/schema, local databases, `.env` files, dependencies, and runtime state. No business database rows are packaged.
- Source tests are retained. The scripts under `tests/Browser/` are legacy comparison harnesses that still expect a PostgreSQL test server; they are excluded from the release and are not part of the MySQL runtime.

## cPanel/VPS setup checklist

1. Create a new, empty MySQL database and dedicated database user using the hosting panel. Grant only the privileges required for the initial migrations/import and normal application use. Record the exact host, port, database name, username, and server version privately.
2. Keep the Laravel application outside the public web root. Set the domain's document root to the release's `public/` directory. If the hosting plan cannot do this, ask O3Host for a supported isolated layout; do not expose the project root through `public_html`.
3. Install the release in a new directory and run `composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction`. Copy `.env.production.example` to `.env` outside public access, restrict it to the deployment user (for example `chmod 600 .env` on a VPS), replace every placeholder, set an application key once with `php artisan key:generate`, and configure HTTPS, mail, media storage, and the host-provided database details. Never commit or share the completed `.env`.
4. Ensure the deployment user can write to `storage/` and `bootstrap/cache/`. Replace both `PETSMARTINN_EVIDENCE_*` placeholders with existing writable paths outside the public tree; create only the public storage links that the application actually needs.
5. Keep `APP_DEBUG=false`, use HTTPS, set `SESSION_SECURE_COOKIE=true`, and use the exact production domain for `APP_URL` and `SITE_URL`. Keep Amazon live access and other unapproved external integrations disabled until separately verified.
6. Configure the scheduler with the hosting-supported cron mechanism (`php artisan schedule:run` once per minute). If queued work is enabled, configure a supervised queue worker on a VPS; on cPanel, confirm an appropriate persistent-worker or cron arrangement with the host. Do not start workers until queue use is approved.
7. Run `composer check-platform-reqs --no-dev`, then verify routes, public/private page boundaries, media, logs, owner access, and HTTPS on a non-production staging target first.

## Guarded schema migration and data import

Production migrations and production business-data imports are **off by default**. Both require `APP_ENV=production`, the matching dedicated opt-in (`ALLOW_PRODUCTION_MIGRATIONS` or `ALLOW_PRODUCTION_DATA_IMPORT`), and `PRODUCTION_DATABASE` exactly matching the live `SELECT DATABASE()` identity. Migrations additionally require a new/empty target. Destructive migration commands and production `db:seed` remain blocked.

Do not enable these gates for this preparation task. A future, separately approved cutover must:

1. Verify a complete, checksummed, private 39-table backup and separately preserve media. No verified legacy backup was found in the Laravel workspace, and the local MySQL databases currently contain schema only.
2. Rehearse the same release, migration, import, value reconciliation, and media checks on a new isolated MySQL staging database. Never import over an existing production database.
3. Only after explicit authorization, enable the migration gate temporarily for the exact empty production database, clear cached config so Artisan reads the gate, run `php artisan migrate --force`, then disable the gate.
4. Separately enable the data-import gate for the same exact database, clear cached config, and run `php artisan legacy:import /private/path/to/backup --apply`. The importer checks all backup files, refuses populated business tables, restores MySQL foreign-key checks even on failure, and reconciles values. Disable the gate immediately afterward.
5. Re-cache configuration after both flags are disabled. Do not run `db:seed`; business data must come from the verified backup, not invented seed records.

The legacy export and reconciliation tools remain restricted to named local isolated databases. They are for rehearsals and private backups, not a way to bypass production controls. The data export does not include media and contains sensitive values.

## Acceptance, cutover, and rollback

Before any traffic switch, obtain owner acceptance for staging, verify row counts and reconciled values, compare media checksums, and smoke-test login, role/deactivation boundaries, public/private pages, redirects, sitemap/robots, affiliate destinations, and logs. Keep the previous application, database, and media backup intact.

For cutover, freeze writes and scheduled jobs, capture the final authoritative database and media together, import into the approved new target, reconcile before switching traffic, then monitor errors and data drift. Stop if records differ, private content is exposed, owner access fails, media is missing, or public errors increase.

Before the new application accepts writes, traffic can return to the frozen old application and database. After new writes begin, do not point traffic at an older database and discard those writes: freeze both sides, preserve a current snapshot, reconcile the changes, and restore only into a new approved recovery database. Never delete or overwrite the original data to make a cutover appear successful.
