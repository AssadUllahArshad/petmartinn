# Petsmartinn cutover and rollback rehearsal

This is an operator runbook for review. No production deployment, traffic switch, source write or commercial approval has been performed. The original application and verified pre-Laravel backup remain the recovery baseline.

## Review artifacts

The standalone Laravel artifact contains application/configuration/schema/research code, compiled assets and copied public images/uploads. It excludes `.env`, `.runtime`, local PHP/PostgreSQL tools, dependencies, sessions, caches, logs and database rows. Its adjacent manifest records every included source-file SHA256 and the archive SHA256. Install dependencies from the included lockfiles in an isolated release directory. Do not point a web server above `public/`.

Build locally with `npm ci` and `npm run build`, then run `node tools/package-release.mjs /absolute/private/new-release.tar.gz`. The destination parent must exist; existing artifacts are never overwritten. Packaging does not deploy. The package tool uses only files within Laravel, so the Next.js tree is not a build/runtime dependency.

`php artisan legacy:export /absolute/private/new-snapshot-directory` creates a consistent PostgreSQL REPEATABLE READ/READ ONLY export of all39 original tables, retaining PostgreSQL text/SQL NULL, IDs, tracking URLs, clicks, roles, decisions and `_prisma_migrations`. Files are0600/directories0700, all checksums are verified, public destinations/overwrites are rejected. It contains sensitive data; it is not encrypted and must remain private. It does not include media, Laravel infrastructure tables or restore anything. `legacy:reconcile` verifies every business value. Existing tools intentionally accept only named isolated local databases; they refuse the source and production. Do not bypass these guards.

## Before requesting a traffic switch

1. Owner supplies the authorized hosting/staging target, authoritative final dataset, current supported patched PHP runtime/extensions, PostgreSQL access and independent private backup destination. PHP8.4.1 and embedded PostgreSQL are local rehearsal tools only. Keep the original database read only during migration.
2. Verify the release archive/manifest and the original873810016byte backup SHA256 `19a4cf5c9b424f76daa1c00264fb0cb986bed17cc47c25d328522b0c10c9c62d`. Keep an independent copy and rehearse recovery in a new empty isolated database; never reset an existing database.
3. In the isolated release directory, install `composer install --no-dev --prefer-dist --optimize-autoloader` using the included lockfile. Configure a separately managed `.env`, persistent writable storage/media, application key, HTTPS-only secure sessions, trusted proxy policy, `APP_DEBUG=false`, canonical `SITE_URL=https://petsmartinn.com`, database/cache/session/queue settings, evidence roots outside the public tree and real owner access. Never regenerate a live application key casually. Static robots.txt and dynamic robots controller must match the approved canonical origin.
4. Verify config/routes/views, media storage/references, exact affiliate locations, noindex/private headers, owner/editor/deactivation boundaries, counts/hashes, sitemap and faceted states. Keep release, Amazon live/scheduler and held content flags disabled unless separately authorized. Tests use only mocked Amazon requests; real credentials require a separate authorized check.
5. Complete owner staging/visual acceptance, including the documented unknown-author streaming soft200 in Next.js versus actual404 in Laravel. Search suggestions retain `no-store`; Symfony also adds `private`. These are explicit compatibility observations, not undisclosed approvals.
6. Production provisioning/import is a future separately reviewed change: current command guards deliberately prevent it. Prepare actual hosting-specific commands and rollback target before requesting final owner deployment approval. Approval of migration implementation is not traffic-switch authorization.

## Approved cutover sequence (future; do not execute now)

After final owner approval, agree a short write freeze covering admin edits, imports, scheduled jobs, uploads and incoming click writes. Capture the authoritative database and media together, preserve the old app/data independently, transfer only to the approved new target, reconcile every original table/value and media checksum, then switch traffic. Run owner login, role/deactivation, representative public/private pages, images, sitemap/robots, query/redirect, exact affiliate destination/click and worker/scheduler smoke checks. Monitor public5xx, auth failures, private exposure, wrong destinations, missing media and reconciliation drift. Do not enable unreviewed disclosures, claims, offers, ratings or CTAs as part of cutover.

## Rollback boundaries

Before Laravel accepts any new writes, rollback may return traffic to the frozen verified Next.js baseline. Preserve the failed release and its logs privately for diagnosis.

After Laravel accepts writes, switching traffic to an older database would lose edits, media and historical/new clicks. Freeze both applications and jobs, create a consistent current business snapshot and matching media copy, and reconcile new rows/updates/deletions against the frozen baseline. Restore those values into a **new** approved recovery database with the retained Next.js-compatible schema, keeping all old databases/backups untouched. The local export/reconcile rehearsal proves format/value compatibility; it does not authorize a production restore. Rehearse Next.js owner access and content/URL/click/decision parity on that recovery target before switching traffic. Laravel-only infrastructure tables are not imported into Next.js. Keep the write freeze until the recovered data and traffic target are accepted.

Wrong affiliate destinations, unexplained data differences, private data exposure, broken owner login or widespread public errors stop cutover. Never delete the old database, overwrite source records or bypass verification/publication gates to resolve a deployment failure.
