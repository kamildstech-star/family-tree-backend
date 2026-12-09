# How the two repositories run as one app

- [family-tree-backend](https://github.com/kamildstech-star/family-tree-backend): Laravel, authentication and authorization, MySQL migrations and persistence, private media, and the Inertia entry view.
- [family-tree-frontend](https://github.com/kamildstech-star/family-tree-frontend): Vue 3/TypeScript pages, project design components, Tailwind and the Family Chart adapter.

Both repositories intentionally contain no real names, family photos, database backups or credentials. App accounts and family member profiles are separate.

The repositories do not run as two independent websites. Laravel sends Inertia page props and serves the Vue build from `public/build`. Forms and any JSON requests use the same Laravel session, authorization and CSRF protection. No bearer token or cross-origin API configuration is required. Keep the two source revisions together in a release record.

## Local asset build

Clone both repositories into sibling directories and run from the backend clone:

```bash
bash scripts/build-frontend.sh ../family-tree-frontend
```

The script uses the committed frontend dependency lockfile, checks the Vite entry manifest and installs the build into Laravel's public directory. Rebuild after Vue changes, then open the Laravel application. The standalone frontend build alone is not an authenticated application or a substitute for end-to-end tests.
