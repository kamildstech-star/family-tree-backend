# Development verification

These results are from a disposable development database and fictional profiles, not from a hosted deployment or real family data. The table and original checkpoint below describe the first app build, before the PHP 8.2 compatibility change.

| Check | Evidence |
| --- | --- |
| Backend runtime | PHP 8.4.28; Laravel 13.46; MySQL Community 8.4.8, InnoDB, REPEATABLE READ |
| Schema installation | Fresh MySQL migration creates the family and framework tables |
| Graph concurrency | Two distinct PHP/PDO processes tried opposite parent links. The second waited on the writer lock and was rejected as a cycle after the first committed. One valid edge persisted. |
| Integrated browser flow | Chromium login, Add Member, Add Father, Add Grandfather, private photo attach/read, unsigned photo denied, Featured Elders, open Family Chart, Tree/Grid/List, edit canonical name and verify it in the branch |
| Mobile smoke | 390 CSS px Chromium viewport opens the edited branch with no whole-page horizontal overflow. This is not a physical mobile-device test. |
| Recovery | Exported the fictional MySQL data and private photos; imported into a separate empty test schema. Profile/relationship/directory/media/audit counts and restored original and thumbnail bytes matched. |
| Bounded query | See the synthetic workload below. |

## Running local checks

From the frontend repository: `npm ci`, then `npm run test` and `npm run build`.

From the backend repository: install Composer dependencies, configure a **dedicated, disposable MySQL database**, then run `DB_CONNECTION=mysql php artisan test` with that database's connection configuration. Test migrations and fixture operations must never run against real family records. A SQLite run can exercise general behavior but does not verify MySQL locking.

## Bounded query evidence

A deterministic 2,000-person test dataset had one root, nine children, ninety second-generation descendants, and 1,900 deeper descendants. After one warm-up, local MySQL query plus JSON serialization took approximately:

| Scope | Unique people | Queries | Encoded payload | Median of 5 runs |
| --- | ---: | ---: | ---: | ---: |
| Two descendant generations | 100 | 10 | 61 KB | 96 ms |
| Three descendant generations, capped | 150 | 11 | 84 KB | 88 ms |

The second result reported truncation as expected. These measurements are from a small synthetic topology in an isolated Linux development environment. They do not measure real network latency, other graph shapes, external photo response time, or production capacity.

## Verified integration checkpoint

Frontend source: `2bbc96f7788ef7be0344bdcb4a886c3605d047c4`. Backend application source: `478b818fc8e6c0ea3cc8bbdfd7a39e823d1ee2de`; this documentation-only follow-up does not change the runtime.

- Backend: six MySQL tests, 175 assertions. SQLite: five passed; the MySQL concurrency case was intentionally skipped.
- Frontend: four tests, TypeScript and the production Vite build passed. Inertia Vue 3.11.0 and Family Chart 0.9.0 were used.
- Additional integrated browser smoke: Photos, Users & Permissions, Activity Log and Family Settings loaded. A separate Viewer could read a profile and received HTTP 403 when opening administration or edit pages.
- Separate built renderer fixture: multiple partners with independent children, one known parent, a repeated ancestor, safe rendering of markup-like names, and clean navigation back to the tree. A synthetic 100-person branch rendered 100 cards in approximately 104 ms in the local fixture (not a production latency result).
- Confirmed version-one limits: no production deployment, external SMTP delivery, emailed account invitations, or S3 photo storage verified. Account creation is administered from the application. Separate staging, secret configuration and a hosted release rehearsal remain conditional on the selected environment.

## PHP 8.2 compatibility checkpoint

- Installed the committed Composer dependency set on PHP 8.2.32 with Laravel 12.76.0, Inertia Laravel 3.8.0 and PHPUnit 11.5.58. The lock resolves against PHP 8.2.0 and no locked package excludes PHP 8.2.12. Actual platform checks passed; no requirements were ignored.
- Fresh MySQL 8.4.8 migrations and all six tests passed (175 assertions), including concurrent graph writes. SQLite independently passed five tests (164 assertions) and skipped the MySQL-only case.
- The unchanged Vue frontend passed its four tests, type check and production build. Chromium passed the login, relationship, private photo, featured elder, tree and mobile flows, including Viewer denials. A separate restore matched test records and private photo bytes.
- The workflow also runs locked installation and the SQLite tests on a Windows PHP 8.2 runner. An individual XAMPP installation still needs its required PHP extensions and its database configuration checked locally.

## Relationship edits and pilot UI

The relationship migration adds a version to existing parent and partner links without altering their contents. The backend suite checks stale edits and unlinks against active users and verifies that conflicts leave the current data and audit trail intact.

The companion frontend's `npm run test:browser` starts the application in Vite dev mode with isolated fictional data. It checks two-tab edits, a 41-child profile, branch selection after a scope change, and the 768 px login / 390 px Members layouts. It does not need a production build. See the frontend README for setup.
