# Release and rollback

This is an operator procedure, not a report that a public or private deployment exists. Use a private access-controlled environment and only approved family data.

1. Record exact backend and frontend commit IDs. Review dependency locks, server PHP extensions, MySQL 8.4/InnoDB, private disk persistence, and how backups/restore are exercised.
2. Provision the runtime secrets and an application database user. Set the public document root to Laravel `public`, use HTTPS, protect cookies, disable debug mode, and keep registration off. Keep `APP_KEY` stable on updates. Do not put passwords or login links in release logs or GitHub. Configure email only for authorized delivery.
3. Install backend dependencies with `composer install --no-dev --prefer-dist --optimize-autoloader`. In the new release directory, build the pinned frontend checkout with `bash scripts/build-frontend.sh /path/to/family-tree-frontend`.
4. Before an upgrade, verify the backup of the database and private media. Stop concurrent writes if migrations require it. Check pending migrations, run the reviewed `php artisan migrate --force`, regenerate config caches, and switch to the prepared release. Reload PHP processes and any active workers; verify the scheduler according to the environment configuration.
5. Check login and role denials, directory and branch loading, an approved photo, and the new component build by exact revisions. Test locally first with synthetic records. Never use production to test data-changing fixtures or invitations without approval.
6. Roll back by reselecting the last known-good pair of source releases only if they are compatible with the current schema. For a non-compatible migration, prefer a reviewed forward fix or coordinated restore of the verified database and private media. A database restore can discard writes after the snapshot; establish a safe cutoff and get operator approval. Do not run `migrate:rollback` blindly.
