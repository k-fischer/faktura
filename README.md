# Faktura

Invoicing and simple bookkeeping for freelancers and small businesses in
Austria and Germany, as a Nextcloud app. Licensed under AGPL-3.0-or-later.

> **Status:** beta (0.3). Test it with your own data and keep backups;
> check the generated invoices before you send them.

AI assistants such as Claude can work with Faktura through its built-in
MCP server, see [docs/mcp.md](docs/mcp.md).

## Installation

Requirements: Nextcloud 34 or 35, PHP 8.2 or newer with the extensions
Nextcloud needs anyway (including `zip`, `gd`, `intl`), SQLite, PostgreSQL or
MySQL/MariaDB. Background jobs should run via cron (recurring invoices,
audit anchors).

1. Download `faktura-<version>.tar.gz` from the
   [releases](https://github.com/k-fischer/faktura/releases) (the source code
   archives there are not installable: the frontend and libraries are built
   into the tarball).
2. Unpack it into the `custom_apps` (or `apps`) folder of your Nextcloud, so
   that you get `custom_apps/faktura/appinfo/info.xml`, and give the web
   server user the files:

   ```sh
   tar -xzf faktura-0.4.0.tar.gz -C /var/www/nextcloud/custom_apps
   chown -R www-data:www-data /var/www/nextcloud/custom_apps/faktura
   ```

3. Enable it: `sudo -u www-data php occ app:enable faktura`, or in the web
   interface under Apps → Disabled apps. Without shell access the tarball
   can be uploaded with any tool that can write into `custom_apps`.

**Update:** make a backup of the database, replace the `faktura` folder with
the new one, then run `sudo -u www-data php occ upgrade` (or open Nextcloud
in the browser and confirm the update). Faktura's migrations only add
tables and columns; issued invoices and the audit log stay unchanged.

**Uninstall:** disabling the app keeps all data. Issued invoices and their
PDF/XML files in the archive folder must be kept for the legal retention
period (AT 7 years, DE 8 or 10 years) even if you stop using Faktura.


## Development

Requirements: Docker, Node.js 22+ and npm.

```sh
# PHP dependencies and tests run in a container (PHP 8.2)
docker compose -f docker-compose.dev.yml run --rm php composer install
docker compose -f docker-compose.dev.yml run --rm php composer test:unit
docker compose -f docker-compose.dev.yml run --rm php composer cs:check

# Frontend
npm ci
npm run build      # or: npm run watch
npm test
npm run lint

# Nextcloud 34 with the app mounted, http://localhost:8088 (admin / admin)
# Outgoing e-mail is caught by Mailpit: http://localhost:8025 (MAILPIT_PORT)
docker compose -f docker-compose.dev.yml up -d nextcloud mailpit
docker compose -f docker-compose.dev.yml exec -u www-data nextcloud php occ app:enable faktura

# Integration tests inside Nextcloud. With --profile multidb there are
# additional instances on PostgreSQL (nextcloud-pgsql) and MariaDB (nextcloud-mysql).
docker compose -f docker-compose.dev.yml --profile multidb up -d
docker compose -f docker-compose.dev.yml exec -u www-data nextcloud-pgsql php occ app:enable faktura
docker compose -f docker-compose.dev.yml exec -u www-data nextcloud-pgsql \
  php custom_apps/faktura/vendor/bin/phpunit -c custom_apps/faktura/tests/phpunit.integration.xml
```

Runtime libraries are scoped into `vendor-scoped/` (see docs/architecture.md);
import them as `OCA\Faktura\Vendor\...`.

## Releases

1. Set the version in `appinfo/info.xml`, move the CHANGELOG entries from
   "Unreleased" to a section `## [x.y.z] - date`.
2. Tag and push: `git tag vx.y.z && git push origin vx.y.z`.
3. The workflow `.github/workflows/release.yml` builds
   `faktura-x.y.z.tar.gz` (`build-tools/release.sh`), installs it into fresh
   Nextcloud 35 and 34, updates from the previous release
   (`build-tools/test-release.sh`) and publishes the GitHub release.

## Architecture

See [docs/architecture.md](docs/architecture.md).

Nextcloud caches the routes of an app in APCu. After adding or changing
controller routes, restart the container (`docker compose -f docker-compose.dev.yml restart nextcloud`).
