# Family Tree backend: agent guide

These instructions apply throughout this repository. Start with [README.md](README.md), [the integration guide](docs/integration.md) and [the verification notes](docs/testing.md). Read the [frontend guide](https://github.com/kamildstech-star/family-tree-frontend/blob/main/AGENTS.md) if your change crosses repositories.

## Architecture and permissions

- Use Laravel 12, PHP 8.2 and MySQL 8.4/InnoDB. Start with `routes/web.php`, then inspect the relevant controllers and domain code in `app/`, migrations in `database/migrations/`, and feature tests in `tests/`.
- Laravel serves the Vue/Inertia build at the same origin and owns sessions, CSRF, validation and authorization. Keep sign-in private with no public registration. Enforce Admin, Editor and Viewer permissions on the server, including active-account and last-admin checks. Keep application accounts separate from family member profiles.
- When changing a route, an Inertia prop or a JSON response, check its frontend consumers and update the corresponding tests. Record the compatible frontend and backend commits for a paired release.

## Graph and privacy invariants

- A person has one canonical ID. Never deduplicate by name; retain partial, approximate and unknown dates. Route relationship writes through the existing graph service and transaction/lock path. Keep validation and cycle checks inside that boundary, and preserve version checks and audit history.
- Treat parent links and partnerships separately. Never infer parentage from marriage or a partnership. A grandfather action must go through the correct existing parent, without inventing an intermediary. Preserve graph links when archiving a profile and keep branch responses bounded.
- Both GitHub repositories are public. Use synthetic data only for tests, seeds, logs and screenshots. Never commit real family records, photos, dumps, secrets or credentials. Keep photo originals and thumbnails on private storage behind authorized routes; do not expose them through a public storage link.
- Never run destructive migrations, seeds or tests against live data or regenerate an existing `APP_KEY`. For schema or storage changes, follow [deployment and rollback](docs/deployment.md) and [database and photo restoration](docs/backup-restore.md). Do not deploy, send live mail, or access real data without explicit authorization.

## Check your changes

- Install with `composer install`. Keep dependency updates compatible with the PHP 8.2 Composer platform and run `composer check-platform-reqs` on the actual runtime. Run `php artisan test` against a disposable test database, and add a focused regression test for the changed behavior.
- For schema, locking, or graph writes, also use `DB_CONNECTION=mysql php artisan test` with a dedicated disposable MySQL database ending in `_test`. SQLite cannot verify MySQL concurrency. Verify authorized and denied cases for access changes.
- For Inertia flows, run `bash scripts/build-frontend.sh ../family-tree-frontend` and exercise the affected path through Laravel with fictional profiles. In the handoff, report tests run, what was not verified, and any migration, backup or rollout implications.
