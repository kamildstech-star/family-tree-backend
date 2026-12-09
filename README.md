# Family Tree | Laravel backend

Private family directory and genealogy administration for one extended family. This repository owns Laravel sessions and rules, MySQL records, private media, and Inertia responses. The [Vue frontend repository](https://github.com/kamildstech-star/family-tree-frontend) provides the screens and Family Chart visualization. Both run at **one website origin**, not as separate login systems.

## Run locally

The backend uses Laravel 12 and supports PHP 8.2. Install PHP 8.2 (use the latest patch in that series for local development), Composer, MySQL 8.4, and the Node/npm versions in the [frontend repository](https://github.com/kamildstech-star/family-tree-frontend). PHP needs PDO MySQL, GD with JPEG/PNG/WebP support, EXIF, Fileinfo, Mbstring, and standard Laravel extensions. Create a dedicated local MySQL database and database user. Then, from this checkout, run:

~~~bash
composer install
composer check-platform-reqs
cp .env.example .env
# Edit the local .env with the dedicated MySQL database, user and password.
php artisan key:generate
php artisan migrate
php artisan family:admin
php artisan serve --host=127.0.0.1 --port=8000
~~~

If you have already cloned the repository, pull the new revision and rerun `composer install`; do not overwrite your existing `.env` or regenerate your existing key. Run `php artisan migrate` after pulling an update with new migrations. The relationship version update is additive and requires the matching frontend checkout; reopen any edit dialogs after updating. On Windows, use `php -v` and `composer --version` to verify the CLI PHP version, and `php --ini` to find the active configuration. Use PowerShell's `Copy-Item .env.example .env` in place of the copy command for a fresh setup. If an extension is missing, enable it in that PHP installation rather than bypassing Composer's platform checks.

For local development, leave Laravel running. In a second terminal, from the [frontend checkout](https://github.com/kamildstech-star/family-tree-frontend#local-development-without-a-build), run `npm ci` once and then `npm run dev`. Open `http://127.0.0.1:8000/login`, not port 5173. Vite supplies the live Vue assets; no frontend build or frontend `.env` is required. For a release, follow the [asset build instructions](docs/integration.md#release-asset-build) instead.

PHP 8.2 is supported here for local compatibility. See the [PHP security support dates](https://www.php.net/supported-versions.php) and use a security-supported runtime for any hosted installation.

Open the Laravel URL and sign in using the account you created. There is no public registration or built-in password. The first-admin command does not replace an existing account. Do not run key generation on an upgrade or on a restored deployment that already has its own key.

Optionally load 30 clearly fictional profiles in an empty local/test database **after** setting up the local admin:

~~~bash
php artisan db:seed --class=FictionalFamilySeeder
~~~

This explicit seeder rejects non-local/non-testing environments and nonempty member tables. It includes shared ancestors, same-name people, multiple partnerships, an archived connecting member and three featured roots. It never creates a preset login.

## What is in this repository

- Canonical member profiles, exact/partial/approximate dates and optimistic edit locking.
- Directed parent relationships, guided grandfather and sibling actions, and independent partnerships.
- Featured elders, bounded ancestor/descendant projections and consistent branch view data.
- Admin, Editor and Viewer permissions, login/reset routes, account activation, and last-admin protection.
- Private photo derivatives, authorized access, safe replacement and unattached-photo cleanup.
- Archive/restore without removing graph edges, and audit history.

Development mail defaults to the array mailer, which does not send. Configure and verify an approved real delivery provider before relying on outbound password-reset email. Admins can add accounts without sending an invitation. Store the database and media privately; only the PHP public directory is served from the web.

## Verification and operations

For an ordinary fast local check, use a disposable test database:

~~~bash
php artisan test
~~~

The locking check deliberately skips SQLite. Run the full suite against a dedicated empty MySQL schema whose name ends in \`_test\`; never point it at the real family database. The automated concurrency fixture uses two genuine connections and observes the second waiting on the graph lock.

- [Integration and asset build](docs/integration.md)
- [Implementation checklist](docs/implementation-checklist.md)
- [Deployment and rollback](docs/deployment.md)
- [Database and photo backup/restore](docs/backup-restore.md)
